<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminOperationsController;
use App\Modules\Platform\Application\AdminOperationsService;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class AdminOperationsControllerTest extends TestCase
{
    private AdminOperationsController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new AdminOperationsController(new AdminOperationsService());
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'USD'];
    }

    /** @param array<string, mixed> $query @param array<string, string> $headers */
    private function request(string $method, string $path, array $query = [], array $headers = [], ?string $id = null): Request
    {
        $request = new Request($method, $path, $query, $headers, []);
        $request->setUser(['id' => '1', 'email' => 'admin@example.com']);
        if ($id !== null) $request->setParams(['id' => $id]);
        return $request;
    }

    private function seedOrder(): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'customer_id' => 'cust-1',
            'subtotal_minor' => 100000, 'grand_total_minor' => 100000,
            'idempotency_key' => 'idem-' . uniqid(),
            'store_id' => 'default', 'channel_id' => 'default',
        ]);
        return $id;
    }

    private function seedJob(string $state = 'failed'): string
    {
        $id = Ids::new();
        Database::table('commerce_jobs')->insert([
            'id' => $id, 'queue' => 'default', 'name' => 'App\\Jobs\\OrderNotificationJob',
            'idempotency_key' => 'job-' . uniqid(), 'payload_json' => '{}',
            'state' => $state, 'attempts' => 2, 'max_attempts' => 5,
            'available_at' => date('Y-m-d H:i:s'), 'last_error' => 'boom',
            'store_id' => 'default', 'channel_id' => 'default',
        ]);
        return $id;
    }

    private function seedPaymentOperation(string $orderId): string
    {
        $paymentId = Ids::new();
        Database::table('payments')->insert([
            'id' => $paymentId, 'order_id' => $orderId, 'provider' => 'stripe',
            'amount_minor' => 100000, 'state' => 'failed', 'idempotency_key' => 'pay-' . uniqid(),
        ]);
        $opId = Ids::new();
        Database::table('payment_operations')->insert([
            'id' => $opId, 'payment_id' => $paymentId, 'type' => 'capture',
            'amount_minor' => 100000, 'currency' => 'VND', 'idempotency_key' => 'op-' . uniqid(),
            'state' => 'failed', 'last_error' => 'card declined',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $opId;
    }

    private function seedDelivery(string $orderId, string $state = 'failed'): string
    {
        $id = Ids::new();
        Database::table('order_notification_deliveries')->insert([
            'id' => $id, 'delivery_key' => 'dlv-' . uniqid(),
            'event_name' => 'order.placed', 'aggregate_id' => $orderId, 'template' => 'order',
            'state' => $state, 'attempts' => 1, 'last_error' => 'smtp down',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedReturn(string $orderId, string $state = 'approved_refund'): string
    {
        $id = Ids::new();
        Database::table('return_requests')->insert([
            'id' => $id, 'order_id' => $orderId, 'fulfillment_id' => Ids::new(),
            'state' => $state, 'idempotency_key' => 'ret-' . uniqid(),
            'reason' => 'damaged', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    public function testIndexListsAllKinds(): void
    {
        $orderId = $this->seedOrder();
        $this->seedJob();
        $this->seedPaymentOperation($orderId);
        Database::table('fulfillment_orders')->insert([
            'id' => Ids::new(), 'order_id' => $orderId, 'state' => 'allocated',
            'idempotency_key' => 'ful-' . uniqid(), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->seedDelivery($orderId);
        $this->seedReturn($orderId);
        $response = $this->controller->index($this->request('GET', '/admin/operations', [], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $kinds = array_column($response->payload()['data'], 'kind');
        sort($kinds);
        self::assertSame(['fulfillment', 'job', 'notification', 'payment', 'return'], $kinds);
        self::assertSame(5, $response->payload()['meta']['total']);
    }

    public function testIndexFiltersByKindStateAndQuery(): void
    {
        $orderId = $this->seedOrder();
        $this->seedJob('failed');
        $this->seedJob('queued');
        $this->seedDelivery($orderId, 'sending');
        $jobs = $this->controller->index($this->request('GET', '/admin/operations', ['kind' => 'job'], $this->scopeHeaders()));
        self::assertSame(2, $jobs->payload()['meta']['total']);
        $failed = $this->controller->index($this->request('GET', '/admin/operations', ['kind' => 'job', 'state' => 'failed'], $this->scopeHeaders()));
        self::assertSame(1, $failed->payload()['meta']['total']);
        $searched = $this->controller->index($this->request('GET', '/admin/operations', ['q' => 'OrderNotificationJob'], $this->scopeHeaders()));
        self::assertSame(2, $searched->payload()['meta']['total']);
        $none = $this->controller->index($this->request('GET', '/admin/operations', ['q' => 'zzz-no-match'], $this->scopeHeaders()));
        self::assertSame(0, $none->payload()['meta']['total']);
    }

    public function testIndexUnknownKindReturnsEmpty(): void
    {
        $response = $this->controller->index($this->request('GET', '/admin/operations', ['kind' => 'bogus'], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']);
        self::assertSame(0, $response->payload()['meta']['total']);
    }

    public function testIndexScopeErrorIs403(): void
    {
        $response = $this->controller->index($this->request('GET', '/admin/operations'));
        self::assertSame(403, $response->statusCode());
    }

    public function testRetryJobHappyPathAndReplay(): void
    {
        $jobId = $this->seedJob('failed');
        $headers = array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'retry-1']);
        $first = $this->controller->retry($this->request('POST', '/admin/operations/retry', [], $headers, $jobId));
        self::assertSame(200, $first->statusCode(), json_encode($first->payload()));
        self::assertSame('queued', $first->payload()['data']['state']);
        self::assertSame('failed', $first->payload()['data']['previous_state']);
        $row = Database::select('SELECT state, last_error FROM commerce_jobs WHERE id = ?', [$jobId]);
        self::assertSame('queued', $row[0]['state']);
        self::assertNull($row[0]['last_error']);
        $second = $this->controller->retry($this->request('POST', '/admin/operations/retry', [], $headers, $jobId));
        self::assertSame(200, $second->statusCode());
        self::assertSame($first->payload()['data'], $second->payload()['data']);
    }

    public function testRetryJobInvalidKeyIs422(): void
    {
        $jobId = $this->seedJob('failed');
        $response = $this->controller->retry($this->request('POST', '/admin/operations/retry', [], array_merge($this->scopeHeaders(), ['Idempotency-Key' => '-bad']), $jobId));
        self::assertSame(422, $response->statusCode());
    }

    public function testRetryJobNotFoundIs409(): void
    {
        $response = $this->controller->retry($this->request('POST', '/admin/operations/retry', [], array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'retry-404']), 'job-nope'));
        self::assertSame(409, $response->statusCode());
        self::assertSame('CONFLICT', $response->payload()['meta']['error_code']);
    }

    public function testRetryJobNonFailedIs409(): void
    {
        $jobId = $this->seedJob('queued');
        $response = $this->controller->retry($this->request('POST', '/admin/operations/retry', [], array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'retry-queued']), $jobId));
        self::assertSame(409, $response->statusCode());
        self::assertStringContainsString('Only failed jobs can be retried', $response->payload()['message']);
    }

    public function testRetryJobScopeErrorIs403(): void
    {
        $response = $this->controller->retry($this->request('POST', '/admin/operations/retry', [], ['Idempotency-Key' => 'retry-x'], 'job-nope'));
        self::assertSame(403, $response->statusCode());
    }

    public function testReplayNotificationHappyPathAndReplay(): void
    {
        $orderId = $this->seedOrder();
        $deliveryId = $this->seedDelivery($orderId, 'failed');
        $headers = array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'replay-1']);
        $first = $this->controller->replayNotification($this->request('POST', '/admin/operations/replay-notification', [], $headers, $deliveryId));
        self::assertSame(200, $first->statusCode(), json_encode($first->payload()));
        self::assertSame('queued', $first->payload()['data']['state']);
        $row = Database::select('SELECT state, replay_count FROM order_notification_deliveries WHERE id = ?', [$deliveryId]);
        self::assertSame('queued', $row[0]['state']);
        self::assertSame(1, (int) $row[0]['replay_count']);
        $queued = Database::select('SELECT COUNT(*) AS c FROM jobs WHERE job = ?', ['App\\Jobs\\OrderNotificationJob']);
        self::assertSame(1, (int) $queued[0]['c']);
        $second = $this->controller->replayNotification($this->request('POST', '/admin/operations/replay-notification', [], $headers, $deliveryId));
        self::assertSame(200, $second->statusCode());
        self::assertSame($first->payload()['data'], $second->payload()['data']);
    }

    public function testReplayNotificationInvalidKeyIs422(): void
    {
        $orderId = $this->seedOrder();
        $deliveryId = $this->seedDelivery($orderId, 'failed');
        $response = $this->controller->replayNotification($this->request('POST', '/admin/operations/replay-notification', [], array_merge($this->scopeHeaders(), ['Idempotency-Key' => '-bad']), $deliveryId));
        self::assertSame(422, $response->statusCode());
    }

    public function testReplayNotificationNotFoundIs409(): void
    {
        $response = $this->controller->replayNotification($this->request('POST', '/admin/operations/replay-notification', [], array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'replay-404']), 'dlv-nope'));
        self::assertSame(409, $response->statusCode());
    }

    public function testReplayNotificationNonFailedIs409(): void
    {
        $orderId = $this->seedOrder();
        $deliveryId = $this->seedDelivery($orderId, 'sent');
        $response = $this->controller->replayNotification($this->request('POST', '/admin/operations/replay-notification', [], array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'replay-sent']), $deliveryId));
        self::assertSame(409, $response->statusCode());
        self::assertStringContainsString('Only failed notifications can be replayed', $response->payload()['message']);
    }

    public function testReplayNotificationScopeErrorIs403(): void
    {
        $response = $this->controller->replayNotification($this->request('POST', '/admin/operations/replay-notification', [], ['Idempotency-Key' => 'replay-x'], 'dlv-nope'));
        self::assertSame(403, $response->statusCode());
    }
}
