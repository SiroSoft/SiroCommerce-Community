<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\LicensePortal\Extension as LicensePortalExtension;
use App\Extensions\Siro\LicensePortal\LicensePortalService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionLicenseIssuer;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shared\Hooks\HookBus;
use App\Providers\CommerceServiceProvider;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Mailer;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Lane B — LicensePortal delivery coverage: assign (reference-only,
 * signed-license, validation, replay), list filters, revoke, rotate,
 * download single-use/expiry/revoked paths, order.paid sync, and the
 * admin + download controller surface.
 */
final class ExtensionLicensePortalCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var array<string, string> */
    private array $originalEnv = [];

    private string $privateKeyPem = '';

    private string $publicKeyPem = '';

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        class_exists(LicensePortalExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        Mailer::reset();
        $this->sent = [];
        $sent = &$this->sent;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
        foreach (['EXTENSION_LICENSE_PRIVATE_KEY', 'EXTENSION_LICENSE_PUBLIC_KEY', 'LICENSE_PORTAL_SKU_MAP', 'APP_URL'] as $key) {
            if (array_key_exists($key, $_ENV)) {
                $env = $_ENV[$key];
                $this->originalEnv[$key] = is_scalar($env) ? (string) $env : '';
            }
            $this->setEnv($key, null);
        }
        [$this->privateKeyPem, $this->publicKeyPem] = $this->generateKeyPair();
        $this->setEnv('EXTENSION_LICENSE_PRIVATE_KEY', $this->privateKeyPem);
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $this->publicKeyPem);
        // boot() registers listeners only once per process (static
        // $booted); reset it so every test gets fresh listeners.
        $booted = (new \ReflectionClass(LicensePortalExtension::class))->getProperty('booted');
        $booted->setAccessible(true);
        $booted->setValue(null, false);
        LicensePortalService::listen(false);
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        Mailer::reset();
        LicensePortalService::listen(false);
        $this->resetMountedRoutes();
        foreach (['EXTENSION_LICENSE_PRIVATE_KEY', 'EXTENSION_LICENSE_PUBLIC_KEY', 'LICENSE_PORTAL_SKU_MAP', 'APP_URL'] as $key) {
            if (array_key_exists($key, $this->originalEnv)) {
                $this->setEnv($key, $this->originalEnv[$key]);
            } else {
                $this->setEnv($key, null);
            }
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

    /** @return array{0: string, 1: string} */
    private function generateKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'Unable to generate RSA key pair');
        $privatePem = '';
        self::assertTrue(openssl_pkey_export($key, $privatePem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        return [$privatePem, $details['key']];
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(\App\Modules\Extension\Application\ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, raw: string}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $query = [];
        $cleanPath = $path;
        $question = strpos($path, '?');
        if ($question !== false) {
            parse_str((string) substr($path, $question + 1), $query);
            $cleanPath = (string) substr($path, 0, $question);
        }
        $request = new Request($method, $cleanPath, $query, $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string, email: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'cov-lic-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'lic', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role, 'email' => $email];
    }

    /** @return array<string, string> */
    private function headers(string $access, ?string $idempotencyKey = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('cov-lic-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new LicensePortalExtension())->manifest()));
        $service->enable(LicensePortalExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @return array<string, mixed>|null */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    /** @param list<array<string, mixed>> $stats */
    private function statValue(array $stats, string $label): ?string
    {
        foreach ($stats as $stat) {
            if (($stat['label'] ?? null) === $label) {
                $value = $stat['value'] ?? null;
                return is_scalar($value) ? (string) $value : null;
            }
        }
        return null;
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): LicensePortalService
    {
        return new LicensePortalService();
    }

    /** @param array<string, mixed> $overrides */
    private function signedLicense(array $overrides = []): string
    {
        $now = time();
        $payload = [
            'license_id' => 'lic_test',
            'customer_id' => 'cust_1',
            'edition' => 'pro',
            'extensions' => ['siro/alpha'],
            'features' => ['reports'],
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60),
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now + 3600),
            'grace_days' => 30,
            'limits' => ['extensions' => 5],
        ];
        foreach ($overrides as $key => $value) {
            $payload[$key] = $value;
        }
        return (new ExtensionLicenseIssuer())->issue($payload);
    }

    /**
     * Sign a license document by hand (same canonical form the issuer
     * uses: json_encode(payload, UNESCAPED_SLASHES) + RSA-SHA256), so
     * payloads the issuer itself refuses (e.g. expires_at in the past)
     * can still be built for validation tests.
     *
     * @param array<string, mixed> $payload
     */
    private function signLicenseManually(array $payload): string
    {
        $canonical = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        self::assertTrue(openssl_sign($canonical, $signature, $this->privateKeyPem, OPENSSL_ALGO_SHA256));
        return (string) json_encode([
            'payload' => $payload,
            'signature' => base64_encode($signature),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function seedOrder(string $orderId, string $state = 'paid', ?string $storeId = 'default', ?string $channelId = 'web', ?string $guestEmail = null, ?string $customerId = null): void
    {
        Database::table('orders')->insert([
            'id' => $orderId, 'number' => 'ORD-' . $orderId, 'customer_id' => $customerId,
            'guest_email' => $guestEmail, 'currency' => 'VND', 'subtotal_minor' => 100000,
            'discount_minor' => 0, 'shipping_minor' => 0, 'tax_minor' => 0, 'grand_total_minor' => 100000,
            'state' => $state, 'idempotency_key' => 'idem-' . $orderId, 'created_at' => date('Y-m-d H:i:s'),
            'store_id' => $storeId, 'channel_id' => $channelId,
        ]);
    }

    private function seedOrderLine(string $orderId, string $lineId, string $sku, ?string $componentsJson = null): void
    {
        Database::table('order_lines')->insert([
            'id' => $lineId, 'order_id' => $orderId, 'variant_id' => 'v-' . $lineId,
            'sku' => $sku, 'name' => 'Line ' . $lineId, 'qty' => 1, 'unit_price_minor' => 100000,
            'product_type' => 'simple', 'components_json' => $componentsJson,
        ]);
    }

    private function seedCustomer(string $customerId, string $email): void
    {
        Database::table('customers')->insert([
            'id' => $customerId, 'email' => $email, 'name' => 'Customer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------ assign: reference-only + replay

    public function testAssignReferenceOnlyIsPendingAndReplays(): void
    {
        $this->enableFree();
        $first = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-1', 'sku' => 'SKU-1',
        ], 'cov-key-1');
        self::assertSame('pending', $first['delivery']['state']);
        self::assertNull($first['token']);
        self::assertNull($first['download_url']);
        self::assertFalse($first['email_sent']);
        self::assertFalse($first['replayed']);
        self::assertSame('REF-1', $first['delivery']['license_reference']);

        $replay = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-1', 'sku' => 'SKU-1',
        ], 'cov-key-1');
        self::assertTrue($replay['replayed']);
        self::assertSame($first['delivery']['id'], $replay['delivery']['id']);
    }

    public function testAssignOrderSkuReplayOnDifferentKey(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-replay-1');
        $first = $this->plugin()->assign($this->scope(), [
            'order_id' => 'ord-replay-1', 'license_reference' => 'REF-9', 'sku' => 'SKU-9',
        ], 'cov-key-2');
        self::assertFalse($first['replayed']);
        // Same (order, sku), new key: the unique hits and the winner replays.
        $second = $this->plugin()->assign($this->scope(), [
            'order_id' => 'ord-replay-1', 'license_reference' => 'REF-9', 'sku' => 'SKU-9',
        ], 'cov-key-3');
        self::assertTrue($second['replayed']);
        self::assertSame($first['delivery']['id'], $second['delivery']['id']);
    }

    public function testAssignValidationErrors(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        $base = ['customer_id' => 'cust-1', 'license_reference' => 'REF-1'];

        foreach ([null, '', 'bad key!', str_repeat('k', 129)] as $badKey) {
            try {
                $plugin->assign($this->scope(), $base, $badKey);
                self::fail('Key must be rejected: ' . var_export($badKey, true));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Idempotency-Key', $exception->getMessage());
            }
        }
        try {
            $plugin->assign($this->scope(), ['license_reference' => 'REF-1'], 'cov-key-v1');
            self::fail('Missing customer/order must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('customer_id or order_id is required', $exception->getMessage());
        }
        try {
            $plugin->assign($this->scope(), ['customer_id' => 'cust-1'], 'cov-key-v2');
            self::fail('Missing license/reference must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('license or license_reference is required', $exception->getMessage());
        }
        try {
            $plugin->assign($this->scope(), ['customer_id' => 42, 'license_reference' => 'REF-1'], 'cov-key-v3');
            self::fail('Non-string customer_id must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('must be a string', $exception->getMessage());
        }
        try {
            $plugin->assign($this->scope(), ['customer_id' => str_repeat('c', 65), 'license_reference' => 'REF-1'], 'cov-key-v4');
            self::fail('Over-long customer_id must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('is too long', $exception->getMessage());
        }
        try {
            $plugin->assign($this->scope(), ['customer_id' => "cust\x01x", 'license_reference' => 'REF-1'], 'cov-key-v5');
            self::fail('Control characters must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('control characters', $exception->getMessage());
        }
        // Order from another store / channel is rejected.
        $this->seedOrder('ord-other-store', 'paid', 'other-store', 'web');
        try {
            $plugin->assign($this->scope(), ['order_id' => 'ord-other-store', 'license_reference' => 'REF-1'], 'cov-key-v6');
            self::fail('Cross-store order must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('does not belong to this store', $exception->getMessage());
        }
        $this->seedOrder('ord-other-channel', 'paid', 'default', 'mobile');
        try {
            $plugin->assign($this->scope(), ['order_id' => 'ord-other-channel', 'license_reference' => 'REF-1'], 'cov-key-v7');
            self::fail('Cross-channel order must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('does not belong to this channel', $exception->getMessage());
        }
        // An order_id that does not exist resolves the customer from nothing:
        // assign still works with the explicit customer.
        $ok = $plugin->assign($this->scope(), ['customer_id' => 'cust-1', 'order_id' => 'no-such-order', 'license_reference' => 'REF-1'], 'cov-key-v8');
        self::assertSame('pending', $ok['delivery']['state']);
    }

    public function testAssignDerivesCustomerFromOrder(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-cust-1', 'paid', 'default', 'web', null, 'cust-9');
        $result = $this->plugin()->assign($this->scope(), [
            'order_id' => 'ord-cust-1', 'license_reference' => 'REF-1',
        ], 'cov-key-c1');
        self::assertSame('cust-9', $result['delivery']['customer_id']);
    }

    // ------------------------------------------------------------ assign: signed licenses

    public function testAssignSignedLicenseIssuesTokenAndLink(): void
    {
        $this->enableFree();
        $license = $this->signedLicense();
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $license, 'sku' => 'siro-pro',
            'send_email' => true, 'email' => 'buyer@example.com',
        ], 'cov-key-s1');
        self::assertSame('issued', $result['delivery']['state']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($result['token'] ?? ''));
        self::assertStringEndsWith('/api/ext/siro/license-portal/download/' . $result['token'], (string) ($result['download_url'] ?? ''));
        self::assertSame('lic_test', $result['delivery']['license_id']);
        self::assertNotNull($result['delivery']['license_expires_at']);
        self::assertTrue($result['delivery']['has_active_token']);
        self::assertTrue($result['email_sent']);
        self::assertCount(1, $this->sent);
        self::assertSame('buyer@example.com', $this->sent[0]['to'] ?? null);
        self::assertStringContainsString((string) $result['token'], (string) ($this->sent[0]['body'] ?? ''));
    }

    public function testAssignSignedLicenseWithAbsoluteDownloadUrl(): void
    {
        $this->enableFree();
        $this->setEnv('APP_URL', 'https://shop.test');
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'siro-pro',
        ], 'cov-key-s2');
        self::assertStringStartsWith('https://shop.test/api/ext/siro/license-portal/download/', (string) ($result['download_url'] ?? ''));
    }

    public function testAssignLicenseAsArrayAndExpiredLicense(): void
    {
        $this->enableFree();
        $issuer = new ExtensionLicenseIssuer();
        $document = $issuer->issueDocument([
            'license_id' => 'lic_arr', 'customer_id' => 'cust_1', 'edition' => 'pro',
            'extensions' => ['siro/alpha'], 'features' => ['reports'],
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 3600),
            'grace_days' => 30, 'limits' => ['extensions' => 5],
        ]);
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $document, 'sku' => 'siro-pro',
        ], 'cov-key-s3');
        self::assertSame('issued', $result['delivery']['state']);
        self::assertSame('lic_arr', $result['delivery']['license_id']);

        // An expired license is still stored for the record (signed by
        // hand: the issuer refuses expires_at in the past). 40 days old
        // with 30 grace days -> the verifier reports 'expired'.
        $expired = $this->signLicenseManually([
            'license_id' => 'lic_expired',
            'customer_id' => 'cust_1',
            'edition' => 'pro',
            'extensions' => ['siro/alpha'],
            'features' => ['reports'],
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 41 * 86400),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 41 * 86400),
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 40 * 86400),
            'grace_days' => 30,
            'limits' => ['extensions' => 5],
        ]);
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $expired, 'sku' => 'siro-pro',
        ], 'cov-key-s4');
        self::assertSame('issued', $result['delivery']['state']);
        self::assertNotNull($result['delivery']['license_expires_at']);
    }

    public function testAssignRejectsMalformedAndInvalidLicenses(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        $cases = [
            ['license' => 'not json at all', 'message' => 'malformed'],
            ['license' => '{"payload": {}, "signature": "x"}', 'message' => 'not cryptographically valid'],
            ['license' => '{"payload": {"license_id": "x"}}', 'message' => 'malformed'],
            ['license' => ['license_id' => 'x'], 'message' => 'malformed'],
            ['license' => str_repeat('x', 70000), 'message' => 'too large'],
        ];
        $i = 0;
        foreach ($cases as $case) {
            try {
                $plugin->assign($this->scope(), ['customer_id' => 'cust-1', 'license' => $case['license']], 'cov-key-m' . ($i++));
                self::fail('License must be rejected: ' . substr((string) json_encode($case['license']), 0, 60));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString($case['message'], $exception->getMessage());
            }
        }
        // An empty license document is empty.
        try {
            $plugin->assign($this->scope(), ['customer_id' => 'cust-1', 'license' => '   '], 'cov-key-m9');
            self::fail('An empty license must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('license or license_reference is required', $exception->getMessage());
        }
    }

    public function testAssignEmailResolutionAndTruthy(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-mail-1', 'paid', 'default', 'web', 'guest@example.com');
        // Guest email from the order.
        $result = $this->plugin()->assign($this->scope(), [
            'order_id' => 'ord-mail-1', 'license' => $this->signedLicense(), 'send_email' => 'yes',
        ], 'cov-key-e1');
        self::assertTrue($result['email_sent']);
        self::assertSame('guest@example.com', $this->sent[0]['to'] ?? null);
        // Customer email from the customer row.
        $this->seedCustomer('cust-mail-1', 'customer@example.com');
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-mail-1', 'license' => $this->signedLicense(), 'send_email' => 1,
        ], 'cov-key-e2');
        self::assertTrue($result['email_sent']);
        self::assertSame('customer@example.com', $this->sent[1]['to'] ?? null);
        // send_email 'no' / 0 / false with no explicit email → no mail.
        foreach (['no', 0, false] as $i => $flag) {
            $result = $this->plugin()->assign($this->scope(), [
                'customer_id' => 'cust-mail-1', 'license' => $this->signedLicense(),
                'send_email' => $flag,
            ], 'cov-key-e3-' . $i);
            self::assertFalse($result['email_sent']);
        }
        // An explicit email alone triggers sending even when the flag is off.
        $before = count($this->sent);
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-mail-1', 'license' => $this->signedLicense(),
            'send_email' => 'no', 'email' => 'explicit@example.com',
        ], 'cov-key-e3-x');
        self::assertTrue($result['email_sent']);
        self::assertSame($before + 1, count($this->sent));
        self::assertSame('explicit@example.com', $this->sent[$before]['to'] ?? null);
        // No email anywhere → no mail, but the delivery is still issued.
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-nomail', 'license' => $this->signedLicense(), 'send_email' => true,
        ], 'cov-key-e4');
        self::assertTrue($result['delivery']['state'] === 'issued');
        self::assertFalse($result['email_sent']);
    }

    public function testAssignTtlHandling(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        foreach ([0, -5, 'abc', 1.5] as $i => $bad) {
            try {
                $plugin->assign($this->scope(), [
                    'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'token_ttl_hours' => $bad,
                ], 'cov-key-t' . $i);
                self::fail('TTL must be rejected: ' . var_export($bad, true));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('token_ttl_hours must be a positive integer', $exception->getMessage());
            }
        }
        // String digits work; values above the max are capped at 720h.
        $short = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'token_ttl_hours' => '24',
        ], 'cov-key-t10');
        $expires = strtotime((string) ($short['delivery']['token_expires_at'] ?? ''));
        self::assertNotFalse($expires);
        self::assertLessThanOrEqual(25 * 3600, $expires - time());
        self::assertGreaterThanOrEqual(23 * 3600, $expires - time());
        $capped = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'token_ttl_hours' => 99999,
        ], 'cov-key-t11');
        $expires = strtotime((string) ($capped['delivery']['token_expires_at'] ?? ''));
        self::assertLessThanOrEqual(721 * 3600, $expires - time());
    }

    public function testAssignLongLicenseIdIsBounded(): void
    {
        $this->enableFree();
        $longId = str_repeat('L', 200);
        $result = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(['license_id' => $longId]),
        ], 'cov-key-b1');
        self::assertSame(128, strlen((string) ($result['delivery']['license_id'] ?? '')));
    }

    // ------------------------------------------------------------ list / present

    /** @return array{pending: array<string, mixed>, issued: array<string, mixed>, revoked: array<string, mixed>} */
    private function seedThreeDeliveries(): array
    {
        $plugin = $this->plugin();
        $pending = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-list', 'license_reference' => 'REF-P', 'sku' => 'SKU-P',
        ], 'cov-key-l1')['delivery'];
        $issued = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-list', 'license' => $this->signedLicense(), 'sku' => 'SKU-I',
        ], 'cov-key-l2')['delivery'];
        $revoked = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-other', 'license' => $this->signedLicense(['license_id' => 'lic_rev']), 'sku' => 'SKU-R',
        ], 'cov-key-l3')['delivery'];
        $this->plugin()->revoke($this->scope(), (string) ($revoked['id'] ?? ''));
        return ['pending' => $pending, 'issued' => $issued, 'revoked' => $revoked];
    }

    public function testListFiltersByStateCustomerAndOrder(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-list-1');
        $seeded = $this->seedThreeDeliveries();
        $this->plugin()->assign($this->scope(), [
            'order_id' => 'ord-list-1', 'license_reference' => 'REF-O', 'sku' => 'SKU-O',
        ], 'cov-key-l4');

        $all = $this->plugin()->list($this->scope());
        self::assertCount(4, $all);
        self::assertCount(2, $this->plugin()->list($this->scope(), 'pending'));
        self::assertCount(1, $this->plugin()->list($this->scope(), 'issued'));
        self::assertCount(1, $this->plugin()->list($this->scope(), 'revoked'));
        self::assertCount(4, $this->plugin()->list($this->scope(), 'all'));
        self::assertCount(4, $this->plugin()->list($this->scope(), ''));
        self::assertCount(2, $this->plugin()->list($this->scope(), 'all', 'cust-list'));
        self::assertCount(1, $this->plugin()->list($this->scope(), 'all', null, 'ord-list-1'));
        self::assertCount(0, $this->plugin()->list($this->scope(), 'all', null, 'no-such-order'));

        // Present (via list(), which presents every row). NOTE: list()
        // selects METADATA_COLUMNS, which omits token_hash, so a list row
        // NEVER reports has_active_token=true -- only the full-row
        // present() used by assign() does (see below). Production quirk,
        // asserted as-is; not fixed by this tests-only lane.
        $byState = [];
        foreach ($all as $row) {
            $byState[(string) ($row['state'] ?? '')] = $row;
        }
        self::assertFalse($byState['issued']['has_active_token']);
        self::assertSame('issued', $byState['issued']['state']);
        self::assertFalse($byState['pending']['has_active_token']);
        self::assertFalse($byState['revoked']['has_active_token']);
        // Direct present() on raw rows: issued is active, an empty row
        // presents with empty strings / nulls and no active token.
        $rawIssued = $this->firstRow('SELECT * FROM ext_license_portal_deliveries WHERE id = ?', [(string) ($seeded['issued']['id'] ?? '')]);
        self::assertIsArray($rawIssued);
        $presented = $this->plugin()->present($rawIssued);
        self::assertTrue($presented['has_active_token']);
        self::assertTrue($presented['has_license']);
        $empty = $this->plugin()->present([]);
        self::assertSame('', $empty['id']);
        self::assertNull($empty['customer_id']);
        self::assertFalse($empty['has_active_token']);
        self::assertFalse($empty['has_license']);

        try {
            $this->plugin()->list($this->scope(), 'bogus');
            self::fail('An invalid state must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('state must be pending, issued, revoked or all', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ revoke / rotate

    public function testRevokeIsIdempotentAndHandlesMissing(): void
    {
        $this->enableFree();
        self::assertNull($this->plugin()->revoke($this->scope(), 'no-such-id'));
        self::assertNull($this->plugin()->revoke($this->scope(), ''));
        $issued = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-1',
        ], 'cov-key-r1')['delivery'];
        $revoked = $this->plugin()->revoke($this->scope(), (string) ($issued['id'] ?? ''));
        self::assertSame('revoked', $revoked['state']);
        self::assertNotNull($revoked['revoked_at']);
        $again = $this->plugin()->revoke($this->scope(), (string) ($issued['id'] ?? ''));
        self::assertSame('revoked', $again['state']);
        self::assertSame($revoked['revoked_at'], $again['revoked_at']);
    }

    public function testRotateIssuesNewTokenAndRejectsBadStates(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        try {
            $plugin->rotate($this->scope(), 'no-such-id');
            self::fail('Rotating a missing delivery must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not found', $exception->getMessage());
        }
        $pending = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-1', 'sku' => 'SKU-1',
        ], 'cov-key-rot1')['delivery'];
        try {
            $plugin->rotate($this->scope(), (string) ($pending['id'] ?? ''));
            self::fail('Rotating a pending delivery must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('no signed license document', $exception->getMessage());
        }
        $issued = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-2',
        ], 'cov-key-rot2');
        $oldToken = (string) ($issued['token'] ?? '');
        $rotated = $plugin->rotate($this->scope(), (string) ($issued['delivery']['id'] ?? ''), 24);
        self::assertSame('issued', $rotated['delivery']['state']);
        self::assertNotSame($oldToken, (string) ($rotated['token'] ?? ''));
        self::assertStringEndsWith('/api/ext/siro/license-portal/download/' . $rotated['token'], (string) ($rotated['download_url'] ?? ''));
        $expires = strtotime((string) ($rotated['delivery']['token_expires_at'] ?? ''));
        self::assertGreaterThanOrEqual(23 * 3600, $expires - time());
        // The old token no longer resolves.
        self::assertSame('not_found', $plugin->download($oldToken)['reason']);
        // A revoked delivery cannot be rotated.
        $plugin->revoke($this->scope(), (string) ($issued['delivery']['id'] ?? ''));
        try {
            $plugin->rotate($this->scope(), (string) ($issued['delivery']['id'] ?? ''));
            self::fail('Rotating a revoked delivery must be rejected');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('cannot be rotated', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ download

    public function testDownloadSingleUseAndReasons(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        self::assertSame('not_found', $plugin->download('xyz')['reason']);
        self::assertSame('not_found', $plugin->download(str_repeat('a', 64))['reason']);
        self::assertSame('not_found', $plugin->download('')['reason']);

        $assigned = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-1',
        ], 'cov-key-d1');
        $token = (string) ($assigned['token'] ?? '');
        $first = $plugin->download($token);
        self::assertSame('ok', $first['reason']);
        self::assertSame('license-lic_test.json', $first['filename']);
        self::assertStringContainsString('lic_test', (string) ($first['document'] ?? ''));
        // Single use: the second attempt is 'used'.
        $second = $plugin->download($token);
        self::assertSame('used', $second['reason']);
        self::assertNull($second['document']);
        // The issued row now reports no active token.
        $issuedRows = $plugin->list($this->scope(), 'issued');
        self::assertCount(1, $issuedRows);
        self::assertFalse($issuedRows[0]['has_active_token']);

        // Revoked → 'revoked'.
        $assigned = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-2',
        ], 'cov-key-d2');
        $plugin->revoke($this->scope(), (string) ($assigned['delivery']['id'] ?? ''));
        self::assertSame('revoked', $plugin->download((string) ($assigned['token'] ?? ''))['reason']);

        // Expired token → 'expired' (seeded directly; the token string is
        // 'cov-expired-token', hashed the same way assign() hashes tokens).
        Database::table('ext_license_portal_deliveries')->insert([
            'id' => 'cov-del-exp', 'store_id' => 'default', 'channel_id' => 'web',
            'customer_id' => 'cust-1', 'sku' => 'SKU-EXP', 'license_id' => 'lic_exp',
            'license_document' => $this->signedLicense(['license_id' => 'lic_exp']),
            'token_hash' => hash('sha256', str_repeat('e', 64)),
            'token_expires_at' => date('Y-m-d H:i:s', time() - 3600),
            'state' => 'issued', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        self::assertSame('expired', $plugin->download(str_repeat('e', 64))['reason']);

        // Token present but no document → 'unavailable' (seeded directly).
        Database::table('ext_license_portal_deliveries')->insert([
            'id' => 'cov-del-unav', 'store_id' => 'default', 'channel_id' => 'web',
            'customer_id' => 'cust-1', 'sku' => 'SKU-UNAV', 'license_id' => 'lic_unav',
            'license_document' => null,
            'token_hash' => hash('sha256', str_repeat('f', 64)),
            'token_expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'state' => 'issued', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        self::assertSame('unavailable', $plugin->download(str_repeat('f', 64))['reason']);

        // An empty token_expires_at parses to "no expiry" (timestamp('')
        // -> null), so the download succeeds.
        Database::table('ext_license_portal_deliveries')->insert([
            'id' => 'cov-del-noexp', 'store_id' => 'default', 'channel_id' => 'web',
            'customer_id' => 'cust-1', 'sku' => 'SKU-NOEXP', 'license_id' => 'lic_noexp',
            'license_document' => $this->signedLicense(['license_id' => 'lic_noexp']),
            'token_hash' => hash('sha256', str_repeat('9', 64)),
            'token_expires_at' => '',
            'state' => 'issued', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $noExpiry = $plugin->download(str_repeat('9', 64));
        self::assertSame('ok', $noExpiry['reason']);
        self::assertSame('license-lic_noexp.json', $noExpiry['filename']);
    }

    // ------------------------------------------------------------ syncOrderPaid

    public function testSyncOrderPaidFromOrderLines(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        // Listener off → nothing happens (handlers return void; the
        // effect is checked through list()).
        LicensePortalService::listen(false);
        $this->seedOrder('ord-sync-0');
        $this->seedOrderLine('ord-sync-0', 'line-sync-0', 'siro-pro-license');
        LicensePortalService::onOrderPaid(['order_id' => 'ord-sync-0']);
        self::assertCount(0, $plugin->list($this->scope(), 'all', null, 'ord-sync-0'));
        LicensePortalService::listen(true);

        // Unknown / unscoped / mismatched payloads → [].
        self::assertSame([], $plugin->syncOrderPaid(['order_id' => 'no-such-order']));
        self::assertSame([], $plugin->syncOrderPaid(['order_id' => 'ord-sync-0', 'store_id' => 'other', 'channel_id' => 'web']));
        self::assertSame([], $plugin->syncOrderPaid(['order_id' => 'ord-sync-0', 'store_id' => 'default', 'channel_id' => 'mobile']));
        // The static handlers return void in every case.
        self::assertNull(LicensePortalService::onOrderPaid('not-an-array'));
        self::assertNull(LicensePortalService::onOrderTransitioned(['order_id' => 'ord-sync-0', 'to' => 'refunded']));
        self::assertNull(LicensePortalService::onOrderTransitioned('not-an-array'));

        // sku_map: 'siro-pro-license' → 'siro-pro'.
        $created = $plugin->syncOrderPaid(['order_id' => 'ord-sync-0']);
        self::assertCount(1, $created);
        self::assertSame('siro-pro', $created[0]['sku']);
        self::assertSame('siro-pro-license', $created[0]['source_sku']);
        self::assertSame('pending', $created[0]['state']);
        // Idempotent: a second sync returns the existing row.
        $again = $plugin->syncOrderPaid(['order_id' => 'ord-sync-0']);
        self::assertCount(1, $again);
        self::assertSame($created[0]['id'], $again[0]['id']);

        // Prefix mapping: 'siro-pro-xyz' → 'xyz'.
        $this->seedOrder('ord-sync-1');
        $this->seedOrderLine('ord-sync-1', 'line-sync-1', 'siro-pro-xyz');
        $created = $plugin->syncOrderPaid(['order_id' => 'ord-sync-1']);
        self::assertCount(1, $created);
        self::assertSame('xyz', $created[0]['sku']);

        // Components license_sku (string and array forms).
        $this->seedOrder('ord-sync-2');
        $this->seedOrderLine('ord-sync-2', 'line-sync-2a', 'widget-a', json_encode(['license_sku' => 'lic-comp-1']));
        $this->seedOrderLine('ord-sync-2', 'line-sync-2b', 'widget-b', json_encode(['license_sku' => ['sku' => 'lic-comp-2']]));
        $this->seedOrderLine('ord-sync-2', 'line-sync-2c', 'plain-widget');
        $created = $plugin->syncOrderPaid(['order_id' => 'ord-sync-2']);
        self::assertCount(2, $created);
        $skus = array_column($created, 'sku');
        sort($skus);
        self::assertSame(['lic-comp-1', 'lic-comp-2'], $skus);

        // Order with no license targets → [].
        $this->seedOrder('ord-sync-3');
        $this->seedOrderLine('ord-sync-3', 'line-sync-3', 'plain-widget');
        self::assertSame([], $plugin->syncOrderPaid(['order_id' => 'ord-sync-3']));

        // The registered listeners fire on real events.
        $this->seedOrder('ord-sync-4');
        $this->seedOrderLine('ord-sync-4', 'line-sync-4', 'siro-pro-license');
        Event::emit('order.paid', ['order_id' => 'ord-sync-4']);
        self::assertCount(1, $plugin->list($this->scope(), 'all', null, 'ord-sync-4'));
        $this->seedOrder('ord-sync-5');
        $this->seedOrderLine('ord-sync-5', 'line-sync-5', 'siro-license-abc');
        Event::emit('order.transitioned', ['order_id' => 'ord-sync-5', 'to' => 'paid']);
        self::assertCount(1, $plugin->list($this->scope(), 'all', null, 'ord-sync-5'));
        Event::emit('order.transitioned', ['order_id' => 'ord-sync-5', 'to' => 'refunded']);
        self::assertCount(1, $plugin->list($this->scope(), 'all', null, 'ord-sync-5'));
    }

    public function testSyncOrderPaidEnvSkuMap(): void
    {
        $this->enableFree();
        $this->setEnv('LICENSE_PORTAL_SKU_MAP', json_encode(['custom-license' => 'custom-sku']));
        $this->seedOrder('ord-envmap-1');
        $this->seedOrderLine('ord-envmap-1', 'line-envmap-1', 'custom-license');
        $created = $this->plugin()->syncOrderPaid(['order_id' => 'ord-envmap-1']);
        self::assertCount(1, $created);
        self::assertSame('custom-sku', $created[0]['sku']);
    }

    public function testSyncOrderPaidNoScope(): void
    {
        $this->enableFree();
        // An order without store/channel and a payload without scope → [].
        Database::table('orders')->insert([
            'id' => 'ord-noscope-1', 'number' => 'ORD-noscope-1', 'customer_id' => null,
            'guest_email' => null, 'currency' => 'VND', 'subtotal_minor' => 1000,
            'discount_minor' => 0, 'shipping_minor' => 0, 'tax_minor' => 0, 'grand_total_minor' => 1000,
            'state' => 'paid', 'idempotency_key' => 'idem-noscope-1', 'created_at' => date('Y-m-d H:i:s'),
            'store_id' => null, 'channel_id' => null,
        ]);
        self::assertSame([], $this->plugin()->syncOrderPaid(['order_id' => 'ord-noscope-1']));
        self::assertSame([], $this->plugin()->syncOrderPaid([]));
    }

    // ------------------------------------------------------------ controller: assign / index

    public function testControllerAssignAndIndex(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);

        // No scope headers → 400.
        $noScope = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries', [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-1',
        ], ['Authorization' => 'Bearer ' . $admin['access'], 'Idempotency-Key' => 'cov-h1']);
        self::assertSame(400, $noScope['status']);

        // Validation → 422.
        $invalid = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries', [
            'license_reference' => 'REF-1',
        ], $headers);
        self::assertSame(422, $invalid['status']);

        $created = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries', [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-1', 'sku' => 'SKU-1',
        ], $headers);
        self::assertSame(201, $created['status']);
        self::assertSame('pending', $created['json']['data']['delivery']['state']);
        self::assertFalse($created['json']['data']['replayed']);

        // Same key again → 200 replay.
        $replay = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries', [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-1', 'sku' => 'SKU-1',
        ], $headers);
        self::assertSame(200, $replay['status']);
        self::assertTrue($replay['json']['data']['replayed']);

        // Index: all, filtered, invalid state.
        $index = $this->call('GET', '/api/ext/siro/license-portal/admin/deliveries', [], $headers);
        self::assertSame(200, $index['status']);
        self::assertCount(1, $index['json']['data']);
        $pending = $this->call('GET', '/api/ext/siro/license-portal/admin/deliveries?state=pending', [], $headers);
        self::assertCount(1, $pending['json']['data']);
        $issued = $this->call('GET', '/api/ext/siro/license-portal/admin/deliveries?state=issued', [], $headers);
        self::assertCount(0, $issued['json']['data']);
        $bad = $this->call('GET', '/api/ext/siro/license-portal/admin/deliveries?state=bogus', [], $headers);
        self::assertSame(422, $bad['status']);
        $noScopeIndex = $this->call('GET', '/api/ext/siro/license-portal/admin/deliveries', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $noScopeIndex['status']);
    }

    public function testControllerRevokeRotateAndOverview(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);
        // A pending delivery, so the overview's pending counter runs.
        $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license_reference' => 'REF-P', 'sku' => 'SKU-P',
        ], 'cov-key-c0');
        $issued = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-1',
        ], 'cov-key-c1');
        $deliveryId = (string) ($issued['delivery']['id'] ?? '');

        // Overview: counts across states (stats is a list of
        // label/value pairs with string values).
        $overview = $this->call('GET', '/api/ext/siro/license-portal/admin/overview', [], $headers);
        self::assertSame(200, $overview['status']);
        self::assertSame('2', $this->statValue($overview['json']['data']['stats'], 'Deliveries'));
        self::assertSame('1', $this->statValue($overview['json']['data']['stats'], 'Pending'));
        self::assertSame('1', $this->statValue($overview['json']['data']['stats'], 'Issued'));
        self::assertSame('0', $this->statValue($overview['json']['data']['stats'], 'Revoked'));
        // 'Active links' is always 0: it counts has_active_token over
        // list() rows, and list() never reports an active token (see
        // testListFiltersByStateCustomerAndOrder). Asserted as-is.
        self::assertSame('0', $this->statValue($overview['json']['data']['stats'], 'Active links'));
        self::assertSame('0', $this->statValue($overview['json']['data']['stats'], 'Downloaded'));
        self::assertCount(2, $overview['json']['data']['table']['rows']);
        $states = array_column($overview['json']['data']['table']['rows'], 'state');
        sort($states);
        self::assertSame(['issued', 'pending'], $states);
        // No scope headers -> 400.
        $noScopeOverview = $this->call('GET', '/api/ext/siro/license-portal/admin/overview', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $noScopeOverview['status']);

        // Rotate: success, then a bad TTL → 422.
        $rotated = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/' . $deliveryId . '/rotate', ['token_ttl_hours' => 48], $headers);
        self::assertSame(200, $rotated['status']);
        self::assertNotSame($issued['token'], $rotated['json']['data']['token']);
        $badTtl = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/' . $deliveryId . '/rotate', ['token_ttl_hours' => 0], $headers);
        self::assertSame(422, $badTtl['status']);
        $missing = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/no-such-id/rotate', [], $headers);
        self::assertSame(422, $missing['status']);

        // Download the rotated link once so the overview counts it.
        $downloaded = $this->call('GET', '/api/ext/siro/license-portal/download/' . $rotated['json']['data']['token']);
        self::assertSame(200, $downloaded['status']);

        // Revoke: success, then 404 for missing, then 409 rotating a revoked row.
        $revoked = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/' . $deliveryId . '/revoke', [], $headers);
        self::assertSame(200, $revoked['status']);
        self::assertSame('revoked', $revoked['json']['data']['state']);
        $missingRevoke = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/no-such-id/revoke', [], $headers);
        self::assertSame(404, $missingRevoke['status']);
        $revokedRotate = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/' . $deliveryId . '/rotate', [], $headers);
        self::assertSame(409, $revokedRotate['status']);
        $noScopeRotate = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/' . $deliveryId . '/rotate', [], ['Authorization' => 'Bearer ' . $admin['access'], 'Idempotency-Key' => 'cov-ns-rotate']);
        self::assertSame(400, $noScopeRotate['status']);
        // No scope headers on revoke -> 400.
        $noScopeRevoke = $this->call('POST', '/api/ext/siro/license-portal/admin/deliveries/' . $deliveryId . '/revoke', [], ['Authorization' => 'Bearer ' . $admin['access'], 'Idempotency-Key' => 'cov-ns-revoke']);
        self::assertSame(400, $noScopeRevoke['status']);

        // Overview now shows the revoked state.
        $overview = $this->call('GET', '/api/ext/siro/license-portal/admin/overview', [], $headers);
        self::assertSame('2', $this->statValue($overview['json']['data']['stats'], 'Deliveries'));
        self::assertSame('1', $this->statValue($overview['json']['data']['stats'], 'Pending'));
        self::assertSame('1', $this->statValue($overview['json']['data']['stats'], 'Revoked'));
        self::assertSame('0', $this->statValue($overview['json']['data']['stats'], 'Active links'));
        self::assertSame('1', $this->statValue($overview['json']['data']['stats'], 'Downloaded'));
        self::assertSame('0', $this->statValue($overview['json']['data']['stats'], 'Issued'));
        self::assertCount(2, $overview['json']['data']['table']['rows']);
        $states = array_column($overview['json']['data']['table']['rows'], 'state');
        sort($states);
        self::assertSame(['pending', 'revoked'], $states);
    }

    public function testControllerDownload(): void
    {
        $this->enableFree();
        $assigned = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-1',
        ], 'cov-key-cd1');
        $token = (string) ($assigned['token'] ?? '');

        $first = $this->call('GET', '/api/ext/siro/license-portal/download/' . $token);
        self::assertSame(200, $first['status']);
        self::assertStringContainsString('lic_test', $first['raw']);
        // Single use: second download → 410.
        $second = $this->call('GET', '/api/ext/siro/license-portal/download/' . $token);
        self::assertSame(410, $second['status']);
        // Unknown token → 404.
        $unknown = $this->call('GET', '/api/ext/siro/license-portal/download/' . str_repeat('b', 64));
        self::assertSame(404, $unknown['status']);
        // Bad format → 404.
        $bad = $this->call('GET', '/api/ext/siro/license-portal/download/xyz');
        self::assertSame(404, $bad['status']);

        // Revoked → 410.
        $assigned = $this->plugin()->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $this->signedLicense(), 'sku' => 'SKU-2',
        ], 'cov-key-cd2');
        $this->plugin()->revoke($this->scope(), (string) ($assigned['delivery']['id'] ?? ''));
        $revoked = $this->call('GET', '/api/ext/siro/license-portal/download/' . $assigned['token']);
        self::assertSame(410, $revoked['status']);

        // Unavailable → 409 (token exists, document missing).
        Database::table('ext_license_portal_deliveries')->insert([
            'id' => 'cov-del-cd-unav', 'store_id' => 'default', 'channel_id' => 'web',
            'customer_id' => 'cust-1', 'sku' => 'SKU-UNAV', 'license_id' => 'lic_unav',
            'license_document' => null,
            'token_hash' => hash('sha256', str_repeat('d', 64)),
            'token_expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'state' => 'issued', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $unavailable = $this->call('GET', '/api/ext/siro/license-portal/download/' . str_repeat('d', 64));
        self::assertSame(409, $unavailable['status']);
    }

    // ------------------------------------------------------------ edge cases

    public function testSyncComponentsWithInvalidLicenseSkus(): void
    {
        $this->enableFree();
        // license_sku as a non-string (123) and as an empty string both
        // fail cleanSku, so licenseSkuFromComponents exhausts its
        // candidates and the lines map to nothing.
        $this->seedOrder('ord-comp-edge');
        $this->seedOrderLine('ord-comp-edge', 'line-edge-a', 'widget-a', json_encode(['license_sku' => 123]));
        $this->seedOrderLine('ord-comp-edge', 'line-edge-b', 'widget-b', json_encode(['license_sku' => '']));
        $this->seedOrderLine('ord-comp-edge', 'line-edge-c', 'widget-c', json_encode(['license_sku' => ['sku' => 42]]));
        self::assertSame([], $this->plugin()->syncOrderPaid(['order_id' => 'ord-comp-edge']));
    }

    public function testAssignLicenseDocumentEdgeCases(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        // A license array that cannot be JSON-encoded (malformed UTF-8)
        // makes licenseDocument() return null.
        try {
            $plugin->assign($this->scope(), ['customer_id' => 'cust-1', 'license' => ['license_id' => "\xFF"]], 'cov-key-x1');
            self::fail('An unencodable license must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('license or license_reference is required', $exception->getMessage());
        }
        // A '{'-prefixed string that is not valid JSON hits the
        // decodeJson JsonException catch -> malformed.
        try {
            $plugin->assign($this->scope(), ['customer_id' => 'cust-1', 'license' => '{invalid json'], 'cov-key-x2');
            self::fail('Invalid JSON must be rejected as malformed');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('malformed', $exception->getMessage());
        }
        // Whitespace-only customer_id cleans to null -> no customer/order.
        try {
            $plugin->assign($this->scope(), ['customer_id' => '   ', 'license_reference' => 'REF-1'], 'cov-key-x3');
            self::fail('A blank customer_id must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('customer_id or order_id is required', $exception->getMessage());
        }
        // send_email as a float is neither bool/int/string -> falsy.
        $result = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-nomail-x', 'license' => $this->signedLicense(), 'send_email' => 1.5,
        ], 'cov-key-x4');
        self::assertFalse($result['email_sent']);
    }

    public function testAssignManuallySignedLicenseTimestampForms(): void
    {
        $this->enableFree();
        $plugin = $this->plugin();
        $base = [
            'license_id' => 'lic_ts', 'customer_id' => 'cust_1', 'edition' => 'pro',
            'extensions' => ['siro/alpha'], 'features' => ['reports'], 'grace_days' => 30,
            'limits' => ['extensions' => 5],
        ];
        // Integer timestamps.
        $intLicense = $this->signLicenseManually(array_merge($base, [
            'issued_at' => time() - 60, 'not_before' => time() - 60, 'expires_at' => time() + 3600,
        ]));
        $result = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $intLicense, 'sku' => 'siro-pro',
        ], 'cov-key-x5');
        self::assertSame('issued', $result['delivery']['state']);
        self::assertNotNull($result['delivery']['license_expires_at']);
        // Numeric-string expires_at.
        $numLicense = $this->signLicenseManually(array_merge($base, [
            'license_id' => 'lic_ts2',
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
            'expires_at' => (string) (time() + 3600),
        ]));
        $result = $plugin->assign($this->scope(), [
            'customer_id' => 'cust-1', 'license' => $numLicense, 'sku' => 'siro-pro',
        ], 'cov-key-x6');
        self::assertSame('issued', $result['delivery']['state']);
        // Empty-string expires_at -> timestamp() null -> malformed license.
        $badLicense = $this->signLicenseManually(array_merge($base, [
            'license_id' => 'lic_ts3',
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60),
            'expires_at' => '',
        ]));
        try {
            $plugin->assign($this->scope(), [
                'customer_id' => 'cust-1', 'license' => $badLicense, 'sku' => 'siro-pro',
            ], 'cov-key-x7');
            self::fail('An empty expires_at must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not cryptographically valid', $exception->getMessage());
        }
    }
}
