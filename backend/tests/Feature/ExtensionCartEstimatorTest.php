<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\CartEstimator\CartEstimatorService;
use App\Extensions\Siro\CartEstimator\Extension as CartEstimatorExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Batch 3 C4 — Cart Estimator free package (siro/cart-estimator).
 * SPEC-cart-estimator §10.1 backend lane tests. Estimate-only: the coupon
 * half is CUT (G14) — testNoCouponParameterAnywhere enforces the cut.
 */
final class ExtensionCartEstimatorTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    private ?string $packedZip = null;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(CartEstimatorExtension::class);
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
        if ($this->packedZip !== null && is_file($this->packedZip)) {
            @unlink($this->packedZip);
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
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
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
        $email = 'ce-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'ce', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('ce-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableEstimator(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new CartEstimatorExtension())->manifest()));
        $service->enable(CartEstimatorExtension::id());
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

    /** @return array<string, mixed> */
    private function settingsBody(bool $enabled = true, string $country = 'VN', int $ttl = 300, bool $showTax = true): array
    {
        return [
            'enabled' => $enabled,
            'default_country' => $country,
            'cache_ttl_seconds' => $ttl,
            'show_tax_line' => $showTax,
        ];
    }

    public function testManifestAndMigrationDeclareScopedSettings(): void
    {
        self::assertContains(CartEstimatorExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new CartEstimatorExtension())->manifest();
        self::assertSame('siro/cart-estimator', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['cart-estimator:read', 'cart-estimator:manage'], $manifest['capabilities']);
        self::assertSame(['cart-estimator:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261129000041_create_ext_cart_estimator_settings.php', $manifest['migrations'][0]);
        self::assertSame(['cart'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('table', $manifest['admin']['panels'][0]['type']);
        self::assertSame('^0.3', CartEstimatorExtension::compatibleCommerce());
        self::assertSame('^1.0', CartEstimatorExtension::compatibleCore());
        self::assertSame(true, (new CartEstimatorExtension())->config()['enabled']);
        self::assertSame('VN', (new CartEstimatorExtension())->config()['default_country']);
        self::assertSame(300, (new CartEstimatorExtension())->config()['cache_ttl_seconds']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/CartEstimator/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/cart-estimator', $package['id'] ?? null);
        self::assertSame('module', $package['type'] ?? null);
        self::assertSame(['cart'], $package['slots']['storefront'] ?? null);
        self::assertSame('^0.3', $package['requires']['commerce'] ?? null);
        self::assertSame('^1.0', $package['requires']['core'] ?? null);
        self::assertSame('1.0.0', $package['version'] ?? null);
        self::assertSame('>=8.2', $package['runtime']['php'] ?? null);

        $this->enableEstimator();
        $statement = Database::connection()->query(
            'SELECT id, store_id, channel_id, enabled, default_country, cache_ttl_seconds, show_tax_line, created_at, updated_at FROM ext_cart_estimator_settings LIMIT 0'
        );
        self::assertNotFalse($statement);
        self::assertSame(9, $statement->columnCount());
    }

    public function testEnableSeedsDefaultsRow(): void
    {
        $this->enableEstimator();
        $service = new CartEstimatorService();
        $scope = new CommerceScope('default', 'web', 'en', 'VND');
        $row = $service->find($scope);
        self::assertNotNull($row);
        $settings = $service->settings($scope);
        self::assertTrue($settings['enabled']);
        self::assertSame('VN', $settings['default_country']);
        self::assertSame(300, $settings['cache_ttl_seconds']);
        self::assertTrue($settings['show_tax_line']);

        // Re-seed is a no-op: a merchant-changed row survives, no duplicate.
        $service->save($scope, ['enabled' => false, 'default_country' => 'US', 'cache_ttl_seconds' => 600, 'show_tax_line' => false]);
        $service->seedSettings($scope);
        $kept = $service->settings($scope);
        self::assertFalse($kept['enabled']);
        self::assertSame('US', $kept['default_country']);
        self::assertSame(600, $kept['cache_ttl_seconds']);
        $count = Database::connection()->query(
            "SELECT COUNT(*) FROM ext_cart_estimator_settings WHERE store_id = 'default' AND channel_id = 'web'"
        );
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableEstimator();
        $noAuth = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web']);
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertTrue($allowed['json']['data']['enabled']);
        self::assertSame('VN', $allowed['json']['data']['default_country']);
        self::assertSame(300, $allowed['json']['data']['cache_ttl_seconds']);
        self::assertTrue($allowed['json']['data']['show_tax_line']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
        // The panel names the two core endpoints and the estimate rule (§5.4).
        $note = $allowed['json']['data']['table']['rows'][0]['note'] ?? '';
        self::assertIsString($note);
        self::assertStringContainsString('/api/storefront/shipping-estimate', $note);
        self::assertStringContainsString('/api/carts/{id}/quote', $note);
    }

    public function testSettingsSaveAndGetAreScopedAndIdempotent(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $key = 'ce-save-' . bin2hex(random_bytes(6));
        $body = $this->settingsBody(false, 'US', 600, false);

        $first = $this->call('PUT', '/api/ext/siro/cart-estimator/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $first['status']);
        self::assertIsArray($first['json']);
        self::assertFalse($first['json']['data']['enabled']);
        self::assertSame('US', $first['json']['data']['default_country']);
        self::assertSame(600, $first['json']['data']['cache_ttl_seconds']);
        self::assertFalse($first['json']['data']['show_tax_line']);

        $replay = $this->call('PUT', '/api/ext/siro/cart-estimator/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $replay['status']);
        self::assertIsArray($replay['json']);
        self::assertSame($first['json']['data']['id'], $replay['json']['data']['id']);

        $same = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $same['status']);
        self::assertIsArray($same['json']);
        self::assertSame(600, $same['json']['data']['cache_ttl_seconds']);

        $otherStore = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $otherStore['status']);
        self::assertIsArray($otherStore['json']);
        self::assertTrue($otherStore['json']['data']['enabled']);
        self::assertSame('VN', $otherStore['json']['data']['default_country']);
        self::assertSame(300, $otherStore['json']['data']['cache_ttl_seconds']);
        self::assertTrue($otherStore['json']['data']['show_tax_line']);

        $otherChannel = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access'], 'default', 'mobile'));
        self::assertSame(200, $otherChannel['status']);
        self::assertIsArray($otherChannel['json']);
        self::assertTrue($otherChannel['json']['data']['enabled']);

        $public = $this->call('GET', '/api/ext/siro/cart-estimator/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['enabled']);
        self::assertSame('US', $public['json']['data']['default_country']);
        self::assertSame(600, $public['json']['data']['cache_ttl_seconds']);
        self::assertFalse($public['json']['data']['show_tax_line']);

        $publicOther = $this->call('GET', '/api/ext/siro/cart-estimator/public', [], [], ['store_id' => 'store-b', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $publicOther['status']);
        self::assertIsArray($publicOther['json']);
        self::assertTrue($publicOther['json']['data']['enabled']);
        self::assertSame('VN', $publicOther['json']['data']['default_country']);
        self::assertSame(300, $publicOther['json']['data']['cache_ttl_seconds']);
        self::assertTrue($publicOther['json']['data']['show_tax_line']);
    }

    public function testPublicReflectsDisabledBlocksAndServiceScope(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $body = $this->settingsBody(false, 'VN', 300, true);
        $saved = $this->call('PUT', '/api/ext/siro/cart-estimator/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $saved['status']);

        $public = $this->call('GET', '/api/ext/siro/cart-estimator/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['enabled']);

        $service = new CartEstimatorService();
        $scope = new CommerceScope('svc-store', 'svc-channel', 'en', 'USD');
        $row = $service->save($scope, [
            'enabled' => true,
            'default_country' => 'us',
            'cache_ttl_seconds' => '120',
            'show_tax_line' => '1',
        ]);
        self::assertTrue($row['enabled']);
        self::assertSame('US', $row['default_country']);
        self::assertSame(120, $row['cache_ttl_seconds']);
        self::assertSame('US', $service->publicSettings($scope)['default_country']);
        self::assertSame('VN', $service->publicSettings(new CommerceScope('other', 'svc-channel', 'en', 'USD'))['default_country']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $cases = [
            ['cache_ttl_seconds' => 0],
            ['cache_ttl_seconds' => 59],
            ['cache_ttl_seconds' => 3601],
            ['cache_ttl_seconds' => 'three'],
            ['cache_ttl_seconds' => null],
            ['default_country' => 'VNM'],
            ['default_country' => 'V'],
            ['default_country' => ''],
            ['default_country' => null],
            ['enabled' => 'yes'],
            ['enabled' => null],
            ['show_tax_line' => 'yes'],
            ['show_tax_line' => null],
        ];
        foreach ($cases as $override) {
            $body = array_merge($this->settingsBody(), $override);
            $response = $this->call('PUT', '/api/ext/siro/cart-estimator/admin/settings', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/cart-estimator/admin/settings', $this->settingsBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $service = new CartEstimatorService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $ok = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(CartEstimatorExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/cart-estimator/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(404, $publicGone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(CartEstimatorExtension::id(), true);
        $tables = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ext_cart_estimator_settings'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
        $orders = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='orders'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['orders'], $orders);
    }

    public function testUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $service = new CartEstimatorService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody(false, 'US', 600, false));

        $lifecycle = $this->service();
        $lifecycle->uninstall(CartEstimatorExtension::id(), false);
        $tables = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ext_cart_estimator_settings'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['ext_cart_estimator_settings'], $tables);

        $this->enableEstimator();
        $again = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertFalse($again['json']['data']['enabled']);
        self::assertSame('US', $again['json']['data']['default_country']);
        self::assertSame(600, $again['json']['data']['cache_ttl_seconds']);
        self::assertFalse($again['json']['data']['show_tax_line']);
    }

    public function testUpgradeKeepsSettingsAndEndsEnabled(): void
    {
        $this->enableEstimator();
        $service = new CartEstimatorService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody(false, 'US', 600, false));

        $manifest = (new CartEstimatorExtension())->manifest();
        $manifest['version'] = '1.0.1';
        $lifecycle = $this->service();
        $lifecycle->upgrade(ExtensionManifest::fromArray($manifest));

        $admin = $this->token('admin');
        $again = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertFalse($again['json']['data']['enabled']);
        self::assertSame('US', $again['json']['data']['default_country']);
        self::assertSame(600, $again['json']['data']['cache_ttl_seconds']);
    }

    public function testVersionMismatchBlocksInstall(): void
    {
        $manifest = (new CartEstimatorExtension())->manifest();
        $manifest['requires'] = ['core' => '^99.0', 'commerce' => '^0.1'];
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->install(ExtensionManifest::fromArray($manifest));
    }

    /**
     * The coupon half is CUT (G14): no PHP file in this package may build a
     * `coupon` query parameter or pass a coupon key anywhere. The docblock in
     * Extension.php names the cut in backticks, which this test deliberately
     * does not match — only the executable forms (`coupon=` and quoted
     * 'coupon' / "coupon" keys) are forbidden.
     */
    public function testNoCouponParameterAnywhere(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/CartEstimator';
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getPathname(), '.php')) {
                $files[] = $file->getPathname();
            }
        }
        self::assertNotSame([], $files);
        foreach ($files as $file) {
            $contents = file_get_contents($file);
            self::assertIsString($contents);
            self::assertStringNotContainsString('coupon=', $contents, 'Coupon query param must never be built: ' . $file);
            self::assertStringNotContainsString("'coupon'", $contents, 'Coupon key must never be passed: ' . $file);
            self::assertStringNotContainsString('"coupon"', $contents, 'Coupon key must never be passed: ' . $file);
        }
    }

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/CartEstimator';
        $installer = new ExtensionPackageInstaller($this->basePath());
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-cart-estimator-' . bin2hex(random_bytes(4)) . '.zip';
        $packed = $installer->pack($dir, $out);
        self::assertTrue($packed['ok'] ?? false, (string) json_encode($packed));
        $this->packedZip = is_string($packed['path'] ?? null) ? (string) $packed['path'] : null;
        self::assertNotNull($this->packedZip);
        $report = $installer->verify($this->packedZip);
        self::assertTrue($report['ok'] === true, implode('; ', $report['errors'] ?? []));
        $qit = (new ExtensionQualityGate($this->basePath()))->run($this->packedZip);
        self::assertTrue($qit['ok'], (string) json_encode($qit));
        $checks = array_column($qit['checks'], 'ok', 'name');
        foreach (['package', 'signature', 'store-scope', 'route-auth', 'secret-scan', 'php-lint'] as $name) {
            self::assertTrue($checks[$name] ?? false, $name . ' check must pass');
        }
    }
}
