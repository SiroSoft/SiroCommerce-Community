<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SubscriptionController;
use App\Modules\Subscriptions\Application\SubscriptionService;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** SubscriptionController — HTTP shell over SubscriptionService. */
final class SubscriptionControllerTest extends TestCase
{
    private SubscriptionController $controller;
    private SubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $container = Container::getInstance();
        $this->service = $container->make(SubscriptionService::class);
        $this->controller = $container->make(SubscriptionController::class);
    }

    private function req(array $body = [], array $headers = [], ?array $user = null, array $params = [], array $query = []): Request
    {
        $request = new Request('POST', '/subscriptions', $query, $headers, $body);
        if ($user !== null) {
            $request->setUser($user);
        }
        if ($params !== []) {
            $request->setParams($params);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    private function seedPlan(string $id, string $interval = 'month', int $amountMinor = 100000): void
    {
        Database::table('subscription_plans')->insert([
            'id' => $id, 'name' => 'Plan ' . $id, 'amount_minor' => $amountMinor,
            'currency' => 'VND', 'interval' => $interval, 'interval_count' => 1,
            'state' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, mixed> */
    private function startSub(string $customerId, string $planId, string $key): array
    {
        return $this->service->start($customerId, $planId, $key, $customerId);
    }

    // ------------------------------------------------------------------ index

    public function testIndexListsOwnSubscriptionsAndClampsPagination(): void
    {
        $this->seedPlan('plan-a');
        $this->startSub('cust-1', 'plan-a', 'sub-key-1');
        $this->startSub('cust-1', 'plan-a', 'sub-key-2');
        $this->seedPlan('plan-b');
        $this->startSub('cust-2', 'plan-b', 'sub-key-3');

        $response = $this->controller->index($this->req([], [], ['id' => 'cust-1'], [], ['page' => 0, 'per_page' => 500]));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertCount(2, $data);
        $payload = $response->payload();
        self::assertSame(1, (int) ($payload['meta']['page'] ?? 0));
        self::assertSame(100, (int) ($payload['meta']['per_page'] ?? 0));
        self::assertSame(2, (int) ($payload['meta']['total'] ?? 0));
    }

    public function testIndexWithoutUserIs403(): void
    {
        $response = $this->controller->index($this->req());
        self::assertSame(403, $response->statusCode());
        self::assertStringContainsString('Forbidden', (string) $response->payload()['message']);
    }

    // ------------------------------------------------------------------- show

    public function testShowHappyUnknown404AndOtherCustomer403(): void
    {
        $this->seedPlan('plan-a');
        $sub = $this->startSub('cust-1', 'plan-a', 'sub-key-1');
        $id = (string) $sub['id'];

        $ok = $this->controller->show($this->req([], [], ['id' => 'cust-1'], ['id' => $id]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame($id, self::data($ok)['id']);

        $missing = $this->controller->show($this->req([], [], ['id' => 'cust-1'], ['id' => 'sub-nope']));
        self::assertSame(404, $missing->statusCode());

        $other = $this->controller->show($this->req([], [], ['id' => 'cust-2'], ['id' => $id]));
        self::assertSame(403, $other->statusCode());

        // An admin may read another customer's subscription.
        $admin = $this->controller->show($this->req([], [], ['id' => 'root', 'role' => 'admin'], ['id' => $id]));
        self::assertSame(200, $admin->statusCode());
    }

    // ------------------------------------------------------------------ start

    public function testStartHappyAndMissingKey422(): void
    {
        $this->seedPlan('plan-a');
        $response = $this->controller->start($this->req(
            ['plan_id' => 'plan-a'],
            ['idempotency-key' => 'ctl-start-1'],
            ['id' => 'cust-1'],
        ));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame('active', $data['state']);
        // start() returns ['id' => subscription id, 'state',
        // 'next_billing_at'] — the attempt result, not the subscription row,
        // so there is no customer_id / plan_id in the response.
        self::assertNotEmpty($data['id']);
        self::assertNotEmpty($data['next_billing_at']);

        $noKey = $this->controller->start($this->req(['plan_id' => 'plan-a'], [], ['id' => 'cust-1']));
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $noKey->payload()['message']);
    }

    public function testStartUnknownPlanIs422AndNoUserIs403(): void
    {
        $unknown = $this->controller->start($this->req(
            ['plan_id' => 'plan-nope'],
            ['idempotency-key' => 'ctl-start-x'],
            ['id' => 'cust-1'],
        ));
        self::assertSame(422, $unknown->statusCode());

        $this->seedPlan('plan-a');
        $noUser = $this->controller->start($this->req(['plan_id' => 'plan-a'], ['idempotency-key' => 'ctl-start-y']));
        self::assertSame(403, $noUser->statusCode());
    }

    // ------------------------------------------------------------- transition

    public function testTransitionPauseHappyAndReplay(): void
    {
        $this->seedPlan('plan-a');
        $sub = $this->startSub('cust-1', 'plan-a', 'sub-key-1');
        $id = (string) $sub['id'];

        $paused = $this->controller->transition($this->req(
            ['action' => 'pause'],
            ['idempotency-key' => 'ctl-pause-1'],
            ['id' => 'cust-1'],
            ['id' => $id],
        ));
        self::assertSame(200, $paused->statusCode());
        self::assertSame('paused', self::data($paused)['state']);

        $replay = $this->controller->transition($this->req(
            ['action' => 'pause'],
            ['idempotency-key' => 'ctl-pause-1'],
            ['id' => 'cust-1'],
            ['id' => $id],
        ));
        self::assertSame(200, $replay->statusCode());
        self::assertSame('paused', self::data($replay)['state']);
    }

    public function testTransitionGuards(): void
    {
        $this->seedPlan('plan-a');
        $sub = $this->startSub('cust-1', 'plan-a', 'sub-key-1');
        $id = (string) $sub['id'];

        $badAction = $this->controller->transition($this->req(
            ['action' => 'explode'],
            ['idempotency-key' => 'ctl-tr-bad'],
            ['id' => 'cust-1'],
            ['id' => $id],
        ));
        self::assertSame(422, $badAction->statusCode());

        $missing = $this->controller->transition($this->req(
            ['action' => 'pause'],
            ['idempotency-key' => 'ctl-tr-miss'],
            ['id' => 'cust-1'],
            ['id' => 'sub-nope'],
        ));
        self::assertSame(422, $missing->statusCode());
        self::assertStringContainsString('Subscription not found', (string) $missing->payload()['message']);

        $noKey = $this->controller->transition($this->req(['action' => 'pause'], [], ['id' => 'cust-1'], ['id' => $id]));
        self::assertSame(422, $noKey->statusCode());
    }

    // ------------------------------------------------------------------ renew

    public function testRenewHappyAndNotBillable422(): void
    {
        $this->seedPlan('plan-a');
        $sub = $this->startSub('cust-1', 'plan-a', 'sub-key-1');
        $id = (string) $sub['id'];

        $renewed = $this->controller->renew($this->req(
            [],
            ['idempotency-key' => 'ctl-renew-1'],
            ['id' => 'cust-1'],
            ['id' => $id],
        ));
        self::assertSame(200, $renewed->statusCode(), (string) json_encode($renewed->payload()));

        // Pause it, then renewal is not billable.
        $this->controller->transition($this->req(
            ['action' => 'pause'],
            ['idempotency-key' => 'ctl-pause-2'],
            ['id' => 'cust-1'],
            ['id' => $id],
        ));
        $notBillable = $this->controller->renew($this->req(
            [],
            ['idempotency-key' => 'ctl-renew-2'],
            ['id' => 'cust-1'],
            ['id' => $id],
        ));
        self::assertSame(422, $notBillable->statusCode());
        self::assertStringContainsString('not billable', (string) $notBillable->payload()['message']);

        $missing = $this->controller->renew($this->req(
            [],
            ['idempotency-key' => 'ctl-renew-3'],
            ['id' => 'cust-1'],
            ['id' => 'sub-nope'],
        ));
        self::assertSame(422, $missing->statusCode());
        self::assertStringContainsString('Subscription not found', (string) $missing->payload()['message']);
    }
}
