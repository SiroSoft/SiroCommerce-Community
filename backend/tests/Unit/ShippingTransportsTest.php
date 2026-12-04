<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Platform\Infrastructure\DhlHttpTransport;
use App\Modules\Shipping\Infrastructure\GhnHttpTransport;
use App\Modules\Shipping\Infrastructure\ViettelPostHttpTransport;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubServer;

/**
 * GHN / ViettelPost / DHL HTTP transports against the local stub server
 * (TLS via socat, self-signed cert). Http::verify(false) + SSRF off are
 * flipped once per process by StubServer::allowStubTls(); no test in this
 * repo asserts those defaults (verified 3 Dec 2026).
 */
final class ShippingTransportsTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'APP_ENV', 'GHN_ENV', 'GHN_API_URL', 'GHN_TOKEN', 'GHN_SHOP_ID', 'GHN_HTTP_TIMEOUT',
        'VIETTELPOST_API_URL', 'VIETTELPOST_USERNAME', 'VIETTELPOST_PASSWORD', 'VIETTELPOST_HTTP_TIMEOUT',
        'DHL_HTTP_TIMEOUT', 'DHL_HTTP_RETRIES', 'DHL_CIRCUIT_FAILURE_THRESHOLD', 'DHL_CIRCUIT_COOLDOWN',
    ];

    public static function setUpBeforeClass(): void
    {
        StubServer::start();
        StubServer::allowStubTls();
    }

    public static function tearDownAfterClass(): void
    {
        StubServer::stop();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            unset($_ENV[$key]);
            putenv($key);
        }
        StubServer::clearCaptured();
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

    private function ghn(): GhnHttpTransport
    {
        return new GhnHttpTransport(StubServer::tlsBase(), 'ghn-token', 'shop-1');
    }

    private function viettel(): ViettelPostHttpTransport
    {
        return new ViettelPostHttpTransport(StubServer::tlsBase(), 'vtp-user', 'vtp-pass');
    }

    private function dhl(): DhlHttpTransport
    {
        return new DhlHttpTransport(StubServer::tlsBase(), 'dhl-key', 'dhl-secret');
    }

    // ---- GHN ----

    public function testGhnRatesReturnsDecodedFeeAndSendsAuthHeaders(): void
    {
        $result = $this->ghn()->request('rates', ['from' => 'HCMC', 'to' => 'HN', 'weight' => 500]);
        self::assertSame(50000, $result['data']['total']);
        $last = StubServer::lastCaptured();
        self::assertNotNull($last);
        self::assertSame('/shiip/public-api/v2/shipping-order/fee', $last['path']);
        self::assertSame('ghn-token', $last['headers']['token'] ?? null);
        self::assertSame('shop-1', $last['headers']['shopid'] ?? null);
    }

    public function testGhnCreateShipmentAndCancel(): void
    {
        self::assertSame('GHN-1', $this->ghn()->request('create_shipment', ['order_id' => 'o-1'])['data']['order_code']);
        self::assertSame('GHN-1', $this->ghn()->request('create_return_label', ['order_id' => 'o-1'])['data']['order_code']);
        self::assertSame('GHN-1', $this->ghn()->request('cancel', ['order_code' => 'GHN-1'])['data']['order_code']);
    }

    public function testGhnTrackUsesGetWithOrderCode(): void
    {
        $result = $this->ghn()->request('track', ['order_code' => 'GHN-1']);
        self::assertSame('delivered', $result['data']['status']);
        $last = StubServer::lastCaptured();
        self::assertSame('GET', $last['method']);
        self::assertSame('GHN-1', $last['query']['order_code'] ?? null);
    }

    public function testGhnRejectsUnknownOperationWithoutNetwork(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported GHN operation');
        $this->ghn()->request('teleport', []);
    }

    public function testGhnRejectedHttpStatusThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GHN request was rejected with HTTP 500');
        $this->ghn()->request('rates', ['stub_fail' => 500]);
    }

    public function testGhnEmptyBodyThrowsInvalidResponse(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GHN returned an invalid response');
        $this->ghn()->request('rates', ['stub_empty' => true]);
    }

    public function testGhnConstructorValidation(): void
    {
        $caught = 0;
        foreach ([
            ['http://example.test', 't', 's'],
            ['not-a-url', 't', 's'],
            ['https://example.test', '', 's'],
            ['https://example.test', 't', ''],
        ] as [$url, $token, $shop]) {
            try {
                new GhnHttpTransport($url, $token, $shop);
                self::fail('Expected RuntimeException for ' . $url);
            } catch (\RuntimeException) {
                $caught++;
            }
        }
        self::assertSame(4, $caught);
    }

    public function testGhnFromEnvironmentDefaultsAndGuards(): void
    {
        $this->setEnv(['GHN_TOKEN' => 'tok', 'GHN_SHOP_ID' => 'shop']);
        $transport = GhnHttpTransport::fromEnvironment();
        self::assertInstanceOf(GhnHttpTransport::class, $transport);

        $this->setEnv(['APP_ENV' => 'production', 'GHN_ENV' => 'sandbox']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Sandbox GHN transport is forbidden in production');
        GhnHttpTransport::fromEnvironment();
    }

    public function testGhnFromEnvironmentRejectsUnknownModeAndMissingCredentials(): void
    {
        $this->setEnv(['GHN_ENV' => 'weird', 'GHN_TOKEN' => 't', 'GHN_SHOP_ID' => 's']);
        try {
            GhnHttpTransport::fromEnvironment();
            self::fail('Expected RuntimeException for bad GHN_ENV');
        } catch (\RuntimeException $e) {
            self::assertSame('GHN_ENV must be sandbox or production', $e->getMessage());
        }

        $this->setEnv(['GHN_ENV' => 'sandbox', 'GHN_TOKEN' => '', 'GHN_SHOP_ID' => '']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GHN_TOKEN and GHN_SHOP_ID are required');
        GhnHttpTransport::fromEnvironment();
    }

    // ---- ViettelPost ----

    public function testViettelPostRatesLogsInOnceAndReusesToken(): void
    {
        $transport = $this->viettel();
        $result = $transport->request('rates', ['from' => 'HCMC', 'weight' => 100]);
        self::assertSame(10000, $result['data'][0]['price']);
        $result2 = $transport->request('rates', ['from' => 'HCMC', 'weight' => 200]);
        self::assertSame(10000, $result2['data'][0]['price']);

        $captured = StubServer::captured();
        $logins = array_filter($captured, static fn (array $row): bool => $row['path'] === '/v2/user/Login');
        self::assertCount(1, $logins, 'login must happen once; token is cached');
        $rateCalls = array_filter($captured, static fn (array $row): bool => $row['path'] === '/v2/order/getPriceAll');
        self::assertCount(2, $rateCalls);
        $lastRate = end($rateCalls);
        self::assertSame('vtp-token-1', $lastRate['headers']['token'] ?? null);
    }

    public function testViettelPostCreateCancelAndTrack(): void
    {
        self::assertSame('VTP-1', $this->viettel()->request('create_shipment', ['order_id' => 'o-1'])['data']['orderCode']);
        self::assertSame('VTP-1', $this->viettel()->request('create_return_label', ['order_id' => 'o-1'])['data']['orderCode']);
        self::assertTrue($this->viettel()->request('cancel', ['orderCode' => 'VTP-1'])['data']);
        self::assertSame('ok', $this->viettel()->request('track', ['orderCode' => 'VTP-1'])['data'][0]['status']);
    }

    public function testViettelPostRejectsUnknownOperation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported ViettelPost operation');
        $this->viettel()->request('teleport', []);
    }

    public function testViettelPostLoginRejectionThrows(): void
    {
        $transport = new ViettelPostHttpTransport(StubServer::tlsBase(), 'bad-user', 'x');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ViettelPost authentication was rejected');
        $transport->request('rates', []);
    }

    public function testViettelPostLoginWithoutTokenThrows(): void
    {
        $transport = new ViettelPostHttpTransport(StubServer::tlsBase(), 'notoken-user', 'x');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ViettelPost authentication returned no token');
        $transport->request('rates', []);
    }

    public function testViettelPostRejectedAndEmptyResponsesThrow(): void
    {
        try {
            $this->viettel()->request('rates', ['stub_fail' => 500]);
            self::fail('Expected RuntimeException for 500');
        } catch (\RuntimeException $e) {
            self::assertSame('ViettelPost request was rejected with HTTP 500', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ViettelPost returned an invalid response');
        $this->viettel()->request('rates', ['stub_empty' => true]);
    }

    public function testViettelPostConstructorAndFromEnvironment(): void
    {
        try {
            new ViettelPostHttpTransport('http://example.test', 'u', 'p');
            self::fail('Expected RuntimeException for http URL');
        } catch (\RuntimeException $e) {
            self::assertSame('ViettelPost API URL must be an HTTPS endpoint', $e->getMessage());
        }
        try {
            new ViettelPostHttpTransport('https://example.test', '', '');
            self::fail('Expected RuntimeException for missing credentials');
        } catch (\RuntimeException $e) {
            self::assertSame('VIETTELPOST_USERNAME and VIETTELPOST_PASSWORD are required', $e->getMessage());
        }
        $this->setEnv(['VIETTELPOST_USERNAME' => 'u', 'VIETTELPOST_PASSWORD' => 'p']);
        self::assertInstanceOf(ViettelPostHttpTransport::class, ViettelPostHttpTransport::fromEnvironment());
    }

    // ---- DHL ----

    public function testDhlRateCreateReturnCancelAndTrack(): void
    {
        $this->setEnv(['DHL_HTTP_RETRIES' => '0']);
        self::assertSame(12345, $this->dhl()->request('rate', ['weight' => 1])['rates'][0]['totalPrice']);
        self::assertSame('DHL-1', $this->dhl()->request('create_shipment', ['order_id' => 'o-1'])['shipmentId']);
        self::assertSame('DHL-R1', $this->dhl()->request('create_return_label', ['order_id' => 'o-1'])['labelId']);
        self::assertTrue($this->dhl()->request('cancel_shipment', ['shipmentId' => 'DHL-1'])['cancelled']);
        self::assertSame('transit', $this->dhl()->request('track', ['shipmentId' => 'DHL-1'])['shipments'][0]['status']);
    }

    public function testDhlSendsBasicAuthAndIdempotencyKey(): void
    {
        $this->setEnv(['DHL_HTTP_RETRIES' => '0']);
        $this->dhl()->request('rate', ['weight' => 1, 'idempotency_key' => 'dhl-key-1']);
        $last = StubServer::lastCaptured();
        self::assertSame('Basic ' . base64_encode('dhl-key:dhl-secret'), $last['headers']['authorization'] ?? null);
        self::assertSame('dhl-key-1', $last['headers']['idempotency-key'] ?? null);
    }

    public function testDhlRejectsUnknownOperation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported DHL operation');
        $this->dhl()->request('teleport', []);
    }

    public function testDhlNonRetryableRejectionThrows(): void
    {
        $this->setEnv(['DHL_HTTP_RETRIES' => '0']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DHL provider rejected operation: 400');
        $this->dhl()->request('rate', ['stub_fail' => 400]);
    }

    public function testDhlRetryableResponseReturnsUnknownAfterRetries(): void
    {
        $this->setEnv(['DHL_HTTP_RETRIES' => '0']);
        $result = $this->dhl()->request('rate', ['stub_fail' => 500]);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.unavailable', $result['error_code']);
        self::assertTrue($result['retryable']);
    }

    public function testDhlCircuitOpensAfterThresholdFailures(): void
    {
        $this->setEnv(['DHL_HTTP_RETRIES' => '0', 'DHL_CIRCUIT_FAILURE_THRESHOLD' => '1']);
        $transport = $this->dhl();
        $first = $transport->request('rate', ['stub_fail' => 500]);
        self::assertSame('provider.unavailable', $first['error_code']);
        $callsBefore = count(StubServer::captured());
        $second = $transport->request('rate', ['weight' => 1]);
        self::assertSame('provider.circuit_open', $second['error_code']);
        self::assertSame($callsBefore, count(StubServer::captured()), 'open circuit must not hit the network');
    }

    public function testDhlTransportFailureReturnsUnknown(): void
    {
        $this->setEnv(['DHL_HTTP_RETRIES' => '0']);
        // Closed port: curl fails fast; transport maps it to unknown/timeout.
        $transport = new DhlHttpTransport('https://127.0.0.1:9', 'k', 's');
        $result = $transport->request('rate', ['weight' => 1]);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.timeout_or_transport', $result['error_code']);
    }

    public function testDhlConstructorValidation(): void
    {
        foreach ([
            ['http://example.test', 'k', 's'],
            ['https://example.test', '', 's'],
            ['https://example.test', 'k', ''],
        ] as [$url, $key, $secret]) {
            try {
                new DhlHttpTransport($url, $key, $secret);
                self::fail('Expected RuntimeException');
            } catch (\RuntimeException $e) {
                self::assertSame('DHL production credentials and HTTPS endpoint are required', $e->getMessage());
            }
        }
    }
}
