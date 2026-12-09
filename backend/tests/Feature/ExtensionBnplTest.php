<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\Bnpl\BnplService;
use App\Extensions\Siro\Bnpl\Extension as BnplExtension;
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
 * siro/bnpl: scoped provider settings with masked/encrypted credentials,
 * eligibility, guest-safe sandbox sessions, signed webhooks, gateway
 * authorize/capture/refund/cancel, auth matrix, packaging and QIT-lite.
 */
final class ExtensionBnplTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private string|false $previousAppKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(BnplExtension::class);
        $this->previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=bnpl-test-app-key-0123456789abcdef');
        $_ENV['APP_KEY'] = 'bnpl-test-app-key-0123456789abcdef';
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
        $email = 'bnpl-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'bnpl', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'bnpl-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableBnpl(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new BnplExtension())->manifest()));
        $service->enable(BnplExtension::id());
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
    private function klarnaBody(): array
    {
        return [
            'provider' => 'klarna',
            'enabled' => true,
            'mode' => 'sandbox',
            'merchant_id' => 'K123456789',
            'api_key' => 'klarna-api-key-abcdef1234',
            'webhook_secret' => 'klarna-webhook-secret-9876',
            'min_amount_minor' => 3500,
            'max_amount_minor' => 100000,
            'installments' => 4,
            'countries' => ['US', 'DE'],
            'currencies' => ['USD', 'EUR'],
            'show_on_pdp' => true,
            'show_on_checkout' => true,
        ];
    }

    /** @param array<string, mixed> $json @return array<string, mixed> */
    private function providerRow(array $json, string $provider): array
    {
        foreach ($json['data']['providers'] ?? [] as $row) {
            if (($row['provider'] ?? null) === $provider) {
                return $row;
            }
        }
        self::fail('Provider row missing: ' . $provider);
    }

    public function testManifestAndMigrationDeclareScopedBnpl(): void
    {
        self::assertContains(BnplExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new BnplExtension())->manifest();
        self::assertSame('siro/bnpl', $manifest['id']);
        self::assertSame(['payment.provider', 'bnpl:read', 'bnpl:manage'], $manifest['capabilities']);
        self::assertSame(['bnpl:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261206131701_create_ext_bnpl.php', $manifest['migrations'][0]);
        self::assertSame(['checkout', 'pdp.below-atc'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame(
            ['bnpl_klarna', 'bnpl_afterpay', 'bnpl_affirm'],
            array_keys((new BnplExtension())->paymentGateways())
        );

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/Bnpl/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/bnpl', $package['id'] ?? null);
        self::assertSame(['checkout', 'pdp.below-atc'], $package['slots']['storefront'] ?? null);

        $this->enableBnpl();
        foreach (['ext_bnpl_settings', 'ext_bnpl_sessions', 'ext_bnpl_events'] as $table) {
            $statement = Database::connection()->query('SELECT store_id, channel_id FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableBnpl();
        $noAuth = $this->call('GET', '/api/ext/siro/bnpl/admin/settings', [], $this->headers());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/bnpl/admin/settings', [], $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $this->klarnaBody(), $this->headers($viewer))['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/bnpl/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertCount(3, $allowed['json']['data']['providers']);
        self::assertFalse($this->providerRow($allowed['json'], 'klarna')['enabled']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptCredentialsAndScope(): void
    {
        $this->enableBnpl();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $this->klarnaBody(), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
        self::assertIsArray($saved['json']);
        $klarna = $this->providerRow($saved['json'], 'klarna');
        self::assertTrue($klarna['enabled']);
        self::assertTrue($klarna['configured']);
        self::assertSame('••••6789', $klarna['merchant_id']);
        self::assertSame('••••1234', $klarna['api_key']);
        self::assertSame('••••9876', $klarna['webhook_secret']);
        self::assertStringNotContainsString('klarna-api-key', $saved['raw']);
        self::assertStringNotContainsString('klarna-webhook-secret', $saved['raw']);

        $row = Database::table('ext_bnpl_settings')->where('provider', 'klarna')->first();
        self::assertIsArray($row);
        self::assertStringNotContainsString('klarna-api-key', (string) $row['api_key_enc']);
        self::assertStringNotContainsString('klarna-webhook-secret', (string) $row['webhook_secret_enc']);

        // Masked round-trip keeps secrets; partial update keeps the rest.
        $replay = $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', [
            'provider' => 'klarna',
            'api_key' => '••••1234',
            'min_amount_minor' => 5000,
        ], $this->headers($admin));
        self::assertSame(200, $replay['status'], $replay['raw']);
        self::assertIsArray($replay['json']);
        self::assertSame('••••1234', $this->providerRow($replay['json'], 'klarna')['api_key']);
        self::assertSame(5000, $this->providerRow($replay['json'], 'klarna')['min_amount_minor']);
        self::assertSame(['US', 'DE'], $this->providerRow($replay['json'], 'klarna')['countries']);

        // Clearing a credential + live mode => not configured.
        $cleared = $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', [
            'provider' => 'klarna',
            'api_key' => '',
            'mode' => 'live',
        ], $this->headers($admin));
        self::assertIsArray($cleared['json']);
        self::assertFalse($this->providerRow($cleared['json'], 'klarna')['api_key_configured']);
        self::assertFalse($this->providerRow($cleared['json'], 'klarna')['configured']);

        // Scope isolation.
        $other = $this->call('GET', '/api/ext/siro/bnpl/admin/settings', [], $this->headers($admin, 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($this->providerRow($other['json'], 'klarna')['enabled']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableBnpl();
        $admin = $this->token('admin');
        $cases = [
            ['provider' => 'paypal'],
            ['provider' => 'klarna', 'mode' => 'production'],
            ['provider' => 'klarna', 'min_amount_minor' => -1],
            ['provider' => 'klarna', 'min_amount_minor' => 9000, 'max_amount_minor' => 100],
            ['provider' => 'klarna', 'installments' => 0],
            ['provider' => 'klarna', 'countries' => ['USA']],
            ['provider' => 'klarna', 'currencies' => ['US']],
            ['provider' => 'klarna', 'enabled' => 'maybe'],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body) . ' got ' . $response['raw']);
        }
    }

    public function testPublicPayloadAndEligibility(): void
    {
        $this->enableBnpl();
        $admin = $this->token('admin');

        $inactive = $this->call('GET', '/api/ext/siro/bnpl/public', [], $this->headers());
        self::assertIsArray($inactive['json']);
        self::assertSame([], $inactive['json']['data']['providers']);

        $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $this->klarnaBody(), $this->headers($admin));
        $public = $this->call('GET', '/api/ext/siro/bnpl/public', [], $this->headers());
        self::assertIsArray($public['json']);
        self::assertCount(1, $public['json']['data']['providers']);
        self::assertSame('klarna', $public['json']['data']['providers'][0]['provider']);
        self::assertStringNotContainsString('api_key', $public['raw']);
        self::assertStringNotContainsString('merchant_id', $public['raw']);

        $eligible = $this->call('POST', '/api/ext/siro/bnpl/public/eligibility', [
            'amount_minor' => 12000, 'currency' => 'USD', 'country' => 'US', 'provider' => 'klarna',
        ], $this->headers());
        self::assertSame(200, $eligible['status'], $eligible['raw']);
        self::assertIsArray($eligible['json']);
        $row = $eligible['json']['data']['providers'][0];
        self::assertTrue($row['eligible']);
        self::assertSame([], $row['reasons']);
        self::assertSame(3000, $row['installment_amount_minor']);

        $cases = [
            [['amount_minor' => 1000, 'currency' => 'USD', 'country' => 'US', 'provider' => 'klarna'], 'below_minimum'],
            [['amount_minor' => 200000, 'currency' => 'USD', 'country' => 'US', 'provider' => 'klarna'], 'above_maximum'],
            [['amount_minor' => 12000, 'currency' => 'VND', 'country' => 'US', 'provider' => 'klarna'], 'currency_not_supported'],
            [['amount_minor' => 12000, 'currency' => 'USD', 'country' => 'VN', 'provider' => 'klarna'], 'country_not_supported'],
            [['amount_minor' => 12000, 'currency' => 'USD', 'country' => 'US', 'provider' => 'affirm'], 'disabled'],
        ];
        foreach ($cases as [$body, $reason]) {
            $response = $this->call('POST', '/api/ext/siro/bnpl/public/eligibility', $body, $this->headers());
            self::assertIsArray($response['json']);
            $result = $response['json']['data']['providers'][0];
            self::assertFalse($result['eligible']);
            self::assertContains($reason, $result['reasons']);
        }

        $invalid = $this->call('POST', '/api/ext/siro/bnpl/public/eligibility', [
            'amount_minor' => 0, 'currency' => 'USD',
        ], $this->headers());
        self::assertSame(422, $invalid['status']);
    }

    public function testGuestSessionSandboxDeterministicAndIdempotent(): void
    {
        $this->enableBnpl();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $this->klarnaBody(), $this->headers($admin));
        $this->seedOrder('ord-bnpl-1', 'SC-BNPL-1', 'buyer@example.com');

        $wrong = $this->call('POST', '/api/ext/siro/bnpl/public/sessions', [
            'provider' => 'klarna', 'order_number' => 'SC-BNPL-1', 'email' => 'other@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertSame(422, $wrong['status']);
        self::assertStringContainsString('No order matches that number and email', $wrong['raw']);

        $created = $this->call('POST', '/api/ext/siro/bnpl/public/sessions', [
            'provider' => 'klarna', 'order_number' => 'SC-BNPL-1', 'email' => 'buyer@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        self::assertIsArray($created['json']);
        $session = $created['json']['data'];
        self::assertSame('pending', $session['state']);
        self::assertSame(12000, $session['amount_minor']);
        self::assertStringStartsWith('bnpl_klarna_', $session['provider_ref']);
        self::assertStringStartsWith('https://sandbox.klarna.example/checkout/', $session['redirect_url']);

        $replay = $this->call('POST', '/api/ext/siro/bnpl/public/sessions', [
            'provider' => 'klarna', 'order_number' => 'SC-BNPL-1', 'email' => 'buyer@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($replay['json']);
        self::assertSame($session['provider_ref'], $replay['json']['data']['provider_ref']);
        self::assertSame($session['id'], $replay['json']['data']['id']);

        $payment = Database::table('payments')->where('order_id', 'ord-bnpl-1')->first();
        self::assertIsArray($payment);
        self::assertSame('bnpl_klarna', $payment['provider']);
        self::assertSame('pending', $payment['state']);
        self::assertSame($session['provider_ref'], $payment['provider_ref']);

        // Fake transport determinism at the unit level too.
        $payload = ['idempotency_key' => 'k1', 'order_id' => 'o1', 'amount_minor' => 100, 'currency' => 'USD'];
        self::assertSame(
            BnplService::fakeTransport('klarna', 'create_session', $payload),
            BnplService::fakeTransport('klarna', 'create_session', $payload)
        );
    }

    public function testWebhookSignatureStateMappingAndReplay(): void
    {
        $this->enableBnpl();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $this->klarnaBody(), $this->headers($admin));
        $this->seedOrder('ord-bnpl-2', 'SC-BNPL-2', 'buyer@example.com');
        $created = $this->call('POST', '/api/ext/siro/bnpl/public/sessions', [
            'provider' => 'klarna', 'order_number' => 'SC-BNPL-2', 'email' => 'buyer@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($created['json']);
        $ref = $created['json']['data']['provider_ref'];

        $payload = ['event_id' => 'evt-bnpl-1', 'type' => 'paid', 'provider_ref' => $ref];
        $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $bad = $this->call('POST', '/api/ext/siro/bnpl/webhook/klarna', $payload, $this->headers() + [
            'X-Bnpl-Signature' => hash_hmac('sha256', $raw, 'wrong-secret'),
        ]);
        self::assertSame(401, $bad['status'], $bad['raw']);

        $signature = hash_hmac('sha256', $raw, 'klarna-webhook-secret-9876');
        $ok = $this->call('POST', '/api/ext/siro/bnpl/webhook/klarna', $payload, $this->headers() + [
            'X-Bnpl-Signature' => 'sha256=' . $signature,
        ]);
        self::assertSame(200, $ok['status'], $ok['raw']);
        self::assertIsArray($ok['json']);
        self::assertSame('captured', $ok['json']['data']['state']);
        self::assertFalse($ok['json']['data']['duplicate']);

        $payment = Database::table('payments')->where('order_id', 'ord-bnpl-2')->first();
        self::assertIsArray($payment);
        self::assertSame('captured', $payment['state']);
        self::assertSame(12000, (int) $payment['captured_amount_minor']);
        $order = Database::table('orders')->where('id', 'ord-bnpl-2')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);

        $replay = $this->call('POST', '/api/ext/siro/bnpl/webhook/klarna', $payload, $this->headers() + [
            'X-Bnpl-Signature' => $signature,
        ]);
        self::assertIsArray($replay['json']);
        self::assertTrue($replay['json']['data']['duplicate']);

        $unknown = ['event_id' => 'evt-bnpl-2', 'type' => 'paid', 'provider_ref' => 'bnpl_klarna_missing'];
        $unknownRaw = (string) json_encode($unknown, JSON_UNESCAPED_SLASHES);
        $missing = $this->call('POST', '/api/ext/siro/bnpl/webhook/klarna', $unknown, $this->headers() + [
            'X-Bnpl-Signature' => hash_hmac('sha256', $unknownRaw, 'klarna-webhook-secret-9876'),
        ]);
        self::assertSame(404, $missing['status']);

        self::assertTrue((new BnplExtension())->verifyWebhook($raw, ['x-bnpl-signature' => $signature]));
        self::assertFalse((new BnplExtension())->verifyWebhook($raw, ['x-bnpl-signature' => 'deadbeef']));
        self::assertSame('authorized', BnplService::mapState('approved'));
        self::assertSame('failed', BnplService::mapState('declined'));
        self::assertNull(BnplService::mapState('whatever'));
    }

    public function testGatewayAuthorizeCaptureRefundCancel(): void
    {
        $this->enableBnpl();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', array_merge($this->klarnaBody(), [
            'provider' => 'afterpay', 'currencies' => ['USD'], 'countries' => ['US'], 'min_amount_minor' => 0,
        ]), $this->headers($admin));
        $this->seedOrder('ord-bnpl-3', 'SC-BNPL-3', 'buyer@example.com', ['total' => 8000]);
        Database::table('payments')->insert([
            'id' => 'pay-bnpl-3', 'order_id' => 'ord-bnpl-3', 'provider' => 'bnpl_afterpay',
            'amount_minor' => 8000, 'currency' => 'USD', 'state' => 'pending',
            'provider_ref' => null, 'idempotency_key' => 'pay-idem-bnpl-3',
        ]);

        $extension = new BnplExtension();
        $auth = $extension->execute(
            new PaymentOperation('op-1', 'pay-bnpl-3', 'authorize', new Money(8000, 'USD'), 'op-idem-1'),
            ['order_id' => 'ord-bnpl-3', 'provider' => 'bnpl_afterpay']
        );
        self::assertSame('requires_action', $auth['state'], (string) json_encode($auth));
        self::assertStringStartsWith('https://sandbox.afterpay.example/checkout/', (string) $auth['redirect_url']);

        $capture = $extension->capture('pay-bnpl-3', []);
        self::assertSame('captured', $capture['state']);
        $order = Database::table('orders')->where('id', 'ord-bnpl-3')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);

        $refund = $extension->refund('pay-bnpl-3', 8000, []);
        self::assertSame('refunded', $refund['state']);
        $payment = Database::table('payments')->where('id', 'pay-bnpl-3')->first();
        self::assertIsArray($payment);
        self::assertSame('refunded', $payment['state']);

        $unknown = $extension->execute(
            new PaymentOperation('op-2', 'pay-x', 'authorize', new Money(100, 'USD'), 'op-idem-2'),
            ['order_id' => 'ord-bnpl-3', 'provider' => 'bnpl_nope']
        );
        self::assertSame('failed', $unknown['state']);
        self::assertContains('authorize', $extension->capabilities());

        // Injected transport contract.
        $service = new BnplService(static fn (string $provider, string $action, array $payload): array => [
            'provider_ref' => 'custom-' . $provider . '-' . $action,
            'redirect_url' => 'https://provider.test/' . $payload['order_id'],
            'state' => 'pending',
        ]);
        $this->seedOrder('ord-bnpl-4', 'SC-BNPL-4', 'buyer@example.com', ['total' => 8000]);
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $session = $service->createSession($scope, 'afterpay', 'SC-BNPL-4', 'buyer@example.com', 'US');
        self::assertSame('custom-afterpay-create_session', $session['provider_ref']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/Bnpl';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bnpl-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enableBnpl();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/bnpl/admin/settings', $this->klarnaBody(), $this->headers($admin));
        self::assertSame(200, $this->call('GET', '/api/ext/siro/bnpl/admin/settings', [], $this->headers($admin))['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(BnplExtension::id());
        $this->remountRoutes();
        self::assertSame(404, $this->call('GET', '/api/ext/siro/bnpl/admin/settings', [], $this->headers($admin))['status']);
        self::assertSame(404, $this->call('GET', '/api/ext/siro/bnpl/public', [], $this->headers())['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(BnplExtension::id(), true);
        $tables = $this->tableNamesLike('ext_bnpl%');
        self::assertSame([], $tables);
    }
}
