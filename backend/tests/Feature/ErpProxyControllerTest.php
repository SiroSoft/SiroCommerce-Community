<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ErpProxyController;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\Support\StubServer;
use Tests\TestCase;

/**
 * ErpProxyController — loyalty evaluate + subscription renew proxy to ERP
 * Lite. Live ERP calls are never made: the client points at the local stub
 * server (plain HTTP).
 */
final class ErpProxyControllerTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private ErpProxyController $controller;

    public static function setUpBeforeClass(): void
    {
        StubServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        StubServer::stop();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ErpProxyController();
        foreach (['ERP_LITE_URL', 'ERP_WEBHOOK_SECRET', 'ERP_LITE_SECRET', 'ERP_STORE_ID', 'ERP_CHANNEL_ID'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            unset($_ENV[$key]);
            putenv($key);
        }
        $_ENV['ERP_LITE_URL'] = StubServer::httpBase();
        putenv('ERP_LITE_URL=' . StubServer::httpBase());
        $_ENV['ERP_WEBHOOK_SECRET'] = 's3cret';
        putenv('ERP_WEBHOOK_SECRET=s3cret');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    public function testLoyaltyEvaluate(): void
    {
        StubServer::clearCaptured();
        $request = new Request('POST', '/api/erp/loyalty/evaluate', [], [
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'Idempotency-Key' => 'loy-1',
        ], [
            'customer_id' => 'c-1', 'order_id' => 'ord-1', 'order_total_minor' => 250000, 'currency' => 'VND',
        ]);
        $response = $this->controller->loyaltyEvaluate($request);
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('gold', self::data($response)['tier']);
        self::assertSame(100, (int) self::data($response)['points']);
        $last = StubServer::lastCaptured();
        self::assertNotNull($last);
        self::assertSame('loy-1', $last['headers']['Idempotency-Key'] ?? $last['headers']['idempotency-key'] ?? null);
    }

    public function testLoyaltyEvaluateDefaults(): void
    {
        StubServer::clearCaptured();
        $request = new Request('POST', '/api/erp/loyalty/evaluate', [], [], [
            'customer_id' => 'c-1', 'order_id' => 'ord-9', 'order_total_minor' => 1000,
        ]);
        $response = $this->controller->loyaltyEvaluate($request);
        self::assertSame(200, $response->statusCode());
        $last = StubServer::lastCaptured();
        self::assertNotNull($last);
        self::assertSame('erp-loyalty-ord-9', $last['headers']['Idempotency-Key'] ?? $last['headers']['idempotency-key'] ?? null);
        $body = json_decode((string) ($last['body'] ?? ''), true);
        self::assertSame('VND', $body['currency']);
        self::assertSame('default', $body['store_id']);
        self::assertSame('web', $body['channel_id']);
    }

    public function testSubscriptionRenew(): void
    {
        StubServer::clearCaptured();
        $request = new Request('POST', '/api/erp/subscriptions/sub-1/renew', [], [
            'Idempotency-Key' => 'renew-1',
        ], [
            'period' => '2026-12', 'amount_minor' => 99000, 'currency' => 'VND',
        ]);
        $request->setParams(['id' => 'sub-1']);
        $response = $this->controller->subscriptionRenew($request);
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('active', self::data($response)['state']);
        $last = StubServer::lastCaptured();
        self::assertNotNull($last);
        self::assertSame('renew-1', $last['headers']['Idempotency-Key'] ?? $last['headers']['idempotency-key'] ?? null);
    }

    public function testSubscriptionRenewDefaultKey(): void
    {
        StubServer::clearCaptured();
        $request = new Request('POST', '/api/erp/subscriptions/sub-2/renew', [], [], [
            'period' => '2026-12',
        ]);
        $request->setParams(['id' => 'sub-2']);
        $response = $this->controller->subscriptionRenew($request);
        self::assertSame(200, $response->statusCode());
        $last = StubServer::lastCaptured();
        self::assertNotNull($last);
        self::assertSame('sub-sub-2-2026-12', $last['headers']['Idempotency-Key'] ?? $last['headers']['idempotency-key'] ?? null);
    }
}
