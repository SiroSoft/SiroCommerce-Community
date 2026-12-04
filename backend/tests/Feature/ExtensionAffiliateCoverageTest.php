<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\Affiliate\AffiliateService;
use App\Extensions\Siro\Affiliate\Extension as AffiliateExtension;
use App\Models\Order;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Affiliate (siro/affiliate).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionAffiliateTest: onPaymentCaptured catch, accrue ledger
 * insert failure, referrer duplicate, attribute insert failure,
 * assertOrderScope channel mismatch, referrers endpoint, overview
 * paid/pending sums + table mapping, payout success/invalid/
 * unknown, and Extension::config(). Harness copied from
 * ExtensionAffiliateTest (including the Pro license setup).
 */
final class ExtensionAffiliateCoverageTest extends TestCase
{
    private const ENV_KEYS = [
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_LICENSE_PUBLIC_KEY_FILE',
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_STORE_FILE',
    ];

    private Router $router;

    /** @var array<string, string> */
    private array $originalEnv = [];

    private string $tempDir = '';

    private int $licenseCounter = 0;

    /** @var \OpenSSLAsymmetricKey */
    private mixed $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        ExtensionRegistry::reset();
        AffiliateService::listen(false);

        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $_ENV)) {
                $env = $_ENV[$key];
                $this->originalEnv[$key] = is_scalar($env) ? (string) $env : '';
            }
            $this->setEnv($key, null);
        }

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-affiliate-cov-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($key, 'Unable to generate RSA key pair for affiliate tests');
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        $this->privateKey = $key;
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $details['key']);

        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        AffiliateService::listen(false);

        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $this->originalEnv)) {
                $this->setEnv($key, $this->originalEnv[$key]);
            } else {
                $this->setEnv($key, null);
            }
        }

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key]);
            putenv($key);
            return;
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function activateLicense(): void
    {
        $now = time();
        $payload = [
            'license_id' => 'lic_affiliate',
            'customer_id' => 'cust_affiliate',
            'edition' => 'pro',
            'extensions' => ['siro/affiliate'],
            'features' => ['affiliate'],
            'issued_at' => gmdate('Y-m-d\TH:i:s\Z', $now - 3600),
            'not_before' => gmdate('Y-m-d\TH:i:s\Z', $now - 3600),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 3600),
            'grace_days' => 30,
        ];
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        self::assertTrue(openssl_sign($canonical, $signature, $this->privateKey, OPENSSL_ALGO_SHA256));
        $license = json_encode(
            ['payload' => $payload, 'signature' => base64_encode($signature)],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        $this->licenseCounter++;
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'active-' . $this->licenseCounter . '.json';
        self::assertNotFalse(file_put_contents($file, $license));
        $this->setEnv('EXTENSION_LICENSE_FILE', $file);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $e) {
            $response = $e->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web', ?string $key = null): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $key ?? ('aff-cov-' . bin2hex(random_bytes(6))),
        ];
        if ($access !== null && $access !== '') {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'aff-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function createOrder(string $id, string $store = 'default', string $channel = 'web', int $total = 100000): void
    {
        Order::create([
            'id' => $id,
            'number' => 'AFF-' . strtoupper(bin2hex(random_bytes(3))),
            'currency' => 'VND',
            'subtotal_minor' => $total,
            'grand_total_minor' => $total,
            'state' => 'paid',
            'idempotency_key' => 'aff-order-' . $id,
            'store_id' => $store,
            'channel_id' => $channel,
        ]);
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'aff-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'aff', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    private function enableAffiliate(): void
    {
        // Pro commercial flip: enable requires a valid license listing the extension.
        $this->activateLicense();
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AffiliateExtension())->manifest()));
        $service->enable('siro/affiliate');
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    private function plugin(): AffiliateService
    {
        return new AffiliateService();
    }

    /**
     * Seed a ledger row directly.
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedLedgerRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => 'ord-' . bin2hex(random_bytes(4)),
            'code' => 'COVREF', 'amount_minor' => 5000, 'currency' => 'VND',
            'state' => 'pending', 'created_at' => $now,
        ], $overrides);
        Database::table('ext_affiliate_ledger')->insert($row);
        return (string) $row['id'];
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    private function abortTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'cov-abort'); END;"
        );
    }

    private function dropTrigger(string $name): void
    {
        Database::connection()->exec('DROP TRIGGER IF EXISTS ' . $name);
    }

    // ------------------------------------------------------------ listener catch + accrue failure (38-39, 79, 81)

    public function testOnPaymentCapturedFailureIsLogged(): void
    {
        $this->enableAffiliate();
        AffiliateService::listen(true);
        // Dropping the orders table makes the accrual query throw; the
        // static listener swallows it instead of breaking the flow.
        $this->dropTable('orders');
        try {
            AffiliateService::onPaymentCaptured(['order_id' => 'ord-1']);
        } finally {
            AffiliateService::listen(false);
        }
        $this->addToAssertionCount(1);
    }

    public function testAccrueLedgerInsertFailureReturnsNull(): void
    {
        $this->enableAffiliate();
        $this->createOrder('ord-1');
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
        $this->plugin()->attribute($this->scope(), 'ord-1', 'COVREF');
        $this->abortTrigger('cov_trg_aff_led_ins', 'ext_affiliate_ledger', 'BEFORE INSERT');
        try {
            $result = $this->plugin()->accrueFromOrder(['order_id' => 'ord-1']);
        } finally {
            $this->dropTrigger('cov_trg_aff_led_ins');
        }
        self::assertNull($result, 'No winner row exists, so the failed accrual returns null');
        self::assertCount(0, Database::table('ext_affiliate_ledger')->where('order_id', 'ord-1')->get());
    }

    // ------------------------------------------------------------ referrer duplicate (101-102)

    public function testCreateReferrerDuplicateThrows(): void
    {
        $this->enableAffiliate();
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Referral code is taken');
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
    }

    // ------------------------------------------------------------ attribute failure + channel scope (125-128, 252)

    public function testAttributeInsertFailureRethrows(): void
    {
        $this->enableAffiliate();
        $this->createOrder('ord-1');
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
        $this->abortTrigger('cov_trg_aff_attr_ins', 'ext_affiliate_attributions', 'BEFORE INSERT');
        try {
            $this->plugin()->attribute($this->scope(), 'ord-1', 'COVREF');
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Attribution failed', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_aff_attr_ins');
        }
    }

    public function testAttributeRejectsOrderFromAnotherChannel(): void
    {
        $this->enableAffiliate();
        $this->createOrder('ord-1', 'default', 'web');
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Order does not belong to this channel');
        $this->plugin()->attribute($this->scope('default', 'mobile'), 'ord-1', 'COVREF');
    }

    // ------------------------------------------------------------ referrers endpoint (41, 45)

    public function testReferrersReturnsRows(): void
    {
        $this->enableAffiliate();
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
        $admin = $this->token('admin');
        $result = $this->call('GET', '/api/ext/siro/affiliate/referrals', [], $this->headers($admin['access']));
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertCount(1, $result['json']['data'] ?? []);
        self::assertSame('COVREF', $result['json']['data'][0]['code'] ?? null);
    }

    // ------------------------------------------------------------ controller scope-400s (42-43, 58-59, 110-111)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableAffiliate();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $referrers = $this->call('GET', '/api/ext/siro/affiliate/referrals', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $referrers['status'], 'referrers without scope: ' . json_encode($referrers['json']));

        $overview = $this->call('GET', '/api/ext/siro/affiliate/admin/overview', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $overview['status'], 'overview without scope: ' . json_encode($overview['json']));

        $payout = $this->call('POST', '/api/ext/siro/affiliate/ledger/payout', ['ledger_id' => 'cov-id-1', 'to' => 'approved'], $noScope);
        self::assertSame(400, $payout['status'], 'payout without scope: ' . json_encode($payout['json']));
    }

    // ------------------------------------------------------------ attribute 409 (33-34)

    public function testAttributeInsertFailureReturns409(): void
    {
        $this->enableAffiliate();
        $this->createOrder('ord-1');
        $this->plugin()->createReferrer($this->scope(), 'COVREF');
        $viewer = $this->token('viewer');
        $this->abortTrigger('cov_trg_aff_attr_ins2', 'ext_affiliate_attributions', 'BEFORE INSERT');
        try {
            $result = $this->call('POST', '/api/ext/siro/affiliate/referrals/attribute', ['order_id' => 'ord-1', 'code' => 'COVREF'], $this->headers($viewer['access']));
        } finally {
            $this->dropTrigger('cov_trg_aff_attr_ins2');
        }
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ overview sums + table (66-67, 84-86)

    public function testOverviewSumsPaidAndPending(): void
    {
        $this->enableAffiliate();
        $this->seedLedgerRow(['order_id' => 'ord-paid', 'amount_minor' => 5000, 'state' => 'paid']);
        $this->seedLedgerRow(['order_id' => 'ord-pend', 'amount_minor' => 3000, 'state' => 'pending']);
        $admin = $this->token('admin');
        $result = $this->call('GET', '/api/ext/siro/affiliate/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        $stats = [];
        foreach ($result['json']['data']['stats'] ?? [] as $stat) {
            $stats[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertSame('5000', $stats['Paid out (minor)'] ?? null);
        self::assertSame('3000', $stats['Pending (minor)'] ?? null);
        self::assertCount(2, $result['json']['data']['table']['rows'] ?? []);
        self::assertSame('5000', $result['json']['data']['table']['rows'][0]['amount_minor'] ?? null);
    }

    // ------------------------------------------------------------ payout (105, 107-109, 112-113, 114-115)

    public function testPayoutSuccess(): void
    {
        $this->enableAffiliate();
        $id = $this->seedLedgerRow(['state' => 'pending']);
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/affiliate/ledger/payout', ['ledger_id' => $id, 'to' => 'approved'], $this->headers($admin['access']));
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertSame('approved', $result['json']['data']['state'] ?? null);
    }

    public function testPayoutInvalidTransitionReturns422(): void
    {
        $this->enableAffiliate();
        $id = $this->seedLedgerRow(['state' => 'pending']);
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/affiliate/ledger/payout', ['ledger_id' => $id, 'to' => 'paid'], $this->headers($admin['access']));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testPayoutUnknownLedgerReturns404(): void
    {
        $this->enableAffiliate();
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/affiliate/ledger/payout', ['ledger_id' => 'no-such-ledger', 'to' => 'approved'], $this->headers($admin['access']));
        self::assertSame(404, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (65)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new AffiliateExtension())->config();
        self::assertSame(['commission_rate' => 0.05], $config);
    }
}
