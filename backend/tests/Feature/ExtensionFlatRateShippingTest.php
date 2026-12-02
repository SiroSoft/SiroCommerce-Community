<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FlatRateShipping\Extension as FlatRateShippingExtension;
use App\Extensions\Siro\FlatRateShipping\FlatRateSettingsService;
use App\Models\ProductVariant;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Launch\Application\ProviderStatusService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Container;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

final class ExtensionFlatRateShippingTest extends TestCase
{
    private Router $router;
    /** @var array<string, array{real: string|false, env: mixed}> */
    private array $envSnapshots = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Loads Extension.php, which requires the self-contained src/ classes.
        class_exists(FlatRateShippingExtension::class);
        ExtensionRegistry::reset();
        Container::setInstance(null);
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->envSnapshots as $key => $snapshot) {
            $snapshot['real'] === false ? putenv($key) : putenv($key . '=' . $snapshot['real']);
            if ($snapshot['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $snapshot['env'];
            }
        }
        $this->envSnapshots = [];
        ExtensionRegistry::reset();
        parent::tearDown();
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array{status: int, json: mixed} */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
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

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'flat-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'flat', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', ?string $idempotencyKey = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('flat-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableFlatRate(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(\App\Modules\Extension\Domain\ExtensionManifest::fromArray((new FlatRateShippingExtension())->manifest()));
        $service->enable(FlatRateShippingExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @param array<string, string> $values */
    private function env(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->envSnapshots)) {
                $this->envSnapshots[$key] = ['real' => getenv($key), 'env' => $_ENV[$key] ?? null];
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    private function seedVariant(string $id, int $priceMinor, int $weightG = 500): void
    {
        ProductVariant::create([
            'id' => $id,
            'product_id' => 'p-' . $id,
            'sku' => 'SKU-' . $id,
            'price_minor' => $priceMinor,
            'weight_g' => $weightG,
            'currency' => 'VND',
            'status' => 'active',
        ]);
    }

    public function testManifestAndDiscoveryDeclareFlatRate(): void
    {
        self::assertContains(FlatRateShippingExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new FlatRateShippingExtension())->manifest();
        self::assertSame('siro/flat-rate-shipping', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['shipping.provider'], $manifest['capabilities']);
        self::assertSame(['flat-rate:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261130000001_create_ext_flat_rate_settings.php', $manifest['migrations'][0]);
        self::assertSame(['routes.php'], $manifest['routes']);
        self::assertSame(30000, $manifest['config']['flat_minor']);
        self::assertSame(500000, $manifest['config']['free_over_minor']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
    }

    public function testGetRatesUsesBuiltInDefaults(): void
    {
        $provider = new FlatRateShippingExtension();
        self::assertSame('flat-std', $provider->getRates(['subtotal_minor' => 100000], [])[0]['id']);
        self::assertSame(30000, $provider->getRates(['subtotal_minor' => 100000], [])[0]['amount_minor']);
        self::assertSame('flat-free', $provider->getRates(['subtotal_minor' => 500000], [])[0]['id']);
        self::assertSame(0, $provider->getRates(['subtotal_minor' => 500000], [])[0]['amount_minor']);
        self::assertSame(0, $provider->getRates(['subtotal_minor' => 9999999], [])[0]['amount_minor']);
    }

    public function testGetRatesHonorsContextOverridesAndNeverFreeWhenThresholdIsZero(): void
    {
        $provider = new FlatRateShippingExtension();
        $ctx = ['flat_minor' => 45000, 'free_over_minor' => 700000];
        self::assertSame(45000, $provider->getRates(['subtotal_minor' => 100000], $ctx)[0]['amount_minor']);
        self::assertSame(0, $provider->getRates(['subtotal_minor' => 700000], $ctx)[0]['amount_minor']);

        // free_over_minor = 0 means "never free", even above any subtotal.
        $neverFree = ['flat_minor' => 10000, 'free_over_minor' => 0];
        self::assertSame(10000, $provider->getRates(['subtotal_minor' => 9999999], $neverFree)[0]['amount_minor']);
        self::assertSame('flat-std', $provider->getRates(['subtotal_minor' => 9999999], $neverFree)[0]['id']);
    }

    public function testCarrierLifecycleMethodsAreHonestlyUnsupported(): void
    {
        $provider = new FlatRateShippingExtension();
        foreach ([
            fn () => $provider->createShipment([], []),
            fn () => $provider->cancelShipment('flat-abc', []),
            fn () => $provider->track('flat-abc', []),
            fn () => $provider->createReturnLabel([], []),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a not-supported RuntimeException');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('not supported', $exception->getMessage());
            }
        }
    }

    public function testSettingsRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableFlatRate();
        $noAuth = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web']);
        self::assertSame(401, $noAuth['status']);
        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertSame(30000, $allowed['json']['data']['flat_minor']);
        self::assertSame(500000, $allowed['json']['data']['free_over_minor']);
    }

    public function testSaveSettingsAffectRatesWithinScopeOnly(): void
    {
        $this->enableFlatRate();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/flat-rate-shipping/admin/settings', ['flat_minor' => 45000, 'free_over_minor' => 700000], $this->headers($admin['access']));
        self::assertSame(200, $saved['status']);
        self::assertIsArray($saved['json']);
        self::assertSame(45000, $saved['json']['data']['flat_minor']);
        self::assertSame(700000, $saved['json']['data']['free_over_minor']);

        $settings = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(45000, $settings['json']['data']['flat_minor']);

        $public = $this->call('GET', '/api/ext/siro/flat-rate-shipping/public', [], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND']);
        self::assertSame(200, $public['status']);
        self::assertSame(45000, $public['json']['data']['flat_minor']);
        self::assertSame(700000, $public['json']['data']['free_over_minor']);

        $provider = new FlatRateShippingExtension();
        $scope = ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND'];
        self::assertSame(45000, $provider->getRates(['subtotal_minor' => 100000], ['scope' => $scope])[0]['amount_minor']);
        self::assertSame(0, $provider->getRates(['subtotal_minor' => 700000], ['scope' => $scope])[0]['amount_minor']);

        // Another store still sees the built-in defaults.
        $otherScope = ['store_id' => 'store-b', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND'];
        self::assertSame(30000, $provider->getRates(['subtotal_minor' => 100000], ['scope' => $otherScope])[0]['amount_minor']);
        self::assertSame(0, $provider->getRates(['subtotal_minor' => 500000], ['scope' => $otherScope])[0]['amount_minor']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableFlatRate();
        $admin = $this->token('admin');
        foreach ([
            ['flat_minor' => -1, 'free_over_minor' => 500000],
            ['flat_minor' => 30000, 'free_over_minor' => -1],
            ['free_over_minor' => 500000],
            ['flat_minor' => 30000],
        ] as $body) {
            $response = $this->call('PUT', '/api/ext/siro/flat-rate-shipping/admin/settings', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }
    }

    public function testSecondSaveOverwritesInsteadOfReturningStaleWinnerRow(): void
    {
        // M3: the loser of a concurrent insert race must retry as an UPDATE
        // with its own values (last-write-wins), never silently return the
        // winner's row. The retry delegates to the same update path a
        // second save takes, so this pins that contract: the caller's
        // values win, the row id is unchanged, and there is still exactly
        // one row for the scope.
        $this->enableFlatRate();
        $scope = new CommerceScope('default', 'web', 'en', 'VND');
        $service = new FlatRateSettingsService();

        $first = $service->save($scope, ['flat_minor' => 45000, 'free_over_minor' => 700000]);
        self::assertSame(45000, $first['flat_minor']);

        $second = $service->save($scope, ['flat_minor' => 12000, 'free_over_minor' => 100000]);
        self::assertSame(12000, $second['flat_minor']);
        self::assertSame(100000, $second['free_over_minor']);
        self::assertSame($first['id'], $second['id']);
        $rows = \Siro\Core\Database::select('SELECT * FROM ext_flat_rate_settings WHERE store_id = ? AND channel_id = ?', ['default', 'web']);
        self::assertCount(1, $rows);
        self::assertSame(12000, (int) ($rows[0]['flat_minor'] ?? 0));
    }

    public function testFindSurfacesReadErrorInsteadOfSilentDefault(): void
    {
        // M3: a read error (here: the table is gone) must throw, not
        // silently fall back to the 30000/500000 defaults.
        $this->enableFlatRate();
        $scope = new CommerceScope('default', 'web', 'en', 'VND');
        $service = new FlatRateSettingsService();
        \Siro\Core\Database::connection()->exec('DROP TABLE ext_flat_rate_settings');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be read');
        $service->settings($scope);
    }

    public function testDefaultsAreSingleSourcedFromManifestConfig(): void
    {
        // L6: 30000/500000 are explicit configured defaults, defined once
        // in the manifest config — the service must not restate the
        // literals.
        self::assertSame(FlatRateShippingExtension::configDefaults()['flat_minor'], FlatRateSettingsService::DEFAULT_FLAT_MINOR);
        self::assertSame(FlatRateShippingExtension::configDefaults()['free_over_minor'], FlatRateSettingsService::DEFAULT_FREE_OVER_MINOR);
        self::assertSame(30000, FlatRateSettingsService::DEFAULT_FLAT_MINOR);
        self::assertSame(500000, FlatRateSettingsService::DEFAULT_FREE_OVER_MINOR);
    }

    public function testEstimateUsesFlatProviderWhenSelected(): void
    {
        $this->enableFlatRate();
        $this->env([
            'SHIPPING_PROVIDER' => 'flat',
            'SHIPPING_DEFAULT_WEIGHT_G' => '300',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
            'SHIPPING_ETA_MIN_DAYS' => '2',
            'SHIPPING_ETA_MAX_DAYS' => '4',
        ]);
        $this->seedVariant('v-flat-std', 15000);
        $scope = ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];

        $result = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'v-flat-std',
            'destination' => ['country' => 'VN', 'region' => 'HN', 'postal_code' => '100000'],
        ], $scope);
        self::assertSame(200, $result['status']);
        $data = $result['json']['data'];
        // Flat is a configured estimate, not a live carrier rate: it must
        // not claim 'live'. The checkout quote honors the same flat rate
        // (H1), so quote and estimate agree on the amount shown.
        self::assertTrue($data['estimated']);
        self::assertSame('flat', $data['provider']);
        self::assertSame('estimated', $data['disclaimer']);
        self::assertNull($data['fallback_reason']);
        self::assertSame(500000, $data['free_shipping_threshold_minor']);
        self::assertCount(1, $data['methods']);
        self::assertSame('flat-std', $data['methods'][0]['code']);
        self::assertSame(30000, $data['methods'][0]['amount_minor']);
        self::assertSame('VND', $data['methods'][0]['currency']);

        // Subtotal at the threshold ships free.
        $this->seedVariant('v-flat-free', 600000);
        $free = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'v-flat-free',
            'destination' => ['country' => 'VN', 'region' => 'HN', 'postal_code' => '100000'],
        ], $scope);
        self::assertSame(200, $free['status']);
        self::assertSame('flat', $free['json']['data']['provider']);
        self::assertSame('flat-free', $free['json']['data']['methods'][0]['code']);
        self::assertSame(0, $free['json']['data']['methods'][0]['amount_minor']);
    }

    public function testEstimateFallsBackToNativeWhenFlatProviderIsNotEnabled(): void
    {
        $this->env([
            'SHIPPING_PROVIDER' => 'flat',
            'SHIPPING_DEFAULT_WEIGHT_G' => '300',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
            'SHIPPING_FLAT_RATE_MINOR' => '30000',
            'SHIPPING_EXPRESS_RATE_MINOR' => '60000',
            'SHIPPING_ETA_MIN_DAYS' => '2',
            'SHIPPING_ETA_MAX_DAYS' => '4',
            'SHIPPING_INTL_MULTIPLIER' => '3',
            'SHIPPING_FREE_OVER_MINOR' => '1500000',
        ]);
        $this->seedVariant('v-flat-off', 15000);

        $result = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'v-flat-off',
            'destination' => ['country' => 'VN', 'region' => 'HN'],
        ], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND']);
        self::assertSame(200, $result['status']);
        $data = $result['json']['data'];
        self::assertTrue($data['estimated']);
        self::assertSame('native', $data['provider']);
        self::assertSame('provider_unavailable', $data['fallback_reason']);
        self::assertSame(['standard', 'express'], array_column($data['methods'], 'code'));
    }

    public function testFlatProviderReportsConfiguredOnlyWhenEnabled(): void
    {
        // No credentials are needed, but the extension must actually be
        // enabled: otherwise the launch checklist would report a provider the
        // estimate service falls back from with provider_unavailable.
        self::assertFalse((new ProviderStatusService())->shippingConfigured('flat'));
        $this->enableFlatRate();
        self::assertTrue((new ProviderStatusService())->shippingConfigured('flat'));
        self::assertTrue((new ProviderStatusService())->shippingConfigured('native'));
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableFlatRate();
        $admin = $this->token('admin');
        $scope = new CommerceScope('default', 'web', 'en', 'VND');
        (new FlatRateSettingsService())->save($scope, ['flat_minor' => 45000, 'free_over_minor' => 700000]);

        $ok = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(FlatRateShippingExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        self::assertNull(ExtensionRegistry::extension('siro/flat-rate-shipping'));
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(FlatRateShippingExtension::id(), true);
        $tables = \Siro\Core\Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ext_flat_rate_settings'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
    }
}
