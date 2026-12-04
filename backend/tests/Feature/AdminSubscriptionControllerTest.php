<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminSubscriptionController;
use App\Jobs\SubscriptionRenewalJob;
use App\Modules\Platform\Application\AdminSubscriptionService;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Queue;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** AdminSubscriptionController — scoped subscription list/detail/summary/retry. */
final class AdminSubscriptionControllerTest extends TestCase
{
    private AdminSubscriptionController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $this->controller = new AdminSubscriptionController(new AdminSubscriptionService());
    }

    protected function tearDown(): void
    {
        Queue::reset();
        parent::tearDown();
    }

    private function req(string $method = 'GET', array $params = [], array $query = [], array $headers = [], ?array $user = null, array $body = []): Request
    {
        $request = new Request($method, '/admin/subscriptions', $query, $headers, $body);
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

    private static function scopeHeaders(array $extra = []): array
    {
        return array_merge(['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'], $extra);
    }

    private static function adminUser(): array
    {
        return ['id' => 7, 'email' => 'admin@example.com', 'role' => 'admin'];
    }

    private function seedSubscription(string $state = 'active', string $store = 'default', string $plan = 'plan-monthly', int $amount = 1200000, string $interval = 'year'): string
    {
        $id = Ids::new();
        Database::table('subscriptions')->insert([
            'id' => $id, 'customer_id' => Ids::new(), 'plan_id' => $plan, 'provider' => 'stripe',
            'currency' => 'VND', 'amount_minor' => $amount, 'interval' => $interval, 'interval_count' => 1,
            'state' => $state, 'started_at' => date('Y-m-d H:i:s'), 'next_billing_at' => date('Y-m-d H:i:s', strtotime('+1 month')),
            'created_at' => date('Y-m-d H:i:s'), 'store_id' => $store, 'channel_id' => 'default',
        ]);

        return $id;
    }

    private function seedAttempt(string $subscriptionId, string $state = 'failed', string $key = 'orig-key'): string
    {
        $id = Ids::new();
        Database::table('subscription_renewal_attempts')->insert([
            'id' => $id, 'subscription_id' => $subscriptionId, 'idempotency_key' => $key,
            'state' => $state, 'amount_minor' => 1200000, 'currency' => 'VND', 'provider' => 'stripe',
            'attempts' => 2, 'created_at' => date('Y-m-d H:i:s'), 'completed_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function testIndexListsScopedSubscriptions(): void
    {
        $this->seedSubscription('active');
        $this->seedSubscription('paused');
        $this->seedSubscription('active', 'other-store');

        $response = $this->controller->index($this->req(headers: self::scopeHeaders(), user: self::adminUser()));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertCount(2, $data);
        $payload = $response->payload();
        self::assertSame(2, $payload['meta']['total']);
    }

    public function testIndexFiltersByStateAndQuery(): void
    {
        $this->seedSubscription('active', 'default', 'plan-alpha');
        $this->seedSubscription('paused', 'default', 'plan-beta');

        $response = $this->controller->index($this->req(query: ['state' => 'paused'], headers: self::scopeHeaders(), user: self::adminUser()));
        self::assertCount(1, self::data($response));

        $response = $this->controller->index($this->req(query: ['q' => 'plan-alpha'], headers: self::scopeHeaders(), user: self::adminUser()));
        $data = self::data($response);
        self::assertCount(1, $data);
        self::assertSame('plan-alpha', $data[0]['plan_id']);
    }

    public function testIndexRejectsUnauthorizedTenantScope(): void
    {
        $response = $this->controller->index($this->req(headers: self::scopeHeaders(['X-Tenant-Id' => 'tenant-a']), user: self::adminUser()));
        self::assertSame(403, $response->statusCode());
    }

    public function testShowReturnsSubscriptionWithRenewals(): void
    {
        $id = $this->seedSubscription('active');
        $this->seedAttempt($id, 'succeeded');

        $response = $this->controller->show($this->req(params: ['id' => $id], headers: self::scopeHeaders(), user: self::adminUser()));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame($id, $data['id']);
        self::assertCount(1, $data['renewals']);
        self::assertSame('succeeded', $data['renewals'][0]['state']);
    }

    public function testShowReturns404ForMissingSubscription(): void
    {
        $response = $this->controller->show($this->req(params: ['id' => 'nope'], headers: self::scopeHeaders(), user: self::adminUser()));
        self::assertSame(404, $response->statusCode());
    }

    public function testShowWithoutIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->controller->show($this->req(headers: self::scopeHeaders(), user: self::adminUser()));
    }

    public function testSummaryAggregatesWindowAndRevenue(): void
    {
        $active = $this->seedSubscription('active', 'default', 'plan-year', 1200000, 'year');
        $this->seedSubscription('cancelled');
        $this->seedAttempt($active, 'succeeded', 'ok-key');

        $response = $this->controller->summary($this->req(headers: self::scopeHeaders(), user: self::adminUser()));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame(1, $data['active']);
        self::assertSame(1, $data['cancelled']);
        self::assertSame(0.5, $data['churn_rate']);
        self::assertSame(100000, $data['active_recurring_revenue']['VND']);
        self::assertSame(1200000, $data['renewal_revenue']['VND']['amount_minor']);
        self::assertSame(0, $data['payment_failure_queue']);
    }

    public function testSummaryRejectsInvalidWindow(): void
    {
        $response = $this->controller->summary($this->req(
            query: ['from' => '2026-06-01', 'to' => '2026-01-01'],
            headers: self::scopeHeaders(), user: self::adminUser(),
        ));
        self::assertSame(422, $response->statusCode());
    }

    public function testSummaryRejectsUnauthorizedScope(): void
    {
        $response = $this->controller->summary($this->req(headers: self::scopeHeaders(['X-Tenant-Id' => 'tenant-a']), user: self::adminUser()));
        self::assertSame(403, $response->statusCode());
    }

    public function testRetryQueuesRenewalAndAudits(): void
    {
        Queue::fake();
        $subscriptionId = $this->seedSubscription('active');
        $attemptId = $this->seedAttempt($subscriptionId, 'failed');

        $response = $this->controller->retry($this->req(
            'POST', ['id' => $attemptId], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'retry-1']),
            self::adminUser(),
        ));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame($attemptId, $data['attempt_id']);
        self::assertSame('pending', $data['state']);
        Queue::assertPushed(SubscriptionRenewalJob::class);
        $row = Database::connection()->query(
            "SELECT COUNT(*) FROM subscription_renewal_attempts WHERE idempotency_key = 'admin-renewal:{$attemptId}:retry-1'",
        )->fetchColumn();
        self::assertSame(1, (int) $row);
    }

    public function testRetryRejectsInvalidKey(): void
    {
        $response = $this->controller->retry($this->req(
            'POST', ['id' => 'whatever'], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => ' bad key ']),
            self::adminUser(),
        ));
        self::assertSame(422, $response->statusCode());
    }

    public function testRetryReturns409ForMissingAttempt(): void
    {
        $response = $this->controller->retry($this->req(
            'POST', ['id' => 'missing'], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'retry-2']),
            self::adminUser(),
        ));
        self::assertSame(409, $response->statusCode());
    }

    public function testRetryReturns409ForNonFailedAttempt(): void
    {
        $subscriptionId = $this->seedSubscription('active');
        $attemptId = $this->seedAttempt($subscriptionId, 'succeeded');

        $response = $this->controller->retry($this->req(
            'POST', ['id' => $attemptId], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'retry-3']),
            self::adminUser(),
        ));
        self::assertSame(409, $response->statusCode());
    }

    public function testRetryReplaysPreviousResultFromAudit(): void
    {
        $subscriptionId = $this->seedSubscription('active');
        $attemptId = $this->seedAttempt($subscriptionId, 'failed');
        $result = ['attempt_id' => $attemptId, 'state' => 'pending', 'idempotency_key' => 'retry-4'];
        Database::table('commerce_audit_events')->insert([
            'id' => Ids::new(), 'action' => 'admin.subscription.retry', 'actor' => 'admin@example.com',
            'payload_json' => json_encode(['attempt_id' => $attemptId, 'idempotency_key' => 'retry-4', 'correlation_id' => '', 'result' => $result], JSON_THROW_ON_ERROR),
            'tenant_id' => null, 'seller_id' => null, 'site_id' => null,
            'store_id' => 'default', 'channel_id' => 'default', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $response = $this->controller->retry($this->req(
            'POST', ['id' => $attemptId], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'retry-4']),
            self::adminUser(),
        ));
        self::assertSame(200, $response->statusCode());
        self::assertSame($result, self::data($response));
    }

    public function testRetryReturns409WhenRenewalKeyAlreadyUsed(): void
    {
        $subscriptionId = $this->seedSubscription('active');
        $attemptId = $this->seedAttempt($subscriptionId, 'failed');
        $this->seedAttempt($subscriptionId, 'pending', 'admin-renewal:' . $attemptId . ':retry-5');

        $response = $this->controller->retry($this->req(
            'POST', ['id' => $attemptId], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'retry-5']),
            self::adminUser(),
        ));
        self::assertSame(409, $response->statusCode());
    }

    public function testRetryRejectsUnauthorizedScope(): void
    {
        $response = $this->controller->retry($this->req(
            'POST', ['id' => 'x'], [], array_merge(self::scopeHeaders(['X-Tenant-Id' => 'tenant-a']), ['Idempotency-Key' => 'retry-6']),
            self::adminUser(),
        ));
        self::assertSame(403, $response->statusCode());
    }
}
