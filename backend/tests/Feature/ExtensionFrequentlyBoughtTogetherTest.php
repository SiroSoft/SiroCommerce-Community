<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FrequentlyBoughtTogether\Extension as FrequentlyBoughtTogetherExtension;
use App\Extensions\Siro\FrequentlyBoughtTogether\FrequentlyBoughtTogetherService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Smart\Application\SmartAggregator;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

final class ExtensionFrequentlyBoughtTogetherTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(FrequentlyBoughtTogetherExtension::class);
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
        $email = 'fbt-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'fbt', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('fbt-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableFbt(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new FrequentlyBoughtTogetherExtension())->manifest()));
        $service->enable(FrequentlyBoughtTogetherExtension::id());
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
    private function settingsBody(bool $pdp = true, bool $cart = true, int $maxItems = 4): array
    {
        return [
            'pdp_enabled' => $pdp,
            'cart_enabled' => $cart,
            'max_items' => $maxItems,
        ];
    }

    public function testManifestAndMigrationDeclareScopedSettings(): void
    {
        self::assertContains(FrequentlyBoughtTogetherExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new FrequentlyBoughtTogetherExtension())->manifest();
        self::assertSame('siro/frequently-bought-together', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['fbt:read', 'fbt:manage'], $manifest['capabilities']);
        self::assertSame(['fbt:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261127000011_create_ext_fbt_settings.php', $manifest['migrations'][0]);
        self::assertSame(['cart'], $manifest['slots']['storefront']);
        self::assertSame('admin/stats', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('stats', $manifest['admin']['panels'][0]['type']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('table', $manifest['admin']['panels'][1]['type']);
        self::assertSame('^0.3', FrequentlyBoughtTogetherExtension::compatibleCommerce());
        self::assertSame('^1.0', FrequentlyBoughtTogetherExtension::compatibleCore());
        self::assertSame(true, (new FrequentlyBoughtTogetherExtension())->config()['default_pdp_enabled']);
        self::assertSame(4, (new FrequentlyBoughtTogetherExtension())->config()['default_max_items']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/FrequentlyBoughtTogether/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/frequently-bought-together', $package['id'] ?? null);
        self::assertSame('module', $package['type'] ?? null);
        self::assertSame(['cart'], $package['slots']['storefront'] ?? null);
        self::assertSame('^0.3', $package['requires']['commerce'] ?? null);
        self::assertSame('^1.0', $package['requires']['core'] ?? null);
        self::assertSame('1.0.0', $package['version'] ?? null);

        $this->enableFbt();
        $statement = Database::connection()->query(
            'SELECT id, store_id, channel_id, pdp_enabled, cart_enabled, max_items, cart_fallback, created_at, updated_at FROM ext_fbt_settings LIMIT 0'
        );
        self::assertNotFalse($statement);
        self::assertSame(9, $statement->columnCount());
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableFbt();
        $noAuth = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web']);
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertTrue($allowed['json']['data']['pdp_enabled']);
        self::assertTrue($allowed['json']['data']['cart_enabled']);
        self::assertSame(4, $allowed['json']['data']['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $allowed['json']['data']);
        self::assertArrayHasKey('table', $allowed['json']['data']);

        $stats = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/stats', [], $this->headers($admin['access']));
        self::assertSame(200, $stats['status']);
        self::assertIsArray($stats['json']);
        self::assertIsArray($stats['json']['data']['stats'] ?? null);
        self::assertSame('PDP block', $stats['json']['data']['stats'][0]['label']);
        self::assertSame('On', $stats['json']['data']['stats'][0]['value']);
    }

    public function testStatsPanelIsSettingsSummaryOnly(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $stats = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/stats', [], $this->headers($admin['access']));
        self::assertSame(200, $stats['status']);
        // RV-07: no affinity row-count / computed_at stats — the payload must
        // not mention the core affinity tables at all.
        $encoded = json_encode($stats['json']);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('smart_affinities', $encoded);
        self::assertStringNotContainsString('computed_at', $encoded);
        $labels = array_column($stats['json']['data']['stats'], 'label');
        self::assertContains('PDP block', $labels);
        self::assertContains('Cart block', $labels);
        self::assertContains('Max items', $labels);
        self::assertNotContains('Cart fallback', $labels, 'The removed setting must not appear in the stats panel');
    }

    public function testPluginBackendCodeNeverReadsCoreAffinityTables(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/FrequentlyBoughtTogether';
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
            self::assertStringNotContainsString('smart_affinities', $contents, 'Plugin code must not read core affinity tables: ' . $file);
        }
    }

    public function testSettingsSaveAndGetAreScopedAndIdempotent(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $key = 'fbt-save-' . bin2hex(random_bytes(6));
        $body = $this->settingsBody(true, false, 2);

        $first = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $first['status']);
        self::assertIsArray($first['json']);
        self::assertTrue($first['json']['data']['pdp_enabled']);
        self::assertFalse($first['json']['data']['cart_enabled']);
        self::assertSame(2, $first['json']['data']['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $first['json']['data']);

        $replay = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $replay['status']);
        self::assertIsArray($replay['json']);
        self::assertSame($first['json']['data']['id'], $replay['json']['data']['id']);

        $same = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $same['status']);
        self::assertIsArray($same['json']);
        self::assertSame(2, $same['json']['data']['max_items']);

        $otherStore = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $otherStore['status']);
        self::assertIsArray($otherStore['json']);
        self::assertTrue($otherStore['json']['data']['pdp_enabled']);
        self::assertSame(4, $otherStore['json']['data']['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $otherStore['json']['data']);

        $otherChannel = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access'], 'default', 'mobile'));
        self::assertSame(200, $otherChannel['status']);
        self::assertIsArray($otherChannel['json']);
        self::assertTrue($otherChannel['json']['data']['cart_enabled']);

        $public = $this->call('GET', '/api/ext/siro/frequently-bought-together/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['pdp_enabled']);
        self::assertFalse($public['json']['data']['cart_enabled']);
        self::assertSame(2, $public['json']['data']['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $public['json']['data']);

        $publicOther = $this->call('GET', '/api/ext/siro/frequently-bought-together/public', [], [], ['store_id' => 'store-b', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $publicOther['status']);
        self::assertIsArray($publicOther['json']);
        self::assertTrue($publicOther['json']['data']['pdp_enabled']);
        self::assertTrue($publicOther['json']['data']['cart_enabled']);
        self::assertSame(4, $publicOther['json']['data']['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $publicOther['json']['data']);
    }

    public function testPublicReflectsDisabledBlocksAndServiceScope(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $body = $this->settingsBody(false, false, 1);
        $saved = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $saved['status']);

        $public = $this->call('GET', '/api/ext/siro/frequently-bought-together/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['pdp_enabled']);
        self::assertFalse($public['json']['data']['cart_enabled']);
        self::assertSame(1, $public['json']['data']['max_items']);

        $service = new FrequentlyBoughtTogetherService();
        $scope = new CommerceScope('svc-store', 'svc-channel', 'en', 'USD');
        $row = $service->save($scope, [
            'pdp_enabled' => true,
            'cart_enabled' => '1',
            'max_items' => '3',
        ]);
        self::assertTrue($row['pdp_enabled']);
        self::assertSame(3, $row['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $service->publicSettings($scope));
        self::assertSame(4, $service->publicSettings(new CommerceScope('other', 'svc-channel', 'en', 'USD'))['max_items']);
    }

    public function testRemovedCartFallbackIsIgnored(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $service = new FrequentlyBoughtTogetherService();
        $scope = new CommerceScope('default', 'web', 'en', 'VND');
        // A stale value left in the retained column by an older install
        // is ignored: no payload exposes the key anymore.
        $now = date('Y-m-d H:i:s');
        Database::table('ext_fbt_settings')->insert([
            'id' => 'fbt-stale-1', 'store_id' => 'default', 'channel_id' => 'web',
            'pdp_enabled' => 1, 'cart_enabled' => 1, 'max_items' => 4,
            'cart_fallback' => 'bestsellers', 'created_at' => $now, 'updated_at' => $now,
        ]);
        self::assertArrayNotHasKey('cart_fallback', $service->settings($scope));
        self::assertArrayNotHasKey('cart_fallback', $service->publicSettings($scope));
        // An old client still sending the key gets 200; the key is
        // dropped, not honoured, not an error.
        $stale = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', array_merge($this->settingsBody(), ['cart_fallback' => 'bestsellers']), $this->headers($admin['access']));
        self::assertSame(200, $stale['status'], (string) json_encode($stale['json']));
        self::assertArrayNotHasKey('cart_fallback', $stale['json']['data']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $cases = [
            ['max_items' => 0],
            ['max_items' => 5],
            ['max_items' => 'three'],
            ['max_items' => 2.5],
            ['max_items' => null],
            ['pdp_enabled' => 'yes'],
            ['pdp_enabled' => null],
            ['cart_enabled' => 'yes'],
            ['cart_enabled' => null],
        ];
        foreach ($cases as $override) {
            $body = array_merge($this->settingsBody(), $override);
            $response = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', $this->settingsBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $service = new FrequentlyBoughtTogetherService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $ok = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(FrequentlyBoughtTogetherExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/frequently-bought-together/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(404, $publicGone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(FrequentlyBoughtTogetherExtension::id(), true);
        $tables = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ext_fbt_settings'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
        $orders = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='orders'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['orders'], $orders);
    }

    public function testUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $service = new FrequentlyBoughtTogetherService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody(true, false, 2));

        $lifecycle = $this->service();
        $lifecycle->uninstall(FrequentlyBoughtTogetherExtension::id(), false);
        $tables = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ext_fbt_settings'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['ext_fbt_settings'], $tables);

        $this->enableFbt();
        $again = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertFalse($again['json']['data']['cart_enabled']);
        self::assertSame(2, $again['json']['data']['max_items']);
        self::assertArrayNotHasKey('cart_fallback', $again['json']['data']);
    }

    public function testUpgradeKeepsSettingsAndEndsEnabled(): void
    {
        $this->enableFbt();
        $service = new FrequentlyBoughtTogetherService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody(true, false, 2));

        $manifest = (new FrequentlyBoughtTogetherExtension())->manifest();
        $manifest['version'] = '1.0.1';
        $lifecycle = $this->service();
        $lifecycle->upgrade(ExtensionManifest::fromArray($manifest));

        $admin = $this->token('admin');
        $again = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertFalse($again['json']['data']['cart_enabled']);
        self::assertSame(2, $again['json']['data']['max_items']);
    }

    public function testVersionMismatchBlocksInstall(): void
    {
        $manifest = (new FrequentlyBoughtTogetherExtension())->manifest();
        $manifest['requires'] = ['core' => '^99.0', 'commerce' => '^0.1'];
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->install(ExtensionManifest::fromArray($manifest));
    }

    public function testExtensionScopeHelperRejectsForeignRows(): void
    {
        [$where, $params] = ExtensionScope::where(['store_id' => 'store-a', 'channel_id' => 'web']);
        self::assertSame('store_id = ? AND channel_id = ?', $where);
        self::assertSame(['store-a', 'web'], $params);

        $scope = new CommerceScope('store-a', 'web', 'en', 'VND');
        ExtensionScope::assertScoped(['store_id' => 'store-a', 'channel_id' => 'web'], $scope);

        $this->expectException(CommerceScopeException::class);
        ExtensionScope::assertScoped(['store_id' => 'store-b', 'channel_id' => 'web'], $scope);
    }

    public function testAffinitiesEndpointServesRolledUpPairs(): void
    {
        $pdo = Database::connection();
        $pdo->exec("INSERT INTO products (id, name, slug, status, publish_state, approval_status, store_id, channel_id, currency) VALUES ('p-a', 'A', 'a', 'active', 'published', 'approved', 'default', 'web', 'VND'), ('p-b', 'B', 'b', 'active', 'published', 'approved', 'default', 'web', 'VND')");
        $pdo->exec("INSERT INTO product_variants (id, product_id, sku, price_minor, currency, status) VALUES ('v-a', 'p-a', 'A', 100, 'VND', 'active'), ('v-b', 'p-b', 'B', 200, 'VND', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort) VALUES ('im-a', 'p-a', '/a.jpg', 'A', 0), ('im-b', 'p-b', '/b.jpg', 'B', 0)");
        $pdo->exec("INSERT INTO orders (id, number, currency, subtotal_minor, grand_total_minor, state, idempotency_key) VALUES ('o-1', 'T-1', 'VND', 300, 300, 'paid', 't-1'), ('o-2', 'T-2', 'VND', 300, 300, 'paid', 't-2')");
        $pdo->exec("INSERT INTO order_lines (id, order_id, variant_id, sku, name, qty, unit_price_minor) VALUES ('l1', 'o-1', 'v-a', 'A', 'A', 1, 100), ('l2', 'o-1', 'v-b', 'B', 'B', 1, 200), ('l3', 'o-2', 'v-a', 'A', 'A', 1, 100), ('l4', 'o-2', 'v-b', 'B', 'B', 1, 200)");
        self::assertSame(1, (new SmartAggregator())->aggregateAffinities());

        $res = $this->call('GET', '/api/products/v-a/affinities');
        self::assertSame(200, $res['status']);
        self::assertSame('v-b', $res['json']['data'][0]['variant_id']);
        self::assertSame(2, $res['json']['data'][0]['orders']);
        self::assertSame(2, $res['json']['data'][0]['score']);
        self::assertSame('B', $res['json']['data'][0]['name']);
        self::assertSame('b', $res['json']['data'][0]['slug']);
        self::assertSame(200, $res['json']['data'][0]['price_minor']);

        // A product id yields nothing — the affinities key is the variant id.
        $byProduct = $this->call('GET', '/api/products/p-a/affinities');
        self::assertSame(200, $byProduct['status']);
        self::assertSame([], $byProduct['json']['data']);

        // Cold start yields an empty list, not an error.
        $cold = $this->call('GET', '/api/products/v-zzz/affinities');
        self::assertSame(200, $cold['status']);
        self::assertSame([], $cold['json']['data']);
    }
}
