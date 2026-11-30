<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\RecentlyViewed\Extension as RecentlyViewedExtension;
use App\Extensions\Siro\RecentlyViewed\RecentlyViewedService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

final class ExtensionRecentlyViewedTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(RecentlyViewedExtension::class);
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
        $email = 'recently-viewed-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'recently-viewed', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('recently-viewed-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableRecentlyViewed(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new RecentlyViewedExtension())->manifest()));
        $service->enable(RecentlyViewedExtension::id());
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
    private function settingsBody(bool $active = true, int $maxItems = 4, string $placementScope = 'non_product'): array
    {
        return [
            'active' => $active,
            'max_items' => $maxItems,
            'placement_scope' => $placementScope,
        ];
    }

    /** @return list<string> */
    private function tablesNamed(string $name): array
    {
        $statement = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='" . $name . "'");
        self::assertNotFalse($statement);
        /** @var list<string> $names */
        $names = $statement->fetchAll(\PDO::FETCH_COLUMN);
        $statement->closeCursor();
        return $names;
    }

    public function testManifestAndMigrationDeclareScopedSettings(): void
    {
        self::assertContains(RecentlyViewedExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new RecentlyViewedExtension())->manifest();
        self::assertSame('siro/recently-viewed', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame('^0.3', $manifest['requires']['commerce']);
        self::assertSame('^1.0', $manifest['requires']['core']);
        self::assertSame(['recently-viewed:read', 'recently-viewed:manage'], $manifest['capabilities']);
        self::assertSame(['recently-viewed:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261127000021_create_ext_recently_viewed_settings.php', $manifest['migrations'][0]);
        self::assertSame(['footer'], $manifest['slots']['storefront']);
        self::assertSame('admin/stats', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('stats', $manifest['admin']['panels'][0]['type']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('table', $manifest['admin']['panels'][1]['type']);
        self::assertSame(false, (new RecentlyViewedExtension())->config()['default_active']);
        self::assertSame(8, (new RecentlyViewedExtension())->config()['default_max_items']);
        self::assertSame('non_product', (new RecentlyViewedExtension())->config()['default_placement_scope']);
        self::assertSame('^0.3', RecentlyViewedExtension::compatibleCommerce());

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/RecentlyViewed/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/recently-viewed', $package['id'] ?? null);
        self::assertSame('module', $package['type'] ?? null);
        self::assertSame(['footer'], $package['slots']['storefront'] ?? null);
        self::assertSame('^0.3', $package['requires']['commerce'] ?? null);

        $this->enableRecentlyViewed();
        $statement = Database::connection()->query(
            'SELECT id, store_id, channel_id, active, max_items, placement_scope, created_at, updated_at FROM ext_recently_viewed_settings LIMIT 0'
        );
        self::assertNotFalse($statement);
        self::assertSame(8, $statement->columnCount());
        $statement->closeCursor();
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableRecentlyViewed();
        $noAuth = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web']);
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['active']);
        self::assertSame(8, $allowed['json']['data']['max_items']);
        self::assertSame('non_product', $allowed['json']['data']['placement_scope']);
        self::assertArrayHasKey('table', $allowed['json']['data']);

        $stats = $this->call('GET', '/api/ext/siro/recently-viewed/admin/stats', [], $this->headers($admin['access']));
        self::assertSame(200, $stats['status']);
        self::assertIsArray($stats['json']);
        self::assertIsArray($stats['json']['data']['stats'] ?? null);
        self::assertSame('Strip active', $stats['json']['data']['stats'][0]['label']);
        self::assertSame('No', $stats['json']['data']['stats'][0]['value']);
        $labels = array_column($stats['json']['data']['stats'], 'label');
        self::assertContains('Storage key', $labels);
        self::assertContains('Retention', $labels);
        self::assertContains('Note', $labels);
    }

    public function testSettingsSaveAndGetAreScopedAndIdempotent(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $key = 'recently-viewed-save-' . bin2hex(random_bytes(6));
        $body = $this->settingsBody();

        $first = $this->call('PUT', '/api/ext/siro/recently-viewed/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $first['status']);
        self::assertIsArray($first['json']);
        self::assertSame(4, $first['json']['data']['max_items']);
        self::assertSame('non_product', $first['json']['data']['placement_scope']);
        self::assertTrue($first['json']['data']['active']);

        $replay = $this->call('PUT', '/api/ext/siro/recently-viewed/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $replay['status']);
        self::assertIsArray($replay['json']);
        self::assertSame($first['json']['data']['id'], $replay['json']['data']['id']);

        $same = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $same['status']);
        self::assertIsArray($same['json']);
        self::assertSame(4, $same['json']['data']['max_items']);

        $otherStore = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $otherStore['status']);
        self::assertIsArray($otherStore['json']);
        self::assertFalse($otherStore['json']['data']['active']);
        self::assertSame(8, $otherStore['json']['data']['max_items']);

        $otherChannel = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access'], 'default', 'mobile'));
        self::assertSame(200, $otherChannel['status']);
        self::assertIsArray($otherChannel['json']);
        self::assertFalse($otherChannel['json']['data']['active']);

        $public = $this->call('GET', '/api/ext/siro/recently-viewed/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['active']);
        self::assertSame(4, $public['json']['data']['max_items']);
        self::assertSame('non_product', $public['json']['data']['placement_scope']);

        $publicOther = $this->call('GET', '/api/ext/siro/recently-viewed/public', [], [], ['store_id' => 'store-b', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $publicOther['status']);
        self::assertIsArray($publicOther['json']);
        self::assertFalse($publicOther['json']['data']['active']);
        self::assertSame(8, $publicOther['json']['data']['max_items']);
    }

    public function testPublicReflectsInactiveStripAndServiceScope(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $body = $this->settingsBody(false);
        $saved = $this->call('PUT', '/api/ext/siro/recently-viewed/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $saved['status']);

        $public = $this->call('GET', '/api/ext/siro/recently-viewed/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['active']);

        $service = new RecentlyViewedService();
        $scope = new CommerceScope('svc-store', 'svc-channel', 'en', 'USD');
        $row = $service->save($scope, [
            'active' => '1',
            'max_items' => '6',
            'placement_scope' => 'all',
        ]);
        self::assertSame(6, $row['max_items']);
        self::assertSame('all', $row['placement_scope']);
        self::assertTrue($row['active']);
        self::assertTrue($service->publicSettings($scope)['active']);
        self::assertSame(6, $service->publicSettings($scope)['max_items']);
        self::assertSame('all', $service->publicSettings($scope)['placement_scope']);
        self::assertFalse($service->publicSettings(new CommerceScope('other', 'svc-channel', 'en', 'USD'))['active']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $cases = [
            ['max_items' => 0],
            ['max_items' => 9],
            ['max_items' => 'NaN'],
            ['max_items' => 1.5],
            ['max_items' => null],
            ['placement_scope' => 'everywhere'],
            ['placement_scope' => null],
            ['active' => 'yes'],
            ['active' => null],
        ];
        foreach ($cases as $override) {
            $body = array_merge($this->settingsBody(), $override);
            $response = $this->call('PUT', '/api/ext/siro/recently-viewed/admin/settings', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/recently-viewed/admin/settings', $this->settingsBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPresentClampsOutOfRangeMaxItemsWrittenDirectly(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $now = date('Y-m-d H:i:s');
        // A row written directly (seed, migration, manual DB edit) bypasses
        // normalize(), so present() must clamp on read: 99 and 0 both fall
        // back to the default 8 in the admin AND public payloads.
        Database::table('ext_recently_viewed_settings')->insert([
            'id' => 'rv-clamp-1', 'store_id' => 'default', 'channel_id' => 'web',
            'active' => 1, 'max_items' => 99, 'placement_scope' => 'non_product',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $service = new RecentlyViewedService();
        $scope = new CommerceScope('default', 'web', 'en', 'VND');
        self::assertSame(8, $service->settings($scope)['max_items']);
        self::assertSame(8, $service->publicSettings($scope)['max_items']);
        $adminSettings = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $adminSettings['status']);
        self::assertSame(8, $adminSettings['json']['data']['max_items']);

        Database::table('ext_recently_viewed_settings')->where('id', 'rv-clamp-1')->update(['max_items' => 0]);
        self::assertSame(8, $service->settings($scope)['max_items']);
        self::assertSame(8, $service->publicSettings($scope)['max_items']);

        // In-range values still pass through untouched.
        Database::table('ext_recently_viewed_settings')->where('id', 'rv-clamp-1')->update(['max_items' => 3]);
        self::assertSame(3, $service->settings($scope)['max_items']);
        self::assertSame(3, $service->publicSettings($scope)['max_items']);
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $service = new RecentlyViewedService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $ok = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(RecentlyViewedExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/recently-viewed/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(404, $publicGone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        // PLATFORM-BUG-1 watch: uninstall-with-remove-data drops the settings
        // table after reads on the same connection; the service releases
        // statements via closeCursor() (C6 pattern) so no SQLITE_LOCKED
        // must occur here.
        $lifecycle->uninstall(RecentlyViewedExtension::id(), true);
        self::assertSame([], $this->tablesNamed('ext_recently_viewed_settings'));
        self::assertSame(['orders'], $this->tablesNamed('orders'));
    }

    public function testUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableRecentlyViewed();
        $admin = $this->token('admin');
        $service = new RecentlyViewedService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $lifecycle = $this->service();
        $lifecycle->uninstall(RecentlyViewedExtension::id(), false);
        self::assertSame(['ext_recently_viewed_settings'], $this->tablesNamed('ext_recently_viewed_settings'));

        $this->enableRecentlyViewed();
        $again = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertSame(4, $again['json']['data']['max_items']);
        self::assertTrue($again['json']['data']['active']);
    }

    public function testUpgradeKeepsSettingsAndEndsEnabled(): void
    {
        $this->enableRecentlyViewed();
        $service = new RecentlyViewedService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $manifest = (new RecentlyViewedExtension())->manifest();
        $manifest['version'] = '1.0.1';
        $lifecycle = $this->service();
        $lifecycle->upgrade(ExtensionManifest::fromArray($manifest));

        $admin = $this->token('admin');
        $again = $this->call('GET', '/api/ext/siro/recently-viewed/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertSame(4, $again['json']['data']['max_items']);
    }

    public function testVersionMismatchBlocksInstall(): void
    {
        $manifest = (new RecentlyViewedExtension())->manifest();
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

    public function testUnknownSlotManifestIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $manifest = ExtensionManifest::fromArray(array_merge(
            (new RecentlyViewedExtension())->manifest(),
            ['slots' => ['storefront' => ['no-such-slot']]]
        ));
        $this->service()->install($manifest);
    }
}
