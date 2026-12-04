<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ErpLiteClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubServer;

/**
 * ErpLiteClient: config gating, HMAC signature/verify, and the outbound
 * post() paths. Live ERP calls are never made: the configured case points
 * at the local stub server (plain HTTP) or a closed port.
 */
final class ErpLiteClientTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    public static function tearDownAfterClass(): void
    {
        StubServer::stop();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ERP_LITE_URL', 'ERP_WEBHOOK_SECRET', 'ERP_LITE_SECRET', 'ERP_STORE_ID', 'ERP_CHANNEL_ID'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            unset($_ENV[$key]);
            putenv($key);
        }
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

    private function setEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    public function testNotConfiguredWhenUrlOrSecretMissing(): void
    {
        self::assertFalse((new ErpLiteClient())->isConfigured());
        $this->setEnv(['ERP_LITE_URL' => 'https://erp.example.test']);
        self::assertFalse((new ErpLiteClient())->isConfigured());
        $this->setEnv(['ERP_LITE_URL' => '', 'ERP_WEBHOOK_SECRET' => 's3cret']);
        self::assertFalse((new ErpLiteClient())->isConfigured());
    }

    public function testConfiguredWhenUrlAndSecretPresent(): void
    {
        $this->setEnv(['ERP_LITE_URL' => 'https://erp.example.test', 'ERP_LITE_SECRET' => 's3cret']);
        self::assertTrue((new ErpLiteClient())->isConfigured());
    }

    public function testUnconfiguredCallsReturnSimulatedPayloadWithoutNetwork(): void
    {
        $client = new ErpLiteClient();
        $loyalty = $client->loyaltyEvaluate(['customer_id' => 'c-1'], 'key-1');
        self::assertSame(false, $loyalty['configured']);
        self::assertSame(true, $loyalty['simulated']);
        self::assertSame('/api/v2/loyalty/tiers/evaluate', $loyalty['path']);
        self::assertSame('c-1', $loyalty['body']['customer_id'] ?? null);

        $renew = $client->subscriptionRenew('sub-1', ['x' => 1], 'key-2');
        self::assertSame('/api/v2/billing/subscriptions/sub-1/renew', $renew['path']);
        $pos = $client->posPlace(['total_minor' => 100], 'key-3');
        self::assertSame('/api/v2/pos/orders', $pos['path']);
    }

    public function testSignatureAndVerifyRoundTrip(): void
    {
        $json = '{"order_id":"o-1"}';
        $sig = ErpLiteClient::signature($json, 's3cret');
        self::assertSame('sha256=' . hash_hmac('sha256', $json, 's3cret'), $sig);
        self::assertTrue(ErpLiteClient::verify($json, $sig, 's3cret'));
        self::assertFalse(ErpLiteClient::verify($json, $sig, 'wrong'));
        self::assertFalse(ErpLiteClient::verify($json, 'sha256=' . hash_hmac('sha256', $json, 'wrong'), 's3cret'));
        self::assertFalse(ErpLiteClient::verify($json, '', 's3cret'));
        self::assertFalse(ErpLiteClient::verify($json, $sig, ''));
    }

    public function testConfiguredPostReturnsDecodedJsonFromStub(): void
    {
        StubServer::start();
        $this->setEnv(['ERP_LITE_URL' => StubServer::httpBase(), 'ERP_WEBHOOK_SECRET' => 's3cret']);
        $client = new ErpLiteClient();
        self::assertTrue($client->isConfigured());
        $result = $client->loyaltyEvaluate(['customer_id' => 'c-1'], 'key-1');
        self::assertSame('gold', $result['tier']);
        self::assertSame(100, $result['points']);

        $renew = $client->subscriptionRenew('sub-1', [], 'key-2');
        self::assertSame('active', $renew['state']);
        $pos = $client->posPlace(['total_minor' => 100], 'key-3');
        self::assertSame('pos-1', $pos['order_id']);
    }

    public function testConfiguredPostReturnsRawBodyWhenResponseIsNotJson(): void
    {
        StubServer::start();
        $this->setEnv(['ERP_LITE_URL' => StubServer::httpBase(), 'ERP_WEBHOOK_SECRET' => 's3cret']);
        $result = (new ErpLiteClient())->loyaltyEvaluate(['customer_id' => 'c-1', 'stub_raw' => true], 'key-1');
        self::assertSame(200, $result['status']);
        self::assertSame('plain-text-non-json', $result['raw']);
    }

    public function testConfiguredButUnreachableReturnsSimulatedError(): void
    {
        // Closed port on loopback: connection refused immediately, no timeout wait.
        $this->setEnv(['ERP_LITE_URL' => 'http://127.0.0.1:1', 'ERP_WEBHOOK_SECRET' => 's3cret']);
        $result = (new ErpLiteClient())->loyaltyEvaluate(['customer_id' => 'c-1'], 'key-1');
        self::assertSame(true, $result['simulated']);
        self::assertSame('ERP Lite unreachable', $result['error']);
    }
}
