<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminWorkbenchController;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** AdminWorkbenchController — workbench bootstrap, views, workflows, approvals, bulk orders. */
final class AdminWorkbenchControllerTest extends TestCase
{
    private AdminWorkbenchController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->controller = Container::getInstance()->make(AdminWorkbenchController::class);
    }

    /** @param array<string, mixed> $user */
    private function request(string $method, array $body = [], array $params = [], ?array $user = null, array $headers = []): Request
    {
        $request = new Request(
            $method,
            '/api/v2/admin/workbench',
            [],
            array_merge(['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'], $headers),
            $body,
        );
        if ($params !== []) $request->setParams($params);
        if ($user !== null) $request->setUser($user);
        return $request;
    }

    private static function owner(): array
    {
        return ['id' => 1, 'role' => 'owner', 'email' => 'owner@example.test'];
    }

    private static function manager(): array
    {
        return ['id' => 2, 'role' => 'admin', 'email' => 'admin@example.test'];
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    public function testShowHappyAndGuards(): void
    {
        $ok = $this->controller->show($this->request('GET', [], [], self::owner()));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        $data = self::data($ok);
        self::assertArrayHasKey('capabilities', $data);
        self::assertArrayHasKey('roles', $data);
        self::assertArrayHasKey('permission_sets', $data);
        self::assertSame([], $data['saved_views']);
        self::assertSame([], $data['approval_workflows']);

        $noUser = $this->controller->show($this->request('GET'));
        self::assertSame(400, $noUser->statusCode());
        self::assertSame('Authenticated admin required', $noUser->payload()['message']);

        $noScope = $this->controller->show($this->request('GET', [], [], self::owner(), ['X-Store-Id' => '', 'X-Channel-Id' => '', 'X-Locale' => '', 'X-Currency' => '']));
        self::assertSame(400, $noScope->statusCode());
    }

    public function testSaveAndDeleteView(): void
    {
        $saved = $this->controller->saveView($this->request('POST', [
            'name' => 'High value', 'resource' => 'orders',
            'filters' => ['state' => 'paid'], 'columns' => ['id', 'total'],
        ], [], self::owner()));
        self::assertSame(201, $saved->statusCode(), (string) json_encode($saved->payload()));
        $viewId = (string) self::data($saved)['id'];
        self::assertSame('High value', self::data($saved)['name']);

        $deleted = $this->controller->deleteView($this->request('DELETE', [], ['id' => $viewId], self::owner()));
        self::assertSame(200, $deleted->statusCode());
        self::assertSame($viewId, self::data($deleted)['id']);

        $missing = $this->controller->deleteView($this->request('DELETE', [], ['id' => $viewId], self::owner()));
        self::assertSame(404, $missing->statusCode());
        self::assertSame('Saved view not found', $missing->payload()['message']);
    }

    public function testSaveViewTooLongNameReturns422(): void
    {
        $response = $this->controller->saveView($this->request('POST', [
            'name' => str_repeat('x', 129), 'resource' => 'orders', 'filters' => [],
        ], [], self::owner()));
        self::assertSame(422, $response->statusCode());
        self::assertSame('A view name, resource and filters are required', $response->payload()['message']);
    }

    public function testSavePermissionSetOwnerOnlyAndRoleGuards(): void
    {
        $nonOwner = $this->controller->savePermissionSet($this->request(
            'PUT',
            ['permissions' => ['orders.read']],
            ['role' => 'admin'],
            self::manager(),
        ));
        self::assertSame(403, $nonOwner->statusCode());
        self::assertSame('Only owners can configure permission sets', $nonOwner->payload()['message']);

        $ownerRole = $this->controller->savePermissionSet($this->request(
            'PUT',
            ['permissions' => ['orders.read']],
            ['role' => 'owner'],
            self::owner(),
        ));
        self::assertSame(422, $ownerRole->statusCode());
        self::assertSame('Only non-owner roles can be configured', $ownerRole->payload()['message']);

        $ok = $this->controller->savePermissionSet($this->request(
            'PUT',
            ['permissions' => ['orders', 'bogus.capability']],
            ['role' => 'admin'],
            self::owner(),
        ));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame(['orders'], self::data($ok)['admin']);
    }

    public function testCreateWorkflowGuards(): void
    {
        $badSteps = $this->controller->createWorkflow($this->request('POST', [
            'name' => 'Refunds', 'resource' => 'orders', 'action' => 'refund', 'steps' => ['nobody'],
        ], [], self::owner()));
        self::assertSame(422, $badSteps->statusCode());
        self::assertSame('Approval steps must contain valid roles', $badSteps->payload()['message']);

        $noSteps = $this->controller->createWorkflow($this->request('POST', [
            'name' => 'Refunds', 'resource' => 'orders', 'action' => 'refund', 'steps' => [],
        ], [], self::owner()));
        self::assertSame(422, $noSteps->statusCode());
        self::assertSame('Workflow requires one to five approval steps', $noSteps->payload()['message']);
    }

    public function testApprovalFlowEndToEnd(): void
    {
        $workflow = $this->controller->createWorkflow($this->request('POST', [
            'name' => 'Refunds', 'resource' => 'orders', 'action' => 'refund', 'steps' => ['admin'],
        ], [], self::owner()));
        self::assertSame(201, $workflow->statusCode(), (string) json_encode($workflow->payload()));
        $workflowId = (string) self::data($workflow)['id'];

        $unknown = $this->controller->requestApproval($this->request('POST', [
            'workflow_id' => 'no-such-workflow', 'resource_id' => 'ord-1',
        ], [], self::owner()));
        self::assertSame(422, $unknown->statusCode());
        self::assertSame('Approval workflow not found', $unknown->payload()['message']);

        $requested = $this->controller->requestApproval($this->request('POST', [
            'workflow_id' => $workflowId, 'resource_id' => 'ord-1', 'payload' => ['amount' => 100],
        ], [], self::owner()));
        self::assertSame(201, $requested->statusCode(), (string) json_encode($requested->payload()));
        $approvalId = (string) self::data($requested)['id'];
        self::assertSame('pending', self::data($requested)['state']);

        $badDecision = $this->controller->decideApproval($this->request('POST', [
            'decision' => 'maybe',
        ], ['id' => $approvalId], self::manager()));
        self::assertSame(422, $badDecision->statusCode());
        self::assertSame('Unsupported approval decision', $badDecision->payload()['message']);

        $wrongRole = $this->controller->decideApproval($this->request('POST', [
            'decision' => 'approved',
        ], ['id' => $approvalId], self::owner()));
        self::assertSame(403, $wrongRole->statusCode());
        self::assertSame('Role is not an approver for this workflow', $wrongRole->payload()['message']);

        $decided = $this->controller->decideApproval($this->request('POST', [
            'decision' => 'approved',
        ], ['id' => $approvalId], self::manager()));
        self::assertSame(200, $decided->statusCode(), (string) json_encode($decided->payload()));
        self::assertSame('approved', self::data($decided)['state']);

        $again = $this->controller->decideApproval($this->request('POST', [
            'decision' => 'approved',
        ], ['id' => $approvalId], self::manager()));
        self::assertSame(422, $again->statusCode());
        self::assertSame('Approval request is already decided', $again->payload()['message']);
    }

    public function testBulkOrdersGuardsAndUnknownOrder(): void
    {
        $tooMany = $this->controller->bulkOrders($this->request('POST', [
            'ids' => array_fill(0, 101, 'ord-x'), 'to' => 'paid',
        ], [], self::owner(), ['Idempotency-Key' => 'bulk-1']));
        self::assertSame(422, $tooMany->statusCode());
        self::assertSame('Bulk actions support 1-100 orders', $tooMany->payload()['message']);

        $noKey = $this->controller->bulkOrders($this->request('POST', [
            'ids' => ['ord-x'], 'to' => 'paid',
        ], [], self::owner()));
        self::assertSame(422, $noKey->statusCode());
        self::assertSame('Idempotency-Key is required', $noKey->payload()['message']);

        $unknown = $this->controller->bulkOrders($this->request('POST', [
            'ids' => ['ord-missing'], 'to' => 'paid',
        ], [], self::owner(), ['Idempotency-Key' => 'bulk-2']));
        self::assertSame(200, $unknown->statusCode(), (string) json_encode($unknown->payload()));
        self::assertSame([], self::data($unknown)['succeeded']);
        self::assertSame('ord-missing', self::data($unknown)['failed'][0]['id']);
        self::assertSame('Order not found', self::data($unknown)['failed'][0]['message']);
    }
}
