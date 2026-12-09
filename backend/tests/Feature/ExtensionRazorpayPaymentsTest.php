<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\RazorpayPayments\Extension as RazorpayExtension;
use App\Extensions\Siro\RazorpayPayments\RazorpayService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Payment\Infrastructure\PaymentProviderRegistry;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shared\Domain\Money;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/razorpay-payments: scoped settings with masked/encrypted credentials,
 * eligibility, guest-safe fake order creation + Checkout.js contract,
 * checkout signature verification, signed webhooks with idempotency,
 * gateway authorize/capture/refund/cancel, auth matrix, packaging, QIT-lite.
 */
final class ExtensionRazorpayPaymentsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private string|false $previousAppKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(RazorpayExtension::class);
        $this->previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=razorpay-test-app-key-0123456789abcdef');
        $_ENV['APP_KEY'] = 'razorpay-test-app-key-0123456789abcdef';
        Request::resetCache();
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        Request::resetCache();
        if ($this->previousAppKey === false) {
            putenv('APP_KEY');
            unset($_ENV['APP_KEY']);
        } else {
            putenv('APP_KEY=' . $this->previousAppKey);
            $_ENV['APP_KEY'] = $this->previousAppKey;
        }
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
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
        Request::resetCache();
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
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

    private function token(string $role = 'viewer'): string
    {
        $email = 'razorpay-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'razorpay', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web'): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'razorpay-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableRazorpay(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new RazorpayExtension())->manifest()));
        $service->enable(RazorpayExtension::id());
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

    /** @param array{store?: string, channel?: string, state?: string, currency?: string, total?: int} $opts */
    private function seedOrder(string $id, string $number, ?string $guestEmail, array $opts = []): void
    {
        Database::table('orders')->insert([
            'id' => $id,
            'number' => $number,
            'customer_id' => null,
            'guest_email' => $guestEmail,
            'state' => $opts['state'] ?? 'awaiting_payment',
            'store_id' => $opts['store'] ?? 'default',
            'channel_id' => $opts['channel'] ?? 'web',
            'currency' => $opts['currency'] ?? 'INR',
            'subtotal_minor' => $opts['total'] ?? 12000,
            'grand_total_minor' => $opts['total'] ?? 12000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, mixed> */
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'mode' => 'test',
            'key_id' => 'rzp_test_1234567890abcd',
            'key_secret' => 'razorpay-key-secret-abcdef1234',
            'webhook_secret' => 'razorpay-webhook-secret-9876',
            'currencies' => ['INR', 'USD'],
            'min_amount_minor' => 0,
            'max_amount_minor' => 100000,
            'auto_capture' => true,
            'show_on_checkout' => true,
        ];
    }

    public function testManifestAndMigrationDeclareScopedRazorpay(): void
    {
        self::assertContains(RazorpayExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new RazorpayExtension())->manifest();
        self::assertSame('siro/razorpay-payments', $manifest['id']);
        self::assertSame(['payment.provider', 'razorpay:read', 'razorpay:manage'], $manifest['capabilities']);
        self::assertSame(['razorpay:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261208130001_create_ext_razorpay_payments.php', $manifest['migrations'][0]);
        self::assertSame(['checkout'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame(['razorpay'], array_keys((new RazorpayExtension())->paymentGateways()));
        self::assertSame('razorpay', PaymentProviderRegistry::canonical('razorpay'));

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/RazorpayPayments/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/razorpay-payments', $package['id'] ?? null);
        self::assertSame(['checkout'], $package['slots']['storefront'] ?? null);

        $this->enableRazorpay();
        foreach (['ext_razorpay_settings', 'ext_razorpay_orders', 'ext_razorpay_events'] as $table) {
            $statement = Database::connection()->query('SELECT store_id, channel_id FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableRazorpay();
        $noAuth = $this->call('GET', '/api/ext/siro/razorpay-payments/admin/settings', [], $this->headers());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/razorpay-payments/admin/settings', [], $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($viewer))['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/razorpay-payments/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('test', $allowed['json']['data']['mode']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptCredentialsAndScope(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
        self::assertIsArray($saved['json']);
        $settings = $saved['json']['data'];
        self::assertTrue($settings['enabled']);
        self::assertTrue($settings['configured']);
        self::assertTrue($settings['webhook_configured']);
        self::assertSame('••••abcd', $settings['key_id']);
        self::assertSame('••••1234', $settings['key_secret']);
        self::assertSame('••••9876', $settings['webhook_secret']);
        self::assertStringNotContainsString('rzp_test_1234567890abcd', $saved['raw']);
        self::assertStringNotContainsString('razorpay-key-secret', $saved['raw']);
        self::assertStringNotContainsString('razorpay-webhook-secret', $saved['raw']);

        $row = Database::table('ext_razorpay_settings')->first();
        self::assertIsArray($row);
        self::assertStringNotContainsString('rzp_test_', (string) $row['key_id_enc']);
        self::assertStringNotContainsString('razorpay-key-secret', (string) $row['key_secret_enc']);
        self::assertStringNotContainsString('razorpay-webhook-secret', (string) $row['webhook_secret_enc']);

        // Masked round-trip keeps secrets; partial update keeps the rest.
        $replay = $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', [
            'key_secret' => '••••1234',
            'max_amount_minor' => 50000,
        ], $this->headers($admin));
        self::assertSame(200, $replay['status'], $replay['raw']);
        self::assertIsArray($replay['json']);
        self::assertSame('••••1234', $replay['json']['data']['key_secret']);
        self::assertSame(50000, $replay['json']['data']['max_amount_minor']);
        self::assertSame(['INR', 'USD'], $replay['json']['data']['currencies']);

        // Clearing the key secret + live mode => not configured.
        $cleared = $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', [
            'key_id' => 'rzp_live_1234567890abcd',
            'key_secret' => '',
            'mode' => 'live',
        ], $this->headers($admin));
        self::assertIsArray($cleared['json']);
        self::assertFalse($cleared['json']['data']['key_secret_configured']);
        self::assertFalse($cleared['json']['data']['configured']);

        // Scope isolation.
        $other = $this->call('GET', '/api/ext/siro/razorpay-payments/admin/settings', [], $this->headers($admin, 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');
        $cases = [
            ['mode' => 'sandbox'],
            ['mode' => 'live', 'key_id' => 'rzp_test_1234567890abcd'],
            ['mode' => 'test', 'key_id' => 'rzp_live_1234567890abcd'],
            ['key_id' => 'not-a-razorpay-key'],
            ['min_amount_minor' => -1],
            ['min_amount_minor' => 9000, 'max_amount_minor' => 100],
            ['currencies' => ['IN']],
            ['currencies' => []],
            ['enabled' => 'maybe'],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body) . ' got ' . $response['raw']);
        }
    }

    public function testPublicPayloadAndEligibility(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');

        $inactive = $this->call('GET', '/api/ext/siro/razorpay-payments/public', [], $this->headers());
        self::assertIsArray($inactive['json']);
        self::assertFalse($inactive['json']['data']['enabled']);
        self::assertSame('', $inactive['json']['data']['key_id']);

        $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $public = $this->call('GET', '/api/ext/siro/razorpay-payments/public', [], $this->headers());
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['enabled']);
        self::assertSame('rzp_test_1234567890abcd', $public['json']['data']['key_id']);
        self::assertStringNotContainsString('key_secret', $public['raw']);
        self::assertStringNotContainsString('webhook_secret', $public['raw']);

        $eligible = $this->call('POST', '/api/ext/siro/razorpay-payments/public/eligibility', [
            'amount_minor' => 12000, 'currency' => 'INR',
        ], $this->headers());
        self::assertSame(200, $eligible['status'], $eligible['raw']);
        self::assertIsArray($eligible['json']);
        self::assertTrue($eligible['json']['data']['eligible']);
        self::assertSame([], $eligible['json']['data']['reasons']);
        self::assertSame(100, $eligible['json']['data']['min_amount_minor']);

        $cases = [
            [['amount_minor' => 50, 'currency' => 'INR'], 'below_minimum'],
            [['amount_minor' => 200000, 'currency' => 'INR'], 'above_maximum'],
            [['amount_minor' => 12000, 'currency' => 'VND'], 'currency_not_supported'],
        ];
        foreach ($cases as [$body, $reason]) {
            $response = $this->call('POST', '/api/ext/siro/razorpay-payments/public/eligibility', $body, $this->headers());
            self::assertIsArray($response['json']);
            self::assertFalse($response['json']['data']['eligible']);
            self::assertContains($reason, $response['json']['data']['reasons']);
        }

        $invalid = $this->call('POST', '/api/ext/siro/razorpay-payments/public/eligibility', [
            'amount_minor' => 0, 'currency' => 'INR',
        ], $this->headers());
        self::assertSame(422, $invalid['status']);
    }

    public function testGuestOrderCreationFakeDeterministicIdempotentAndVerify(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-rzp-1', 'SC-RZP-1', 'buyer@example.com');

        $wrong = $this->call('POST', '/api/ext/siro/razorpay-payments/public/orders', [
            'order_number' => 'SC-RZP-1', 'email' => 'other@example.com',
        ], $this->headers());
        self::assertSame(422, $wrong['status']);
        self::assertStringContainsString('No order matches that number and email', $wrong['raw']);

        $created = $this->call('POST', '/api/ext/siro/razorpay-payments/public/orders', [
            'order_number' => 'SC-RZP-1', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        self::assertIsArray($created['json']);
        $order = $created['json']['data'];
        self::assertSame('pending', $order['state']);
        self::assertSame(12000, $order['amount_minor']);
        self::assertStringStartsWith('order_fake_', $order['razorpay_order_id']);
        self::assertSame('rzp_test_1234567890abcd', $order['checkout']['key_id']);
        self::assertSame(12000, $order['checkout']['amount']);
        self::assertSame('INR', $order['checkout']['currency']);
        self::assertSame($order['razorpay_order_id'], $order['checkout']['order_id']);
        self::assertStringNotContainsString('razorpay-key-secret', $created['raw']);

        $replay = $this->call('POST', '/api/ext/siro/razorpay-payments/public/orders', [
            'order_number' => 'SC-RZP-1', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertIsArray($replay['json']);
        self::assertSame($order['razorpay_order_id'], $replay['json']['data']['razorpay_order_id']);
        self::assertSame($order['id'], $replay['json']['data']['id']);

        $payment = Database::table('payments')->where('order_id', 'ord-rzp-1')->first();
        self::assertIsArray($payment);
        self::assertSame('razorpay', $payment['provider']);
        self::assertSame($order['razorpay_order_id'], $payment['provider_ref']);

        // Checkout signature verification: bad signature 401, good captures
        // (auto_capture), replay is idempotent.
        $razorpayPaymentId = 'pay_fake_checkout1';
        $bad = $this->call('POST', '/api/ext/siro/razorpay-payments/public/verify', [
            'razorpay_order_id' => $order['razorpay_order_id'],
            'razorpay_payment_id' => $razorpayPaymentId,
            'razorpay_signature' => hash_hmac('sha256', $order['razorpay_order_id'] . '|' . $razorpayPaymentId, 'wrong-secret'),
        ], $this->headers());
        self::assertSame(401, $bad['status'], $bad['raw']);

        $signature = RazorpayService::checkoutSignature(
            $order['razorpay_order_id'],
            $razorpayPaymentId,
            'razorpay-key-secret-abcdef1234'
        );
        $verified = $this->call('POST', '/api/ext/siro/razorpay-payments/public/verify', [
            'razorpay_order_id' => $order['razorpay_order_id'],
            'razorpay_payment_id' => $razorpayPaymentId,
            'razorpay_signature' => $signature,
        ], $this->headers());
        self::assertSame(200, $verified['status'], $verified['raw']);
        self::assertIsArray($verified['json']);
        self::assertTrue($verified['json']['data']['verified']);
        self::assertFalse($verified['json']['data']['duplicate']);
        self::assertSame('captured', $verified['json']['data']['state']);

        $payment = Database::table('payments')->where('order_id', 'ord-rzp-1')->first();
        self::assertIsArray($payment);
        self::assertSame('captured', $payment['state']);
        self::assertSame(12000, (int) $payment['captured_amount_minor']);
        $coreOrder = Database::table('orders')->where('id', 'ord-rzp-1')->first();
        self::assertIsArray($coreOrder);
        self::assertSame('paid', $coreOrder['state']);

        $again = $this->call('POST', '/api/ext/siro/razorpay-payments/public/verify', [
            'razorpay_order_id' => $order['razorpay_order_id'],
            'razorpay_payment_id' => $razorpayPaymentId,
            'razorpay_signature' => $signature,
        ], $this->headers());
        self::assertIsArray($again['json']);
        self::assertTrue($again['json']['data']['duplicate']);

        // Fake transport determinism at the unit level too.
        $payload = ['idempotency_key' => 'k1', 'amount' => 100, 'currency' => 'INR', 'receipt' => 'SC-1'];
        self::assertSame(
            RazorpayService::fakeTransport('create_order', $payload),
            RazorpayService::fakeTransport('create_order', $payload)
        );
    }

    public function testWebhookSignatureStateMappingAndReplay(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-rzp-2', 'SC-RZP-2', 'buyer@example.com');
        $created = $this->call('POST', '/api/ext/siro/razorpay-payments/public/orders', [
            'order_number' => 'SC-RZP-2', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertIsArray($created['json']);
        $ref = $created['json']['data']['razorpay_order_id'];

        $payload = [
            'entity' => 'event',
            'event' => 'payment.captured',
            'contains' => ['payment'],
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_fake_webhook1',
                'order_id' => $ref,
                'amount' => 12000,
                'currency' => 'INR',
                'status' => 'captured',
            ]]],
            'created_at' => 1765000000,
        ];
        $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $bad = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $payload, $this->headers() + [
            'X-Razorpay-Signature' => hash_hmac('sha256', $raw, 'wrong-secret'),
            'X-Razorpay-Event-Id' => 'evt-rzp-1',
        ]);
        self::assertSame(401, $bad['status'], $bad['raw']);

        $signature = hash_hmac('sha256', $raw, 'razorpay-webhook-secret-9876');
        $ok = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $payload, $this->headers() + [
            'X-Razorpay-Signature' => $signature,
            'X-Razorpay-Event-Id' => 'evt-rzp-1',
        ]);
        self::assertSame(200, $ok['status'], $ok['raw']);
        self::assertIsArray($ok['json']);
        self::assertSame('captured', $ok['json']['data']['state']);
        self::assertFalse($ok['json']['data']['duplicate']);
        self::assertFalse($ok['json']['data']['ignored']);

        $payment = Database::table('payments')->where('order_id', 'ord-rzp-2')->first();
        self::assertIsArray($payment);
        self::assertSame('captured', $payment['state']);
        self::assertSame(12000, (int) $payment['captured_amount_minor']);
        $coreOrder = Database::table('orders')->where('id', 'ord-rzp-2')->first();
        self::assertIsArray($coreOrder);
        self::assertSame('paid', $coreOrder['state']);

        $replay = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $payload, $this->headers() + [
            'X-Razorpay-Signature' => $signature,
            'X-Razorpay-Event-Id' => 'evt-rzp-1',
        ]);
        self::assertIsArray($replay['json']);
        self::assertTrue($replay['json']['data']['duplicate']);

        // Amount mismatch is rejected even with a valid signature.
        $tampered = $payload;
        $tampered['payload']['payment']['entity']['amount'] = 100;
        $tamperedRaw = (string) json_encode($tampered, JSON_UNESCAPED_SLASHES);
        $mismatch = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $tampered, $this->headers() + [
            'X-Razorpay-Signature' => hash_hmac('sha256', $tamperedRaw, 'razorpay-webhook-secret-9876'),
            'X-Razorpay-Event-Id' => 'evt-rzp-2',
        ]);
        self::assertSame(422, $mismatch['status'], $mismatch['raw']);

        // Unmapped events are acknowledged as ignored after verification.
        $dispute = $payload;
        $dispute['event'] = 'payment.dispute.created';
        $disputeRaw = (string) json_encode($dispute, JSON_UNESCAPED_SLASHES);
        $ignored = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $dispute, $this->headers() + [
            'X-Razorpay-Signature' => hash_hmac('sha256', $disputeRaw, 'razorpay-webhook-secret-9876'),
            'X-Razorpay-Event-Id' => 'evt-rzp-3',
        ]);
        self::assertSame(200, $ignored['status'], $ignored['raw']);
        self::assertIsArray($ignored['json']);
        self::assertTrue($ignored['json']['data']['ignored']);

        // Signed webhooks for unknown orders are acknowledged as ignored so
        // Razorpay stops retrying; unsigned ones are rejected as bad
        // signatures without revealing whether the order exists.
        $unknown = $payload;
        $unknown['payload']['payment']['entity']['order_id'] = 'order_fake_missing';
        $unknownRaw = (string) json_encode($unknown, JSON_UNESCAPED_SLASHES);
        $missing = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $unknown, $this->headers() + [
            'X-Razorpay-Signature' => hash_hmac('sha256', $unknownRaw, 'razorpay-webhook-secret-9876'),
            'X-Razorpay-Event-Id' => 'evt-rzp-4',
        ]);
        self::assertSame(200, $missing['status'], $missing['raw']);
        self::assertIsArray($missing['json']);
        self::assertTrue($missing['json']['data']['ignored']);
        $unsigned = $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $unknown, $this->headers() + [
            'X-Razorpay-Signature' => hash_hmac('sha256', $unknownRaw, 'wrong-secret'),
            'X-Razorpay-Event-Id' => 'evt-rzp-5',
        ]);
        self::assertSame(401, $unsigned['status'], $unsigned['raw']);

        self::assertTrue((new RazorpayExtension())->verifyWebhook($raw, ['x-razorpay-signature' => $signature]));
        self::assertFalse((new RazorpayExtension())->verifyWebhook($raw, ['x-razorpay-signature' => 'deadbeef']));
        self::assertSame('authorized', RazorpayService::mapEvent('payment.authorized'));
        self::assertSame('failed', RazorpayService::mapEvent('payment.failed'));
        self::assertNull(RazorpayService::mapEvent('payment.dispute.created'));
    }

    public function testGatewayAuthorizeCaptureRefundCancel(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', array_merge($this->settingsBody(), [
            'auto_capture' => false,
        ]), $this->headers($admin));
        $this->seedOrder('ord-rzp-3', 'SC-RZP-3', 'buyer@example.com', ['total' => 8000]);
        Database::table('payments')->insert([
            'id' => 'pay-rzp-3', 'order_id' => 'ord-rzp-3', 'provider' => 'razorpay',
            'amount_minor' => 8000, 'currency' => 'INR', 'state' => 'pending',
            'provider_ref' => null, 'idempotency_key' => 'pay-idem-rzp-3',
        ]);

        $extension = new RazorpayExtension();
        $auth = $extension->execute(
            new PaymentOperation('op-1', 'pay-rzp-3', 'authorize', new Money(8000, 'INR'), 'op-idem-1'),
            ['order_id' => 'ord-rzp-3', 'provider' => 'razorpay']
        );
        self::assertSame('requires_action', $auth['state'], (string) json_encode($auth));
        self::assertStringStartsWith('order_fake_', (string) $auth['razorpay_order_id']);
        self::assertIsArray($auth['checkout']);
        self::assertSame($auth['razorpay_order_id'], $auth['checkout']['order_id']);

        // Capture before checkout verification fails cleanly.
        $early = $extension->capture('pay-rzp-3', []);
        self::assertSame('failed', $early['state']);

        // Verify with manual capture => authorized, then gateway capture.
        $service = new RazorpayService();
        $signature = RazorpayService::checkoutSignature(
            (string) $auth['razorpay_order_id'],
            'pay_fake_gateway1',
            'razorpay-key-secret-abcdef1234'
        );
        $verified = $service->verifyCheckout((string) $auth['razorpay_order_id'], 'pay_fake_gateway1', $signature);
        self::assertSame('authorized', $verified['state']);

        $capture = $extension->capture('pay-rzp-3', []);
        self::assertSame('captured', $capture['state']);
        $coreOrder = Database::table('orders')->where('id', 'ord-rzp-3')->first();
        self::assertIsArray($coreOrder);
        self::assertSame('paid', $coreOrder['state']);

        // Partial then full refund; over-refund rejected.
        $partial = $extension->refund('pay-rzp-3', 3000, []);
        self::assertSame('partially_refunded', $partial['state']);
        self::assertSame(3000, $partial['refunded_amount_minor']);
        self::assertStringStartsWith('rfnd_fake_', (string) $partial['refund_id']);
        $over = $extension->refund('pay-rzp-3', 6000, []);
        self::assertSame('failed', $over['state']);
        $full = $extension->refund('pay-rzp-3', 5000, []);
        self::assertSame('refunded', $full['state']);
        $payment = Database::table('payments')->where('id', 'pay-rzp-3')->first();
        self::assertIsArray($payment);
        self::assertSame('refunded', $payment['state']);

        $unknown = $extension->execute(
            new PaymentOperation('op-2', 'pay-x', 'authorize', new Money(100, 'INR'), 'op-idem-2'),
            ['order_id' => 'ord-rzp-missing', 'provider' => 'razorpay']
        );
        self::assertSame('failed', $unknown['state']);
        self::assertContains('authorize', $extension->capabilities());

        // Injected transport contract (live payload shape).
        $calls = [];
        $live = new RazorpayService(static function (string $action, array $payload, array $credentials, string $mode) use (&$calls): array {
            $calls[] = [$action, $payload, $credentials, $mode];
            return ['id' => 'order_live_contract1', 'status' => 'created', 'amount' => $payload['amount'], 'currency' => $payload['currency']];
        });
        $this->seedOrder('ord-rzp-4', 'SC-RZP-4', 'buyer@example.com', ['total' => 8000]);
        $scope = new CommerceScope('default', 'web', 'en', 'INR');
        $created = $live->createOrder($scope, 'SC-RZP-4', 'buyer@example.com');
        self::assertSame('order_live_contract1', $created['razorpay_order_id']);
        self::assertSame('create_order', $calls[0][0]);
        self::assertSame(8000, $calls[0][1]['amount']);
        self::assertSame('SC-RZP-4', $calls[0][1]['receipt']);
        self::assertSame(0, $calls[0][1]['payment_capture']);
        self::assertSame('rzp_test_1234567890abcd', $calls[0][2]['key_id']);
    }

    public function testStateRegressionAndRefundWebhookDedupe(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-rzp-5', 'SC-RZP-5', 'buyer@example.com');
        $created = $this->call('POST', '/api/ext/siro/razorpay-payments/public/orders', [
            'order_number' => 'SC-RZP-5', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertIsArray($created['json']);
        $order = $created['json']['data'];
        $ref = (string) $order['razorpay_order_id'];
        $signature = RazorpayService::checkoutSignature($ref, 'pay_fake_reg1', 'razorpay-key-secret-abcdef1234');
        $verified = $this->call('POST', '/api/ext/siro/razorpay-payments/public/verify', [
            'razorpay_order_id' => $ref,
            'razorpay_payment_id' => 'pay_fake_reg1',
            'razorpay_signature' => $signature,
        ], $this->headers());
        self::assertIsArray($verified['json']);
        self::assertSame('captured', $verified['json']['data']['state']);

        $webhook = function (string $event, array $entity, string $eventId, string $kind = 'payment'): array {
            $payload = [
                'entity' => 'event',
                'event' => $event,
                'contains' => [$kind],
                'payload' => [$kind => ['entity' => $entity]],
                'created_at' => 1765000000,
            ];
            $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
            return $this->call('POST', '/api/ext/siro/razorpay-payments/webhook', $payload, $this->headers() + [
                'X-Razorpay-Signature' => hash_hmac('sha256', $raw, 'razorpay-webhook-secret-9876'),
                'X-Razorpay-Event-Id' => $eventId,
            ]);
        };
        $row = static fn (): array => (array) Database::table('ext_razorpay_orders')
            ->where('razorpay_order_id', $ref)->first();

        // Gateway partial refund, then its refund.processed webhook: the
        // amount must be counted once, not twice.
        $partial = (new RazorpayExtension())->refund((string) $order['payment_id'], 3000, []);
        self::assertSame('partially_refunded', $partial['state']);
        $refundWebhook = $webhook('refund.processed', [
            'id' => (string) $partial['refund_id'],
            'payment_id' => 'pay_fake_reg1',
            'amount' => 3000,
            'currency' => 'INR',
            'status' => 'processed',
        ], 'evt-rzp-reg-1', 'refund');
        self::assertSame(200, $refundWebhook['status'], $refundWebhook['raw']);
        self::assertIsArray($refundWebhook['json']);
        self::assertTrue($refundWebhook['json']['data']['ignored']);
        self::assertSame(3000, (int) $row()['refunded_amount_minor']);
        self::assertSame('partially_refunded', $row()['state']);

        // Out-of-order weaker events and a replayed checkout signature must
        // not regress a settled payment.
        foreach (['payment.authorized', 'payment.failed'] as $index => $event) {
            $late = $webhook($event, [
                'id' => 'pay_fake_reg1', 'order_id' => $ref,
                'amount' => 12000, 'currency' => 'INR', 'status' => 'authorized',
            ], 'evt-rzp-reg-late-' . $index);
            self::assertIsArray($late['json']);
            self::assertTrue($late['json']['data']['ignored'], $event);
            self::assertSame('partially_refunded', $row()['state']);
        }
        $replay = $this->call('POST', '/api/ext/siro/razorpay-payments/public/verify', [
            'razorpay_order_id' => $ref,
            'razorpay_payment_id' => 'pay_fake_reg1',
            'razorpay_signature' => $signature,
        ], $this->headers());
        self::assertIsArray($replay['json']);
        self::assertTrue($replay['json']['data']['duplicate']);
        self::assertSame('partially_refunded', $replay['json']['data']['state']);

        // A dashboard refund (new refund id) still applies, and after full
        // refund neither verify nor payment.captured can resurrect it.
        $dashboard = $webhook('refund.processed', [
            'id' => 'rfnd_dashboard1',
            'payment_id' => 'pay_fake_reg1',
            'amount' => 9000,
            'currency' => 'INR',
            'status' => 'processed',
        ], 'evt-rzp-reg-2', 'refund');
        self::assertIsArray($dashboard['json']);
        self::assertFalse($dashboard['json']['data']['ignored']);
        self::assertSame('refunded', $row()['state']);
        self::assertSame(12000, (int) $row()['refunded_amount_minor']);
        $captured = $webhook('payment.captured', [
            'id' => 'pay_fake_reg1', 'order_id' => $ref,
            'amount' => 12000, 'currency' => 'INR', 'status' => 'captured',
        ], 'evt-rzp-reg-3');
        self::assertIsArray($captured['json']);
        self::assertTrue($captured['json']['data']['ignored']);
        self::assertSame('refunded', $row()['state']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/RazorpayPayments';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'razorpay-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableRazorpay();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/razorpay-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $this->call('GET', '/api/ext/siro/razorpay-payments/admin/settings', [], $this->headers($admin))['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(RazorpayExtension::id());
        $this->remountRoutes();
        self::assertSame(404, $this->call('GET', '/api/ext/siro/razorpay-payments/admin/settings', [], $this->headers($admin))['status']);
        self::assertSame(404, $this->call('GET', '/api/ext/siro/razorpay-payments/public', [], $this->headers())['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(RazorpayExtension::id(), true);
        $tables = $this->tableNamesLike('ext_razorpay%');
        self::assertSame([], $tables);
    }
}
