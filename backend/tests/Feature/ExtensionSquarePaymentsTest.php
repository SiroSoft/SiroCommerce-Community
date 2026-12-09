<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\SquarePayments\Extension as SquareExtension;
use App\Extensions\Siro\SquarePayments\SquarePaymentsService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Payment\Domain\PaymentOperation;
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
 * siro/square-payments: scoped settings with masked/encrypted credentials,
 * eligibility, guest-safe sandbox payments, capture/void/refund state
 * guards, signed webhooks, gateway authorize, auth matrix, packaging and
 * QIT-lite.
 */
final class ExtensionSquarePaymentsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private string|false $previousAppKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(SquareExtension::class);
        $this->previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=square-test-app-key-0123456789abcdef');
        $_ENV['APP_KEY'] = 'square-test-app-key-0123456789abcdef';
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
        $email = 'square-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'square', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'square-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableSquare(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new SquareExtension())->manifest()));
        $service->enable(SquareExtension::id());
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
            'currency' => $opts['currency'] ?? 'USD',
            'subtotal_minor' => $opts['total'] ?? 12000,
            'grand_total_minor' => $opts['total'] ?? 12000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, mixed> */
    private function settingsBody(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true,
            'mode' => 'sandbox',
            'capture_mode' => 'automatic',
            'access_token' => 'sq-access-token-abcdef1234',
            'application_id' => 'sandbox-sq0idb-app-5678',
            'location_id' => 'L-location-9012',
            'webhook_signature_key' => 'sq-webhook-key-3456',
            'webhook_notification_url' => 'https://shop.example.test/api/ext/siro/square-payments/webhook',
            'min_amount_minor' => 100,
            'max_amount_minor' => 100000,
            'countries' => ['US', 'CA', 'GB'],
            'currencies' => ['USD', 'CAD', 'GBP'],
            'show_on_checkout' => true,
        ], $overrides);
    }

    private function configure(string $admin, array $overrides = []): void
    {
        $saved = $this->call('PUT', '/api/ext/siro/square-payments/admin/settings', $this->settingsBody($overrides), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
    }

    public function testManifestAndMigrationDeclareScopedSquare(): void
    {
        self::assertContains(SquareExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new SquareExtension())->manifest();
        self::assertSame('siro/square-payments', $manifest['id']);
        self::assertSame(['payment.provider', 'square-payments:read', 'square-payments:manage'], $manifest['capabilities']);
        self::assertSame(['square-payments:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261208124501_create_ext_square_payments.php', $manifest['migrations'][0]);
        self::assertSame(['checkout'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame(['square'], array_keys((new SquareExtension())->paymentGateways()));

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/SquarePayments/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/square-payments', $package['id'] ?? null);
        self::assertSame(['checkout'], $package['slots']['storefront'] ?? null);

        $this->enableSquare();
        foreach (['ext_square_settings', 'ext_square_payments', 'ext_square_events'] as $table) {
            $statement = Database::connection()->query('SELECT store_id, channel_id FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableSquare();
        self::assertSame(401, $this->call('GET', '/api/ext/siro/square-payments/admin/settings', [], $this->headers())['status']);

        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/square-payments/admin/settings', [], $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('PUT', '/api/ext/siro/square-payments/admin/settings', $this->settingsBody(), $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('POST', '/api/ext/siro/square-payments/admin/payments/x/refund', [], $this->headers($viewer))['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/square-payments/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('sandbox', $allowed['json']['data']['mode']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptAllCredentialsAndScope(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/square-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
        self::assertIsArray($saved['json']);
        $data = $saved['json']['data'];
        self::assertTrue($data['enabled']);
        self::assertTrue($data['configured']);
        self::assertSame('••••1234', $data['access_token']);
        self::assertSame('••••5678', $data['application_id']);
        self::assertSame('••••9012', $data['location_id']);
        self::assertSame('••••3456', $data['webhook_signature_key']);
        self::assertStringNotContainsString('sq-access-token', $saved['raw']);
        self::assertStringNotContainsString('sandbox-sq0idb', $saved['raw']);
        self::assertStringNotContainsString('L-location', $saved['raw']);
        self::assertStringNotContainsString('sq-webhook-key', $saved['raw']);

        $row = Database::table('ext_square_settings')->first();
        self::assertIsArray($row);
        foreach (['access_token_enc' => 'sq-access-token', 'application_id_enc' => 'sandbox-sq0idb', 'location_id_enc' => 'L-location', 'webhook_signature_key_enc' => 'sq-webhook-key'] as $column => $plain) {
            self::assertStringNotContainsString($plain, (string) $row[$column], $column);
        }

        // Masked round-trip keeps secrets; partial update keeps the rest.
        $replay = $this->call('PUT', '/api/ext/siro/square-payments/admin/settings', [
            'access_token' => '••••1234',
            'min_amount_minor' => 500,
        ], $this->headers($admin));
        self::assertSame(200, $replay['status'], $replay['raw']);
        self::assertIsArray($replay['json']);
        self::assertSame('••••1234', $replay['json']['data']['access_token']);
        self::assertSame(500, $replay['json']['data']['min_amount_minor']);
        self::assertSame(['US', 'CA', 'GB'], $replay['json']['data']['countries']);

        // Clearing the access token + production mode => not configured.
        $cleared = $this->call('PUT', '/api/ext/siro/square-payments/admin/settings', [
            'access_token' => '',
            'mode' => 'production',
        ], $this->headers($admin));
        self::assertIsArray($cleared['json']);
        self::assertFalse($cleared['json']['data']['access_token_configured']);
        self::assertFalse($cleared['json']['data']['configured']);

        // Scope isolation.
        $other = $this->call('GET', '/api/ext/siro/square-payments/admin/settings', [], $this->headers($admin, 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');
        $cases = [
            ['mode' => 'test'],
            ['capture_mode' => 'later'],
            ['min_amount_minor' => -1],
            ['min_amount_minor' => 9000, 'max_amount_minor' => 100],
            ['countries' => ['USA']],
            ['currencies' => ['US']],
            ['enabled' => 'maybe'],
            ['webhook_notification_url' => 'http://insecure.example.test/hook'],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/square-payments/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body) . ' got ' . $response['raw']);
        }
    }

    public function testPublicPayloadAndEligibility(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');

        $inactive = $this->call('GET', '/api/ext/siro/square-payments/public', [], $this->headers());
        self::assertIsArray($inactive['json']);
        self::assertFalse($inactive['json']['data']['enabled']);
        self::assertSame('', $inactive['json']['data']['application_id']);

        $this->configure($admin);
        $public = $this->call('GET', '/api/ext/siro/square-payments/public', [], $this->headers());
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['enabled']);
        // Public Square identifiers for the Web Payments SDK only.
        self::assertSame('sandbox-sq0idb-app-5678', $public['json']['data']['application_id']);
        self::assertSame('L-location-9012', $public['json']['data']['location_id']);
        self::assertStringNotContainsString('access_token', $public['raw']);
        self::assertStringNotContainsString('webhook_signature_key', $public['raw']);
        self::assertStringNotContainsString('sq-access-token', $public['raw']);

        $eligible = $this->call('POST', '/api/ext/siro/square-payments/public/eligibility', [
            'amount_minor' => 12000, 'currency' => 'USD', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $eligible['status'], $eligible['raw']);
        self::assertIsArray($eligible['json']);
        self::assertTrue($eligible['json']['data']['eligible']);
        self::assertSame([], $eligible['json']['data']['reasons']);

        $cases = [
            [['amount_minor' => 50, 'currency' => 'USD', 'country' => 'US'], 'below_minimum'],
            [['amount_minor' => 200000, 'currency' => 'USD', 'country' => 'US'], 'above_maximum'],
            [['amount_minor' => 12000, 'currency' => 'VND', 'country' => 'US'], 'currency_not_supported'],
            [['amount_minor' => 12000, 'currency' => 'USD', 'country' => 'VN'], 'country_not_supported'],
            [['amount_minor' => 12000, 'currency' => 'CAD', 'country' => 'US'], 'currency_country_mismatch'],
        ];
        foreach ($cases as [$body, $reason]) {
            $response = $this->call('POST', '/api/ext/siro/square-payments/public/eligibility', $body, $this->headers());
            self::assertIsArray($response['json']);
            self::assertFalse($response['json']['data']['eligible']);
            self::assertContains($reason, $response['json']['data']['reasons']);
        }

        $invalid = $this->call('POST', '/api/ext/siro/square-payments/public/eligibility', [
            'amount_minor' => 0, 'currency' => 'USD',
        ], $this->headers());
        self::assertSame(422, $invalid['status']);
    }

    public function testGuestPaymentSandboxCapturedAndReplaySafe(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');
        $this->configure($admin);
        $this->seedOrder('ord-sq-1', 'SC-SQ-1', 'buyer@example.com');

        $wrong = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-1', 'email' => 'other@example.com', 'source_id' => 'cnon:card-nonce-ok', 'country' => 'US',
        ], $this->headers());
        self::assertSame(422, $wrong['status']);
        self::assertStringContainsString('No order matches that number and email', $wrong['raw']);

        $created = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-1', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-ok', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        self::assertIsArray($created['json']);
        $payment = $created['json']['data'];
        self::assertSame('captured', $payment['state']);
        self::assertSame(12000, $payment['amount_minor']);
        self::assertSame(12000, $payment['captured_amount_minor']);
        self::assertStringStartsWith('sq_fake_', $payment['provider_ref']);

        $order = Database::table('orders')->where('id', 'ord-sq-1')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);
        $core = Database::table('payments')->where('order_id', 'ord-sq-1')->first();
        self::assertIsArray($core);
        self::assertSame('square', $core['provider']);
        self::assertSame('captured', $core['state']);

        // A second source token for the paid order must not charge again:
        // the existing payment is returned instead.
        $again = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-1', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-ok-2', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $again['status'], $again['raw']);
        self::assertIsArray($again['json']);
        self::assertSame($payment['provider_ref'], $again['json']['data']['provider_ref']);
        self::assertSame($payment['id'], $again['json']['data']['id']);

        // Declined sandbox source records a failed payment, order unpaid.
        $this->seedOrder('ord-sq-2', 'SC-SQ-2', 'buyer@example.com');
        $declined = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-2', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-declined', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $declined['status'], $declined['raw']);
        self::assertIsArray($declined['json']);
        self::assertSame('failed', $declined['json']['data']['state']);

        // Fake transport determinism at the unit level too.
        $payload = ['idempotency_key' => 'k1', 'reference_id' => 'o1', 'source_id' => 'cnon:card-nonce-ok', 'autocomplete' => true];
        self::assertSame(
            SquarePaymentsService::fakeTransport('create_payment', $payload),
            SquarePaymentsService::fakeTransport('create_payment', $payload)
        );
    }

    public function testManualCaptureVoidAndRefundGuards(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');
        $this->configure($admin, ['capture_mode' => 'manual']);

        // Authorized -> capture -> partial refund -> full refund.
        $this->seedOrder('ord-sq-3', 'SC-SQ-3', 'buyer@example.com', ['total' => 8000]);
        $created = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-3', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-ok', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($created['json']);
        self::assertSame('authorized', $created['json']['data']['state']);
        $id = $created['json']['data']['id'];

        $earlyRefund = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/refund', [], $this->headers($admin));
        self::assertSame(409, $earlyRefund['status'], $earlyRefund['raw']);

        $captured = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/capture', [], $this->headers($admin));
        self::assertSame(200, $captured['status'], $captured['raw']);
        self::assertIsArray($captured['json']);
        self::assertSame('captured', $captured['json']['data']['state']);
        self::assertSame(8000, $captured['json']['data']['captured_amount_minor']);
        // Capture replay is an idempotent no-op.
        $recapture = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/capture', [], $this->headers($admin));
        self::assertSame(200, $recapture['status'], $recapture['raw']);
        // Void after capture is refused (refund instead).
        self::assertSame(409, $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/void', [], $this->headers($admin))['status']);

        $partial = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/refund', ['amount_minor' => 3000], $this->headers($admin));
        self::assertSame(200, $partial['status'], $partial['raw']);
        self::assertIsArray($partial['json']);
        self::assertSame('partially_refunded', $partial['json']['data']['state']);
        self::assertSame(3000, $partial['json']['data']['refunded_amount_minor']);
        self::assertStringStartsWith('sq_fake_refund_', $partial['json']['data']['refund_ref']);

        $over = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/refund', ['amount_minor' => 6000], $this->headers($admin));
        self::assertSame(409, $over['status'], $over['raw']);

        $rest = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $id . '/refund', [], $this->headers($admin));
        self::assertIsArray($rest['json']);
        self::assertSame('refunded', $rest['json']['data']['state']);
        self::assertSame(8000, $rest['json']['data']['refunded_amount_minor']);
        $core = Database::table('payments')->where('order_id', 'ord-sq-3')->first();
        self::assertIsArray($core);
        self::assertSame('refunded', $core['state']);
        self::assertSame(8000, (int) $core['refunded_amount_minor']);

        // Authorized -> void.
        $this->seedOrder('ord-sq-4', 'SC-SQ-4', 'buyer@example.com', ['total' => 5000]);
        $second = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-4', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-ok', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($second['json']);
        $voided = $this->call('POST', '/api/ext/siro/square-payments/admin/payments/' . $second['json']['data']['id'] . '/void', [], $this->headers($admin));
        self::assertSame(200, $voided['status'], $voided['raw']);
        self::assertIsArray($voided['json']);
        self::assertSame('cancelled', $voided['json']['data']['state']);

        // Admin list is scoped.
        $list = $this->call('GET', '/api/ext/siro/square-payments/admin/payments', [], $this->headers($admin));
        self::assertIsArray($list['json']);
        self::assertCount(2, $list['json']['data']['payments']);
        $otherScope = $this->call('GET', '/api/ext/siro/square-payments/admin/payments', [], $this->headers($admin, 'store-b', 'web'));
        self::assertIsArray($otherScope['json']);
        self::assertSame([], $otherScope['json']['data']['payments']);
    }

    public function testWebhookSignatureStateMappingAndReplay(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');
        $this->configure($admin, ['capture_mode' => 'manual']);
        $this->seedOrder('ord-sq-5', 'SC-SQ-5', 'buyer@example.com');
        $created = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-5', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-ok', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($created['json']);
        $ref = $created['json']['data']['provider_ref'];
        $notificationUrl = 'https://shop.example.test/api/ext/siro/square-payments/webhook';
        $sign = static fn (string $raw, string $key): string => base64_encode(hash_hmac('sha256', $notificationUrl . $raw, $key, true));

        $payload = [
            'event_id' => 'evt-sq-1',
            'type' => 'payment.updated',
            'data' => ['type' => 'payment', 'id' => $ref, 'object' => ['payment' => ['id' => $ref, 'status' => 'COMPLETED']]],
        ];
        $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        // Real Square deliveries carry no Idempotency-Key (and no auth):
        // the webhook route must not 422 them. Signature verification is
        // the gate instead — bad signature 401, good signature 200.
        $providerHeaders = $this->headers();
        unset($providerHeaders['Idempotency-Key']);
        $bad = $this->call('POST', '/api/ext/siro/square-payments/webhook', $payload, $providerHeaders + [
            'X-Square-Hmacsha256-Signature' => $sign($raw, 'wrong-key'),
        ]);
        self::assertSame(401, $bad['status'], $bad['raw']);

        $ok = $this->call('POST', '/api/ext/siro/square-payments/webhook', $payload, $providerHeaders + [
            'X-Square-Hmacsha256-Signature' => $sign($raw, 'sq-webhook-key-3456'),
        ]);
        self::assertSame(200, $ok['status'], $ok['raw']);
        self::assertIsArray($ok['json']);
        self::assertSame('captured', $ok['json']['data']['state']);
        self::assertFalse($ok['json']['data']['duplicate']);
        $order = Database::table('orders')->where('id', 'ord-sq-5')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);

        // Replay of the same provider event (still no Idempotency-Key)
        // dedupes on event_id instead of double-processing.
        $replay = $this->call('POST', '/api/ext/siro/square-payments/webhook', $payload, $providerHeaders + [
            'X-Square-Hmacsha256-Signature' => $sign($raw, 'sq-webhook-key-3456'),
        ]);
        self::assertIsArray($replay['json']);
        self::assertTrue($replay['json']['data']['duplicate']);

        $unknown = [
            'event_id' => 'evt-sq-2',
            'type' => 'payment.updated',
            'data' => ['object' => ['payment' => ['id' => 'sq_missing', 'status' => 'COMPLETED']]],
        ];
        $unknownRaw = (string) json_encode($unknown, JSON_UNESCAPED_SLASHES);
        $missing = $this->call('POST', '/api/ext/siro/square-payments/webhook', $unknown, $providerHeaders + [
            'X-Square-Hmacsha256-Signature' => $sign($unknownRaw, 'sq-webhook-key-3456'),
        ]);
        self::assertSame(404, $missing['status']);

        // The exemption is webhook-only: an ordinary extension mutation
        // without an Idempotency-Key is still rejected 422.
        $noKey = $this->call('POST', '/api/ext/siro/square-payments/public/eligibility', [
            'country' => 'US', 'currency' => 'USD', 'amount_minor' => 12000,
        ], $providerHeaders);
        self::assertSame(422, $noKey['status'], $noKey['raw']);

        self::assertTrue((new SquareExtension())->verifyWebhook($raw, ['x-square-hmacsha256-signature' => $sign($raw, 'sq-webhook-key-3456')]));
        self::assertFalse((new SquareExtension())->verifyWebhook($raw, ['x-square-hmacsha256-signature' => 'deadbeef']));
        self::assertSame('authorized', SquarePaymentsService::mapState('APPROVED'));
        self::assertSame('captured', SquarePaymentsService::mapState('COMPLETED'));
        self::assertSame('cancelled', SquarePaymentsService::mapState('CANCELED'));
        self::assertNull(SquarePaymentsService::mapState('whatever'));
    }

    public function testGatewayAuthorizeIntentThenGuestPayAndActions(): void
    {
        $this->enableSquare();
        $admin = $this->token('admin');
        $this->configure($admin, ['capture_mode' => 'manual']);
        $this->seedOrder('ord-sq-6', 'SC-SQ-6', 'buyer@example.com', ['total' => 8000]);
        Database::table('payments')->insert([
            'id' => 'pay-sq-6', 'order_id' => 'ord-sq-6', 'provider' => 'square',
            'amount_minor' => 8000, 'currency' => 'USD', 'state' => 'pending',
            'provider_ref' => null, 'idempotency_key' => 'pay-idem-sq-6',
        ]);

        $extension = new SquareExtension();
        $auth = $extension->execute(
            new PaymentOperation('op-1', 'pay-sq-6', 'authorize', new Money(8000, 'USD'), 'op-idem-1'),
            ['order_id' => 'ord-sq-6', 'provider' => 'square']
        );
        self::assertSame('requires_action', $auth['state'], (string) json_encode($auth));
        self::assertSame('square_card', $auth['action']);
        self::assertSame('sandbox-sq0idb-app-5678', $auth['application_id']);

        // Shopper completes the intent through the guest-safe endpoint;
        // the intent row is reused, not duplicated.
        $paid = $this->call('POST', '/api/ext/siro/square-payments/public/payments', [
            'order_number' => 'SC-SQ-6', 'email' => 'buyer@example.com', 'source_id' => 'cnon:card-nonce-ok', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $paid['status'], $paid['raw']);
        self::assertIsArray($paid['json']);
        self::assertSame('authorized', $paid['json']['data']['state']);
        $rows = Database::table('ext_square_payments')->where('order_id', 'ord-sq-6')->get();
        self::assertCount(1, is_array($rows) ? $rows : iterator_to_array($rows));

        $capture = $extension->capture('pay-sq-6', []);
        self::assertSame('captured', $capture['state']);
        $refund = $extension->refund('pay-sq-6', 8000, []);
        self::assertSame('refunded', $refund['state']);
        $voidAfterRefund = $extension->cancel('pay-sq-6', []);
        self::assertSame('failed', $voidAfterRefund['state']);

        $unknown = $extension->execute(
            new PaymentOperation('op-2', 'pay-x', 'authorize', new Money(100, 'USD'), 'op-idem-2'),
            ['order_id' => 'ord-missing', 'provider' => 'square']
        );
        self::assertSame('failed', $unknown['state']);
        self::assertContains('authorize', $extension->capabilities());
        self::assertContains('void', $extension->capabilities());

        // Injected transport contract.
        $service = new SquarePaymentsService(static fn (string $action, array $payload): array => [
            'id' => 'custom-' . $action,
            'status' => 'COMPLETED',
        ]);
        $this->seedOrder('ord-sq-7', 'SC-SQ-7', 'buyer@example.com', ['total' => 8000]);
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $payment = $service->createGuestPayment($scope, 'SC-SQ-7', 'buyer@example.com', 'cnon:card-nonce-ok', 'US');
        self::assertSame('custom-create_payment', $payment['provider_ref']);
        self::assertSame('captured', $payment['state']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/SquarePayments';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'square-payments-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enableSquare();
        $admin = $this->token('admin');
        $this->configure($admin);
        self::assertSame(200, $this->call('GET', '/api/ext/siro/square-payments/admin/settings', [], $this->headers($admin))['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(SquareExtension::id());
        $this->remountRoutes();
        self::assertSame(404, $this->call('GET', '/api/ext/siro/square-payments/admin/settings', [], $this->headers($admin))['status']);
        self::assertSame(404, $this->call('GET', '/api/ext/siro/square-payments/public', [], $this->headers())['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(SquareExtension::id(), true);
        self::assertSame([], $this->tableNamesLike('ext_square%'));
    }
}
