<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\WalletCheckout\Extension as WalletExtension;
use App\Extensions\Siro\WalletCheckout\WalletCheckoutService;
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
 * siro/wallet-checkout: scoped Apple Pay / Google Pay settings with masked
 * secrets, eligibility (incl. Apple Pay domain verification), guest-safe
 * sandbox PaymentIntents, confirm, domain-association serving, signed
 * Stripe webhooks, gateway operations, packaging and QIT-lite.
 */
final class ExtensionWalletCheckoutTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    /** @var array<string, string|false> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(WalletExtension::class);
        foreach (['APP_KEY', 'STRIPE_PUBLISHABLE_KEY', 'STRIPE_SECRET_KEY', 'PAYMENT_STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET'] as $key) {
            $this->previousEnv[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
        putenv('APP_KEY=wallet-test-app-key-0123456789abcdef');
        $_ENV['APP_KEY'] = 'wallet-test-app-key-0123456789abcdef';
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
        foreach ($this->previousEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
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
        $email = 'wallet-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'wallet', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'wallet-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableWallet(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new WalletExtension())->manifest()));
        $service->enable(WalletExtension::id());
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
            'subtotal_minor' => $opts['total'] ?? 15000,
            'grand_total_minor' => $opts['total'] ?? 15000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, mixed> */
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'apple_pay_enabled' => true,
            'google_pay_enabled' => true,
            'mode' => 'sandbox',
            'publishable_key' => 'pk_test_1234567890abcdef',
            'secret_key' => 'sk_test_walletsecret1234',
            'webhook_secret' => 'whsec_walletwebhook9876',
            'merchant_name' => 'Siro Store',
            'merchant_country' => 'US',
            'min_amount_minor' => 100,
            'max_amount_minor' => 500000,
            'countries' => ['US', 'DE'],
            'currencies' => ['USD', 'EUR'],
            'apple_pay_domain' => 'https://shop.example.com/checkout',
            'domain_association_content' => 'apple-developer-merchantid-domain-association-content',
            'show_on_checkout' => true,
        ];
    }

    public function testManifestAndMigrationDeclareScopedWalletCheckout(): void
    {
        self::assertContains(WalletExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new WalletExtension())->manifest();
        self::assertSame('siro/wallet-checkout', $manifest['id']);
        self::assertSame(['payment.provider', 'wallet-checkout:read', 'wallet-checkout:manage'], $manifest['capabilities']);
        self::assertSame(['wallet-checkout:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261206131702_create_ext_wallet_checkout.php', $manifest['migrations'][0]);
        self::assertSame(['checkout'], $manifest['slots']['storefront']);
        self::assertSame(['wallet_stripe'], array_keys((new WalletExtension())->paymentGateways()));

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/WalletCheckout/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/wallet-checkout', $package['id'] ?? null);
        self::assertSame(['checkout'], $package['slots']['storefront'] ?? null);

        $this->enableWallet();
        foreach (['ext_wallet_settings', 'ext_wallet_sessions', 'ext_wallet_events'] as $table) {
            $statement = Database::connection()->query('SELECT store_id, channel_id FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableWallet();
        self::assertSame(401, $this->call('GET', '/api/ext/siro/wallet-checkout/admin/settings', [], $this->headers())['status']);
        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/wallet-checkout/admin/settings', [], $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($viewer))['status']);
        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/wallet-checkout/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptSecretsAndScope(): void
    {
        $this->enableWallet();
        $admin = $this->token('admin');
        $saved = $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
        self::assertIsArray($saved['json']);
        $data = $saved['json']['data'];
        self::assertTrue($data['enabled']);
        self::assertTrue($data['configured']);
        self::assertSame('pk_test_1234567890abcdef', $data['publishable_key']);
        self::assertSame('••••1234', $data['secret_key']);
        self::assertSame('••••9876', $data['webhook_secret']);
        self::assertSame('shop.example.com', $data['apple_pay_domain']);
        self::assertTrue($data['domain_verified']);
        self::assertStringNotContainsString('sk_test_walletsecret', $saved['raw']);
        self::assertStringNotContainsString('whsec_walletwebhook', $saved['raw']);

        $row = Database::table('ext_wallet_settings')->first();
        self::assertIsArray($row);
        self::assertStringNotContainsString('sk_test_walletsecret', (string) $row['secret_key_enc']);

        // Masked round-trip keeps the secret.
        $replay = $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', [
            'secret_key' => '••••1234', 'merchant_name' => 'Siro Store 2',
        ], $this->headers($admin));
        self::assertIsArray($replay['json']);
        self::assertSame('••••1234', $replay['json']['data']['secret_key']);
        self::assertSame('Siro Store 2', $replay['json']['data']['merchant_name']);

        $other = $this->call('GET', '/api/ext/siro/wallet-checkout/admin/settings', [], $this->headers($admin, 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableWallet();
        $admin = $this->token('admin');
        $cases = [
            ['mode' => 'production'],
            ['publishable_key' => 'sk_test_notapublishable'],
            ['merchant_country' => 'USA'],
            ['apple_pay_domain' => 'not a domain'],
            ['min_amount_minor' => 9000, 'max_amount_minor' => 100],
            ['currencies' => ['US']],
            ['enabled' => 'maybe'],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body) . ' got ' . $response['raw']);
        }
    }

    public function testPublicPayloadEligibilityAndDomainAssociation(): void
    {
        $this->enableWallet();
        $admin = $this->token('admin');

        $missing = $this->call('GET', '/api/ext/siro/wallet-checkout/public/domain-association', [], $this->headers());
        self::assertSame(404, $missing['status']);

        $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($admin));
        $public = $this->call('GET', '/api/ext/siro/wallet-checkout/public', [], $this->headers());
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['enabled']);
        self::assertTrue($public['json']['data']['apple_pay_enabled']);
        self::assertSame('pk_test_1234567890abcdef', $public['json']['data']['publishable_key']);
        self::assertStringNotContainsString('secret_key', $public['raw']);

        $association = $this->call('GET', '/api/ext/siro/wallet-checkout/public/domain-association', [], $this->headers());
        self::assertSame(200, $association['status']);
        self::assertSame('apple-developer-merchantid-domain-association-content', $association['raw']);

        $eligible = $this->call('POST', '/api/ext/siro/wallet-checkout/public/eligibility', [
            'amount_minor' => 15000, 'currency' => 'USD', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($eligible['json']);
        self::assertCount(2, $eligible['json']['data']['wallets']);
        foreach ($eligible['json']['data']['wallets'] as $wallet) {
            self::assertTrue($wallet['eligible'], (string) json_encode($wallet));
        }

        $cases = [
            [['amount_minor' => 50, 'currency' => 'USD', 'country' => 'US', 'wallet' => 'apple_pay'], 'below_minimum'],
            [['amount_minor' => 15000, 'currency' => 'VND', 'country' => 'US', 'wallet' => 'google_pay'], 'currency_not_supported'],
            [['amount_minor' => 15000, 'currency' => 'USD', 'country' => 'VN', 'wallet' => 'apple_pay'], 'country_not_supported'],
        ];
        foreach ($cases as [$body, $reason]) {
            $response = $this->call('POST', '/api/ext/siro/wallet-checkout/public/eligibility', $body, $this->headers());
            self::assertIsArray($response['json']);
            self::assertContains($reason, $response['json']['data']['wallets'][0]['reasons']);
        }

        // Live Apple Pay without domain association => domain_not_verified.
        $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', [
            'mode' => 'live', 'domain_association_content' => '',
        ], $this->headers($admin));
        $live = $this->call('POST', '/api/ext/siro/wallet-checkout/public/eligibility', [
            'amount_minor' => 15000, 'currency' => 'USD', 'country' => 'US', 'wallet' => 'apple_pay',
        ], $this->headers());
        self::assertIsArray($live['json']);
        self::assertContains('domain_not_verified', $live['json']['data']['wallets'][0]['reasons']);
        $google = $this->call('POST', '/api/ext/siro/wallet-checkout/public/eligibility', [
            'amount_minor' => 15000, 'currency' => 'USD', 'country' => 'US', 'wallet' => 'google_pay',
        ], $this->headers());
        self::assertIsArray($google['json']);
        self::assertTrue($google['json']['data']['wallets'][0]['eligible']);
    }

    public function testGuestSessionConfirmSandboxFlow(): void
    {
        $this->enableWallet();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-wallet-1', 'SC-WALLET-1', 'buyer@example.com');

        $wrong = $this->call('POST', '/api/ext/siro/wallet-checkout/public/sessions', [
            'wallet' => 'apple_pay', 'order_number' => 'SC-WALLET-1', 'email' => 'other@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertSame(422, $wrong['status']);

        $created = $this->call('POST', '/api/ext/siro/wallet-checkout/public/sessions', [
            'wallet' => 'apple_pay', 'order_number' => 'SC-WALLET-1', 'email' => 'buyer@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        self::assertIsArray($created['json']);
        $session = $created['json']['data'];
        self::assertStringStartsWith('pi_fake_', $session['provider_ref']);
        self::assertStringStartsWith($session['provider_ref'] . '_secret_', $session['client_secret']);
        self::assertSame('pk_test_1234567890abcdef', $session['publishable_key']);
        self::assertSame(15000, $session['amount_minor']);

        $replay = $this->call('POST', '/api/ext/siro/wallet-checkout/public/sessions', [
            'wallet' => 'apple_pay', 'order_number' => 'SC-WALLET-1', 'email' => 'buyer@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($replay['json']);
        self::assertSame($session['provider_ref'], $replay['json']['data']['provider_ref']);
        self::assertSame($session['client_secret'], $replay['json']['data']['client_secret']);

        $payment = Database::table('payments')->where('order_id', 'ord-wallet-1')->first();
        self::assertIsArray($payment);
        self::assertSame('wallet_stripe', $payment['provider']);

        $confirmed = $this->call('POST', '/api/ext/siro/wallet-checkout/public/confirm', [
            'order_number' => 'SC-WALLET-1', 'email' => 'buyer@example.com',
        ], $this->headers());
        self::assertSame(200, $confirmed['status'], $confirmed['raw']);
        self::assertIsArray($confirmed['json']);
        self::assertSame('captured', $confirmed['json']['data']['state']);
        $order = Database::table('orders')->where('id', 'ord-wallet-1')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);

        $payload = ['idempotency_key' => 'k1', 'order_id' => 'o1', 'amount_minor' => 100, 'currency' => 'USD'];
        self::assertSame(
            WalletCheckoutService::fakeTransport('create_intent', $payload),
            WalletCheckoutService::fakeTransport('create_intent', $payload)
        );
    }

    public function testStripeWebhookSignatureStateMappingAndReplay(): void
    {
        $this->enableWallet();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-wallet-2', 'SC-WALLET-2', 'buyer@example.com');
        $created = $this->call('POST', '/api/ext/siro/wallet-checkout/public/sessions', [
            'wallet' => 'google_pay', 'order_number' => 'SC-WALLET-2', 'email' => 'buyer@example.com', 'country' => 'US',
        ], $this->headers());
        self::assertIsArray($created['json']);
        $ref = $created['json']['data']['provider_ref'];

        $payload = [
            'id' => 'evt_wallet_1',
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => $ref, 'status' => 'succeeded']],
        ];
        $raw = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $sign = static fn (int $t, string $secret): string => 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $raw, $secret);

        $bad = $this->call('POST', '/api/ext/siro/wallet-checkout/webhook', $payload, $this->headers() + [
            'Stripe-Signature' => $sign($timestamp, 'wrong-secret'),
        ]);
        self::assertSame(401, $bad['status'], $bad['raw']);

        $stale = $this->call('POST', '/api/ext/siro/wallet-checkout/webhook', $payload, $this->headers() + [
            'Stripe-Signature' => $sign($timestamp - 3600, 'whsec_walletwebhook9876'),
        ]);
        self::assertSame(401, $stale['status']);

        $ok = $this->call('POST', '/api/ext/siro/wallet-checkout/webhook', $payload, $this->headers() + [
            'Stripe-Signature' => $sign($timestamp, 'whsec_walletwebhook9876'),
        ]);
        self::assertSame(200, $ok['status'], $ok['raw']);
        self::assertIsArray($ok['json']);
        self::assertSame('captured', $ok['json']['data']['state']);
        self::assertFalse($ok['json']['data']['duplicate']);
        $order = Database::table('orders')->where('id', 'ord-wallet-2')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);

        $replay = $this->call('POST', '/api/ext/siro/wallet-checkout/webhook', $payload, $this->headers() + [
            'Stripe-Signature' => $sign(time(), 'whsec_walletwebhook9876'),
        ]);
        self::assertIsArray($replay['json']);
        self::assertTrue($replay['json']['data']['duplicate']);

        self::assertTrue((new WalletExtension())->verifyWebhook($raw, [
            'stripe-signature' => $sign(time(), 'whsec_walletwebhook9876'),
        ]));
        self::assertSame('authorized', WalletCheckoutService::mapState('requires_capture'));
        self::assertSame('cancelled', WalletCheckoutService::mapState('canceled'));
    }

    public function testGatewayAuthorizeCaptureRefundCancel(): void
    {
        $this->enableWallet();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-wallet-3', 'SC-WALLET-3', 'buyer@example.com', ['total' => 9000]);
        Database::table('payments')->insert([
            'id' => 'pay-wallet-3', 'order_id' => 'ord-wallet-3', 'provider' => 'wallet_stripe',
            'amount_minor' => 9000, 'currency' => 'USD', 'state' => 'pending',
            'provider_ref' => null, 'idempotency_key' => 'pay-idem-wallet-3',
        ]);

        $extension = new WalletExtension();
        $auth = $extension->execute(
            new PaymentOperation('op-1', 'pay-wallet-3', 'authorize', new Money(9000, 'USD'), 'op-idem-1'),
            ['order_id' => 'ord-wallet-3', 'provider' => 'wallet_stripe']
        );
        self::assertSame('requires_action', $auth['state'], (string) json_encode($auth));
        self::assertStringStartsWith('pi_fake_', (string) $auth['provider_ref']);
        self::assertNotSame('', (string) $auth['client_secret']);

        self::assertSame('captured', $extension->capture('pay-wallet-3', [])['state']);
        self::assertSame('refunded', $extension->refund('pay-wallet-3', 9000, [])['state']);
        self::assertContains('webhook', $extension->capabilities());

        // Injected transport contract.
        $this->seedOrder('ord-wallet-4', 'SC-WALLET-4', 'buyer@example.com', ['total' => 9000]);
        $service = new WalletCheckoutService(static fn (string $action, array $payload): array => [
            'id' => 'pi_custom_' . $action,
            'client_secret' => 'pi_custom_secret',
            'status' => 'requires_payment_method',
        ]);
        $session = $service->createSession(new CommerceScope('default', 'web', 'en', 'USD'), 'google_pay', 'SC-WALLET-4', 'buyer@example.com', 'US');
        self::assertSame('pi_custom_create_intent', $session['provider_ref']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/WalletCheckout';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wallet-checkout-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enableWallet();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/wallet-checkout/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $this->call('GET', '/api/ext/siro/wallet-checkout/admin/settings', [], $this->headers($admin))['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(WalletExtension::id());
        $this->remountRoutes();
        self::assertSame(404, $this->call('GET', '/api/ext/siro/wallet-checkout/admin/settings', [], $this->headers($admin))['status']);
        self::assertSame(404, $this->call('GET', '/api/ext/siro/wallet-checkout/public', [], $this->headers())['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(WalletExtension::id(), true);
        $tables = $this->tableNamesLike('ext_wallet%');
        self::assertSame([], $tables);
    }
}
