<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AdyenPayments\Extension as AdyenExtension;
use App\Extensions\Siro\AdyenPayments\AdyenService;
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
 * siro/adyen-payments: scoped settings with masked/encrypted credentials,
 * eligibility, guest-safe fake order creation + Checkout.js contract,
 * checkout signature verification, signed webhooks with idempotency,
 * gateway authorize/capture/refund/cancel, auth matrix, packaging, QIT-lite.
 */
final class ExtensionAdyenPaymentsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private string|false $previousAppKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AdyenExtension::class);
        $this->previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=adyen-test-app-key-0123456789abcdef');
        $_ENV['APP_KEY'] = 'adyen-test-app-key-0123456789abcdef';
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
        $email = 'adyen-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'adyen', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'adyen-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableAdyen(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AdyenExtension())->manifest()));
        $service->enable(AdyenExtension::id());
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
            'currency' => $opts['currency'] ?? 'EUR',
            'subtotal_minor' => $opts['total'] ?? 12000,
            'grand_total_minor' => $opts['total'] ?? 12000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private const HMAC_KEY = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    /** @return array<string, mixed> */
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'mode' => 'sandbox',
            'api_key' => 'adyen-api-key-abcdef1234',
            'merchant_account' => 'SiroTestMerchant',
            'hmac_key' => self::HMAC_KEY,
            'client_key' => 'test_clientkey1234',
            'live_prefix' => '',
            'return_url' => 'https://shop.example/checkout/adyen-return',
            'currencies' => ['EUR', 'USD'],
            'countries' => ['NL', 'DE', 'US'],
            'min_amount_minor' => 0,
            'max_amount_minor' => 100000,
            'auto_capture' => true,
            'show_on_checkout' => true,
        ];
    }

    /** Signed Adyen standard-notification body for a session reference. */
    private function webhookBody(string $eventCode, string $reference, int $amount, string $currency = 'EUR', string $success = 'true', string $psp = 'psp_test_1234567890', ?string $hmacKey = null): string
    {
        $item = [
            'eventCode' => $eventCode,
            'success' => $success,
            'pspReference' => $psp,
            'merchantReference' => $reference,
            'merchantAccountCode' => 'SiroTestMerchant',
            'amount' => ['value' => $amount, 'currency' => $currency],
        ];
        $item['additionalData'] = [
            'hmacSignature' => AdyenService::notificationSignature($item, $hmacKey ?? self::HMAC_KEY),
        ];
        return (string) json_encode(['notificationItems' => [['NotificationRequestItem' => $item]]]);
    }

    /** @return array{status: int, json: mixed, raw: string} */
    private function callWebhook(string $rawBody): array
    {
        Request::resetCache();
        $property = (new \ReflectionClass(Request::class))->getProperty('rawBodyCache');
        $property->setAccessible(true);
        $property->setValue(null, $rawBody);
        $request = new Request('POST', '/api/ext/siro/adyen-payments/webhook', [], $this->headers(), [], '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        Request::resetCache();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    public function testManifestAndMigrationDeclareScopedAdyen(): void
    {
        self::assertContains(AdyenExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new AdyenExtension())->manifest();
        self::assertSame('siro/adyen-payments', $manifest['id']);
        self::assertSame(['payment.provider', 'adyen:read', 'adyen:manage'], $manifest['capabilities']);
        self::assertSame(['adyen:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261208150001_create_ext_adyen_payments.php', $manifest['migrations'][0]);
        self::assertSame(['checkout'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame(['adyen'], array_keys((new AdyenExtension())->paymentGateways()));
        self::assertSame('adyen', PaymentProviderRegistry::canonical('adyen'));

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/AdyenPayments/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/adyen-payments', $package['id'] ?? null);
        self::assertSame(['checkout'], $package['slots']['storefront'] ?? null);

        $this->enableAdyen();
        foreach (['ext_adyen_settings', 'ext_adyen_sessions', 'ext_adyen_events'] as $table) {
            $statement = Database::connection()->query('SELECT store_id, channel_id FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
        foreach (['ext_adyen_modifications'] as $table) {
            $statement = Database::connection()->query('SELECT session_ref, kind, status FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableAdyen();
        $noAuth = $this->call('GET', '/api/ext/siro/adyen-payments/admin/settings', [], $this->headers());
        self::assertSame(401, $noAuth['status']);
        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/adyen-payments/admin/settings', [], $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($viewer))['status']);
        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/adyen-payments/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status'], $allowed['raw']);
        self::assertSame('sandbox', $allowed['json']['data']['mode']);
        self::assertFalse($allowed['json']['data']['enabled']);
    }

    public function testSettingsMaskAndEncryptCredentialsAndScope(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $saved = $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
        $settings = $saved['json']['data'];
        self::assertTrue($settings['enabled']);
        self::assertTrue($settings['configured']);
        self::assertTrue($settings['webhook_configured']);
        self::assertSame('••••1234', $settings['api_key']);
        self::assertSame('••••hant', $settings['merchant_account']);
        self::assertSame('••••eeff', $settings['hmac_key']);
        self::assertSame('••••1234', $settings['client_key']);
        self::assertStringNotContainsString('adyen-api-key', $saved['raw']);
        self::assertStringNotContainsString(self::HMAC_KEY, $saved['raw']);

        $row = Database::table('ext_adyen_settings')->first();
        self::assertIsArray($row);
        self::assertStringNotContainsString('adyen-api-key', (string) $row['api_key_enc']);
        self::assertStringNotContainsString('SiroTestMerchant', (string) $row['merchant_account_enc']);
        self::assertStringNotContainsString(self::HMAC_KEY, (string) $row['hmac_key_enc']);

        // Masked round-trip keeps secrets; omitted fields keep values.
        $replay = $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', [
            'api_key' => '••••1234',
            'max_amount_minor' => 50000,
        ], $this->headers($admin));
        self::assertSame(200, $replay['status'], $replay['raw']);
        self::assertSame('••••1234', $replay['json']['data']['api_key']);
        self::assertSame(50000, $replay['json']['data']['max_amount_minor']);
        self::assertSame(['EUR', 'USD'], $replay['json']['data']['currencies']);

        // Other scope is isolated (defaults, disabled).
        $other = $this->call('GET', '/api/ext/siro/adyen-payments/admin/settings', [], $this->headers($admin, 'other-store', 'web'));
        self::assertSame(200, $other['status'], $other['raw']);
        self::assertFalse($other['json']['data']['enabled']);
        self::assertSame('', $other['json']['data']['api_key']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $cases = [
            ['mode' => 'production'],
            ['hmac_key' => 'not-hex!'],
            ['hmac_key' => 'abc'],
            ['live_prefix' => 'bad prefix!'],
            ['return_url' => 'http://insecure.example/return'],
            ['currencies' => ['EURO']],
            ['countries' => ['NLD']],
            ['min_amount_minor' => 5000, 'max_amount_minor' => 100],
            ['min_amount_minor' => -1],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body) . ' got ' . $response['raw']);
        }
    }

    public function testPublicPayloadAndEligibility(): void
    {
        $this->enableAdyen();
        $inactive = $this->call('GET', '/api/ext/siro/adyen-payments/public', [], $this->headers());
        self::assertSame(200, $inactive['status'], $inactive['raw']);
        self::assertFalse($inactive['json']['data']['enabled']);
        self::assertSame('', $inactive['json']['data']['client_key']);

        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $public = $this->call('GET', '/api/ext/siro/adyen-payments/public', [], $this->headers());
        self::assertTrue($public['json']['data']['enabled']);
        self::assertSame('test_clientkey1234', $public['json']['data']['client_key']);
        self::assertStringNotContainsString('adyen-api-key', $public['raw']);
        self::assertStringNotContainsString(self::HMAC_KEY, $public['raw']);

        $eligible = $this->call('POST', '/api/ext/siro/adyen-payments/public/eligibility', [
            'amount_minor' => 12000, 'currency' => 'EUR', 'country' => 'NL',
        ], $this->headers());
        self::assertSame(200, $eligible['status'], $eligible['raw']);
        self::assertTrue($eligible['json']['data']['eligible']);
        self::assertSame([], $eligible['json']['data']['reasons']);

        $cases = [
            [['amount_minor' => 12000, 'currency' => 'JPY'], 'currency_not_supported'],
            [['amount_minor' => 12000, 'currency' => 'EUR', 'country' => 'FR'], 'country_not_supported'],
            [['amount_minor' => 200000, 'currency' => 'EUR'], 'above_maximum'],
        ];
        foreach ($cases as [$body, $reason]) {
            $response = $this->call('POST', '/api/ext/siro/adyen-payments/public/eligibility', $body, $this->headers());
            self::assertSame(200, $response['status'], $response['raw']);
            self::assertFalse($response['json']['data']['eligible']);
            self::assertContains($reason, $response['json']['data']['reasons']);
        }
        $invalid = $this->call('POST', '/api/ext/siro/adyen-payments/public/eligibility', [
            'amount_minor' => 0, 'currency' => 'EUR',
        ], $this->headers());
        self::assertSame(422, $invalid['status']);
    }

    public function testGuestSessionFakeDeterministicIdempotentAndStatus(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-ady-1', 'SC-ADY-1', 'buyer@example.com', ['total' => 12000]);

        $wrong = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', [
            'order_number' => 'SC-ADY-1', 'email' => 'other@example.com',
        ], $this->headers());
        self::assertSame(422, $wrong['status']);
        self::assertStringNotContainsString('buyer@example.com', $wrong['raw']);

        $created = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', [
            'order_number' => 'SC-ADY-1', 'email' => 'buyer@example.com', 'country' => 'NL',
        ], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        $session = $created['json']['data'];
        self::assertSame('pending', $session['state']);
        self::assertSame(12000, $session['amount_minor']);
        self::assertSame('EUR', $session['currency']);
        self::assertSame('SC-ADY-1', $session['reference']);
        self::assertStringStartsWith('CS_fake_', (string) $session['session_id']);
        self::assertStringStartsWith('https://checkout-test.adyen.com/checkout/fake/', (string) $session['redirect_url']);
        self::assertSame('test_clientkey1234', $session['client_key']);

        // Idempotent replay returns the same session, no second row.
        $replay = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', [
            'order_number' => 'SC-ADY-1', 'email' => 'buyer@example.com', 'country' => 'NL',
        ], $this->headers());
        self::assertSame(200, $replay['status'], $replay['raw']);
        self::assertSame($session['session_id'], $replay['json']['data']['session_id']);
        self::assertSame($session['id'], $replay['json']['data']['id']);

        $payment = Database::table('payments')->where('order_id', 'ord-ady-1')->first();
        self::assertIsArray($payment);
        self::assertSame('adyen', $payment['provider']);
        self::assertSame($session['session_id'], $payment['provider_ref']);

        $status = $this->call('POST', '/api/ext/siro/adyen-payments/public/status', [
            'order_number' => 'SC-ADY-1', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertSame(200, $status['status'], $status['raw']);
        self::assertSame('pending', $status['json']['data']['state']);
        $badStatus = $this->call('POST', '/api/ext/siro/adyen-payments/public/status', [
            'order_number' => 'SC-ADY-1', 'email' => 'other@example.com',
        ], $this->headers());
        self::assertSame(422, $badStatus['status']);

        // Deterministic fake transport.
        $fake = AdyenService::fakeTransport('create_session', [
            'idempotency_key' => 'k1', 'amount' => 100, 'currency' => 'EUR', 'reference' => 'R1',
        ]);
        self::assertSame($fake, AdyenService::fakeTransport('create_session', [
            'idempotency_key' => 'k1', 'amount' => 100, 'currency' => 'EUR', 'reference' => 'R1',
        ]));
        self::assertTrue($fake['fake']);
    }

    public function testWebhookSignatureStateMappingAndReplay(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-ady-2', 'SC-ADY-2', 'buyer@example.com', ['total' => 12000]);
        $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', [
            'order_number' => 'SC-ADY-2', 'email' => 'buyer@example.com',
        ], $this->headers());

        // Bad signature: 401, no state change.
        $bad = $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-ADY-2', 12000, 'EUR', 'true', 'psp_test_1234567890', str_repeat('ff', 32)));
        self::assertSame(401, $bad['status'], $bad['raw']);
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-ady-2')->first();
        self::assertIsArray($row);
        self::assertSame('pending', $row['state']);

        // Authorisation then capture; body is Adyen's [accepted].
        $auth = $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-ADY-2', 12000));
        self::assertSame(200, $auth['status'], $auth['raw']);
        self::assertSame('[accepted]', trim($auth['raw']));
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-ady-2')->first();
        self::assertIsArray($row);
        self::assertSame('authorized', $row['state']);
        self::assertSame('psp_test_1234567890', $row['psp_reference']);

        $capture = $this->callWebhook($this->webhookBody('CAPTURE', 'SC-ADY-2', 12000));
        self::assertSame(200, $capture['status'], $capture['raw']);
        $payment = Database::table('payments')->where('order_id', 'ord-ady-2')->first();
        self::assertIsArray($payment);
        self::assertSame('captured', $payment['state']);
        self::assertSame(12000, (int) $payment['captured_amount_minor']);
        $coreOrder = Database::table('orders')->where('id', 'ord-ady-2')->first();
        self::assertIsArray($coreOrder);
        self::assertSame('paid', $coreOrder['state']);

        // Replay: acknowledged, exactly one event row, no double effect.
        $replay = $this->callWebhook($this->webhookBody('CAPTURE', 'SC-ADY-2', 12000));
        self::assertSame(200, $replay['status'], $replay['raw']);
        $events = Database::table('ext_adyen_events')->where('event_type', 'CAPTURE')->get();
        self::assertCount(1, $events);

        // Amount mismatch on authorisation is rejected.
        $this->seedOrder('ord-ady-2b', 'SC-ADY-2B', 'buyer@example.com', ['total' => 9000]);
        $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', [
            'order_number' => 'SC-ADY-2B', 'email' => 'buyer@example.com',
        ], $this->headers());
        $mismatch = $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-ADY-2B', 9999, 'EUR', 'true', 'psp_test_other'));
        self::assertSame(422, $mismatch['status'], $mismatch['raw']);

        // Unmapped event is acknowledged after signature verification.
        $ignored = $this->callWebhook($this->webhookBody('REPORT_AVAILABLE', 'SC-ADY-2', 12000, 'EUR', 'true', 'psp_test_report'));
        self::assertSame(200, $ignored['status'], $ignored['raw']);
        self::assertSame('[accepted]', trim($ignored['raw']));

        // Unknown reference: 404.
        $missing = $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-UNKNOWN', 100));
        self::assertSame(404, $missing['status']);

        self::assertSame('authorized', AdyenService::mapEvent('AUTHORISATION'));
        self::assertSame('captured', AdyenService::mapEvent('CAPTURE'));
        self::assertSame('voided', AdyenService::mapEvent('CANCELLATION'));
        self::assertNull(AdyenService::mapEvent('REPORT_AVAILABLE'));

        // Gateway-contract verifyWebhook.
        $service = new AdyenService();
        self::assertTrue($service->verifyWebhook($this->webhookBody('CAPTURE', 'SC-ADY-2', 12000), []));
        self::assertFalse($service->verifyWebhook(
            $this->webhookBody('CAPTURE', 'SC-ADY-2', 12000, 'EUR', 'true', 'psp_x', str_repeat('ff', 32)),
            []
        ));
    }

    public function testGatewayAuthorizeCaptureRefundVoid(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', array_merge($this->settingsBody(), [
            'auto_capture' => false,
        ]), $this->headers($admin));
        $this->seedOrder('ord-ady-3', 'SC-ADY-3', 'buyer@example.com', ['total' => 8000]);
        Database::table('payments')->insert([
            'id' => 'pay-ady-3', 'order_id' => 'ord-ady-3', 'provider' => 'adyen',
            'amount_minor' => 8000, 'currency' => 'EUR', 'state' => 'pending',
            'provider_ref' => null, 'idempotency_key' => 'pay-idem-ady-3',
        ]);

        $extension = new AdyenExtension();
        $auth = $extension->execute(
            new PaymentOperation('op-1', 'pay-ady-3', 'authorize', new Money(8000, 'EUR'), 'op-idem-1'),
            ['order_id' => 'ord-ady-3', 'provider' => 'adyen']
        );
        self::assertSame('requires_action', $auth['state'], (string) json_encode($auth));
        self::assertStringStartsWith('CS_fake_', (string) $auth['session_id']);
        self::assertStringStartsWith('https://', (string) $auth['redirect_url']);

        // Capture before authorisation webhook fails cleanly.
        self::assertSame('failed', $extension->capture('pay-ady-3', [])['state']);

        $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-ADY-3', 8000, 'EUR', 'true', 'psp_test_gateway1'));
        $capture = $extension->capture('pay-ady-3', []);
        self::assertSame('captured', $capture['state']);
        // Audit F2: local capture acceptance is not money confirmation;
        // the order moves to paid only on the CAPTURE success webhook.
        $coreOrder = Database::table('orders')->where('id', 'ord-ady-3')->first();
        self::assertIsArray($coreOrder);
        self::assertSame('awaiting_payment', $coreOrder['state']);
        $this->callWebhook($this->webhookBody('CAPTURE', 'SC-ADY-3', 8000, 'EUR', 'true', 'psp_test_gateway_cap'));
        $coreOrder = Database::table('orders')->where('id', 'ord-ady-3')->first();
        self::assertIsArray($coreOrder);
        self::assertSame('paid', $coreOrder['state']);

        // Partial then full refund; over-refund rejected.
        $partial = $extension->refund('pay-ady-3', 3000, []);
        self::assertSame('partially_refunded', $partial['state']);
        self::assertSame(3000, $partial['refunded_amount_minor']);
        self::assertStringStartsWith('psp_fake_', (string) $partial['refund_psp_reference']);
        self::assertSame('failed', $extension->refund('pay-ady-3', 6000, [])['state']);
        $full = $extension->refund('pay-ady-3', 5000, []);
        self::assertSame('refunded', $full['state']);
        $payment = Database::table('payments')->where('id', 'pay-ady-3')->first();
        self::assertIsArray($payment);
        self::assertSame('refunded', $payment['state']);

        // Void path on a second authorized payment.
        $this->seedOrder('ord-ady-4', 'SC-ADY-4', 'buyer@example.com', ['total' => 5000]);
        $created = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', [
            'order_number' => 'SC-ADY-4', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        $voidPaymentId = (string) $created['json']['data']['payment_id'];
        $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-ADY-4', 5000, 'EUR', 'true', 'psp_test_void1'));
        $void = $extension->cancel($voidPaymentId, []);
        self::assertSame('voided', $void['state']);
        self::assertSame('voided', $extension->cancel($voidPaymentId, [])['state']);

        $unknown = $extension->execute(
            new PaymentOperation('op-2', 'pay-x', 'authorize', new Money(100, 'EUR'), 'op-idem-2'),
            ['order_id' => 'ord-ady-missing', 'provider' => 'adyen']
        );
        self::assertSame('failed', $unknown['state']);
        self::assertContains('authorize', $extension->capabilities());

        // Injected transport contract (live payload shape).
        $calls = [];
        $live = new AdyenService(static function (string $action, array $payload, array $credentials, string $mode) use (&$calls): array {
            $calls[] = [$action, $payload, $credentials, $mode];
            return ['id' => 'CS_live_contract1', 'url' => 'https://checkout-live.example/session'];
        });
        $this->seedOrder('ord-ady-5', 'SC-ADY-5', 'buyer@example.com', ['total' => 8000]);
        $scope = new CommerceScope('default', 'web', 'en', 'EUR');
        $session = $live->createSession($scope, 'SC-ADY-5', 'buyer@example.com', 'NL');
        self::assertSame('CS_live_contract1', $session['session_id']);
        self::assertSame('create_session', $calls[0][0]);
        self::assertSame(8000, $calls[0][1]['amount']);
        self::assertSame('SC-ADY-5', $calls[0][1]['reference']);
        self::assertSame('NL', $calls[0][1]['country_code']);
        self::assertFalse($calls[0][1]['auto_capture']);
        self::assertSame('adyen-api-key-abcdef1234', $calls[0][2]['api_key']);
        self::assertSame('SiroTestMerchant', $calls[0][2]['merchant_account']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/AdyenPayments';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'adyen-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $this->call('GET', '/api/ext/siro/adyen-payments/admin/settings', [], $this->headers($admin))['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(AdyenExtension::id());
        $this->remountRoutes();
        self::assertSame(404, $this->call('GET', '/api/ext/siro/adyen-payments/admin/settings', [], $this->headers($admin))['status']);
        self::assertSame(404, $this->call('GET', '/api/ext/siro/adyen-payments/public', [], $this->headers())['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(AdyenExtension::id(), true);
        $tables = $this->tableNamesLike('ext_adyen%');
        self::assertSame([], $tables);
    }
}
