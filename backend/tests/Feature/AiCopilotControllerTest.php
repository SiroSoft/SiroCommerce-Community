<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AiCopilotController;
use App\Modules\Ai\Application\AiCopilotService;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class AiCopilotControllerTest extends TestCase
{
    private AiCopilotController $controller;

    /** @var array<string, string> */
    private array $scopeHeaders = [
        'X-Store-Id' => 'default', 'X-Channel-Id' => 'default',
        'X-Locale' => 'en', 'X-Currency' => 'VND', 'X-Tenant-Id' => 'tenant-1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->controller = new AiCopilotController(Container::getInstance()->make(AiCopilotService::class));
    }

    /** @param array<string, mixed> $body */
    private function request(array $body = [], array $headers = [], array $query = [], ?array $user = null): Request
    {
        $request = new Request('POST', '/ai/copilot', $query, array_merge($this->scopeHeaders, $headers), $body);
        if ($user !== null) $request->setUser($user);
        return $request;
    }

    private function seedPendingRow(string $task = 'product_description', ?string $productId = null): string
    {
        $id = Ids::new();
        Database::table('ai_review_queue')->insert([
            'id' => $id, 'tenant_id' => 'tenant-1', 'task' => $task, 'product_id' => $productId,
            'state' => 'pending', 'input_json' => '{"title":"Widget"}', 'output_json' => '{"text":"A fine widget"}',
            'provider' => 'test', 'model' => 'test-1', 'reason' => null, 'actor_id' => 'user-1',
            'reviewed_by' => null, 'created_at' => date('Y-m-d H:i:s'), 'reviewed_at' => null,
        ]);
        return $id;
    }

    public function testEnqueueHappyPath(): void
    {
        $response = $this->controller->enqueue($this->request(
            ['task' => 'product_description', 'input' => ['title' => 'Widget'], 'max_cost_minor' => 0],
            [],
            [],
            ['id' => 'user-1'],
        ));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Copilot suggestion queued for review', $response->payload()['message']);
        self::assertSame('product_description', $response->payload()['data']['task']);
        self::assertSame('tenant-1', $response->payload()['data']['tenant_id']);
        // No AI provider is configured in tests, so the suggestion is not
        // available and the row lands as failed rather than pending.
        self::assertSame('failed', $response->payload()['data']['state']);
        self::assertNotEmpty($response->payload()['data']['reason']);
    }

    public function testEnqueueWithoutUserActorIsUnknown(): void
    {
        $response = $this->controller->enqueue($this->request(
            ['task' => 'review_draft', 'input' => ['text' => 'Great product']],
        ));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        $row = Database::select('SELECT actor_id FROM ai_review_queue WHERE task = ?', ['review_draft']);
        self::assertSame('unknown', $row[0]['actor_id']);
    }

    public function testEnqueueUnsupportedTaskIs422(): void
    {
        $response = $this->controller->enqueue($this->request(
            ['task' => 'write_a_novel', 'input' => []],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Unsupported copilot task', $response->payload()['message']);
        self::assertSame('AI_COPILOT_DENIED', $response->payload()['meta']['error_code']);
    }

    public function testEnqueueWithoutTenantIs422(): void
    {
        $headers = $this->scopeHeaders;
        unset($headers['X-Tenant-Id']);
        $request = new Request('POST', '/ai/copilot', [], $headers, ['task' => 'product_description', 'input' => []]);
        $response = $this->controller->enqueue($request);
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('explicit tenant scope', (string) $response->payload()['message']);
    }

    public function testEnqueueMissingScopeIs422(): void
    {
        $request = new Request('POST', '/ai/copilot', [], [], ['task' => 'product_description', 'input' => []]);
        $response = $this->controller->enqueue($request);
        self::assertSame(422, $response->statusCode());
        self::assertSame('AI_COPILOT_DENIED', $response->payload()['meta']['error_code']);
    }

    public function testIndexListsAndFilters(): void
    {
        $this->seedPendingRow('product_description', 'prod-1');
        $this->seedPendingRow('review_draft');
        $all = $this->controller->index($this->request());
        self::assertSame(200, $all->statusCode());
        self::assertCount(2, $all->payload()['data']);

        $pending = $this->controller->index($this->request([], [], ['state' => 'pending']));
        self::assertCount(2, $pending->payload()['data']);

        $failed = $this->controller->index($this->request([], [], ['state' => 'failed']));
        self::assertCount(0, $failed->payload()['data']);

        $byProduct = $this->controller->index($this->request([], [], ['product_id' => 'prod-1']));
        self::assertCount(1, $byProduct->payload()['data']);
        self::assertSame('product_description', $byProduct->payload()['data'][0]['task']);
    }

    public function testIndexMissingTableReturnsEmpty(): void
    {
        Database::connection()->exec('DROP TABLE ai_review_queue');
        $response = $this->controller->index($this->request());
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']);
    }

    public function testApproveHappyPath(): void
    {
        $id = $this->seedPendingRow();
        $request = $this->request([], [], [], ['id' => 'admin-1']);
        $request->setParams(['id' => $id]);
        $response = $this->controller->approve($request);
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Suggestion approved', $response->payload()['message']);
        self::assertSame('approved', $response->payload()['data']['state']);
        self::assertSame('admin-1', $response->payload()['data']['reviewed_by']);
    }

    public function testApproveUnknownIdIs404(): void
    {
        $request = $this->request();
        $request->setParams(['id' => 'sugg-nope']);
        $response = $this->controller->approve($request);
        self::assertSame(404, $response->statusCode());
        self::assertSame('Suggestion not found or already reviewed', $response->payload()['message']);
    }

    public function testApproveTwiceIs404SecondTime(): void
    {
        $id = $this->seedPendingRow();
        $request = $this->request();
        $request->setParams(['id' => $id]);
        self::assertSame(200, $this->controller->approve($request)->statusCode());
        self::assertSame(404, $this->controller->approve($request)->statusCode());
    }

    public function testApproveOverlongIdIs404(): void
    {
        $request = $this->request();
        $request->setParams(['id' => str_repeat('x', 65)]);
        $response = $this->controller->approve($request);
        self::assertSame(404, $response->statusCode());
    }

    public function testRejectHappyPath(): void
    {
        $id = $this->seedPendingRow();
        $request = $this->request([], [], [], ['id' => 'admin-2']);
        $request->setParams(['id' => $id]);
        $response = $this->controller->reject($request);
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Suggestion rejected', $response->payload()['message']);
        self::assertSame('rejected', $response->payload()['data']['state']);
        self::assertSame('admin-2', $response->payload()['data']['reviewed_by']);
    }

    public function testRejectUnknownIdIs404(): void
    {
        $request = $this->request();
        $request->setParams(['id' => 'sugg-nope']);
        $response = $this->controller->reject($request);
        self::assertSame(404, $response->statusCode());
    }
}
