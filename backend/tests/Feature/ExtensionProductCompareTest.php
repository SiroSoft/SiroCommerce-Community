<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ProductCompare\Extension as ProductCompareExtension;
use App\Extensions\Siro\ProductCompare\ProductCompareService;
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

final class ExtensionProductCompareTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ProductCompareExtension::class);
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
        $email = 'product-compare-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'product-compare', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('product-compare-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableProductCompare(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ProductCompareExtension())->manifest()));
        $service->enable(ProductCompareExtension::id());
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
    private function settingsBody(bool $enabled = true, int $maxItems = 4, bool $highlightDifferences = true, bool $showOnCards = true): array
    {
        return [
            'enabled' => $enabled,
            'max_items' => $maxItems,
            'highlight_differences' => $highlightDifferences,
            'show_on_cards' => $showOnCards,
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
        self::assertContains(ProductCompareExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new ProductCompareExtension())->manifest();
        self::assertSame('siro/product-compare', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame('^0.3', $manifest['requires']['commerce']);
        self::assertSame('^1.0', $manifest['requires']['core']);
        self::assertSame(['product-compare:read', 'product-compare:manage'], $manifest['capabilities']);
        self::assertSame(['product-compare:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261129000003_create_ext_compare_settings.php', $manifest['migrations'][0]);
        self::assertSame(['footer', 'product-card.actions', 'pdp.below-atc'], $manifest['slots']['storefront']);
        self::assertSame('admin/stats', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('stats', $manifest['admin']['panels'][0]['type']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('table', $manifest['admin']['panels'][1]['type']);
        self::assertSame(true, (new ProductCompareExtension())->config()['default_enabled']);
        self::assertSame(4, (new ProductCompareExtension())->config()['default_max_items']);
        self::assertSame(true, (new ProductCompareExtension())->config()['default_highlight_differences']);
        self::assertSame(true, (new ProductCompareExtension())->config()['default_show_on_cards']);
        self::assertSame('^0.3', ProductCompareExtension::compatibleCommerce());

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/ProductCompare/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/product-compare', $package['id'] ?? null);
        self::assertSame('module', $package['type'] ?? null);
        self::assertSame(['footer', 'product-card.actions', 'pdp.below-atc'], $package['slots']['storefront'] ?? null);
        self::assertSame('^0.3', $package['requires']['commerce'] ?? null);

        $this->enableProductCompare();
        $statement = Database::connection()->query(
            'SELECT id, store_id, channel_id, enabled, max_items, highlight_differences, show_on_cards, created_at, updated_at FROM ext_compare_settings LIMIT 0'
        );
        self::assertNotFalse($statement);
        self::assertSame(9, $statement->columnCount());
        $statement->closeCursor();
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableProductCompare();
        $noAuth = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web']);
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertTrue($allowed['json']['data']['enabled']);
        self::assertSame(4, $allowed['json']['data']['max_items']);
        self::assertTrue($allowed['json']['data']['highlight_differences']);
        self::assertTrue($allowed['json']['data']['show_on_cards']);
        self::assertArrayHasKey('table', $allowed['json']['data']);

        $stats = $this->call('GET', '/api/ext/siro/product-compare/admin/stats', [], $this->headers($admin['access']));
        self::assertSame(200, $stats['status']);
        self::assertIsArray($stats['json']);
        self::assertIsArray($stats['json']['data']['stats'] ?? null);
        self::assertSame('Compare enabled', $stats['json']['data']['stats'][0]['label']);
        self::assertSame('Yes', $stats['json']['data']['stats'][0]['value']);
        $labels = array_column($stats['json']['data']['stats'], 'label');
        self::assertContains('Storage key', $labels);
        self::assertContains('Note', $labels);
        // Free overview must not invent usage numbers: no compares count.
        $flat = json_encode($stats['json']['data']['stats']);
        self::assertIsString($flat);
        self::assertStringNotContainsStringIgnoringCase('compares this', $flat);
        self::assertStringNotContainsStringIgnoringCase('most compared', $flat);
        self::assertStringNotContainsStringIgnoringCase('total compares', $flat);
    }

    public function testSettingsSaveAndGetAreScopedAndIdempotent(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $key = 'product-compare-save-' . bin2hex(random_bytes(6));
        $body = $this->settingsBody(true, 2, false, false);

        $first = $this->call('PUT', '/api/ext/siro/product-compare/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $first['status']);
        self::assertIsArray($first['json']);
        self::assertSame(2, $first['json']['data']['max_items']);
        self::assertFalse($first['json']['data']['highlight_differences']);
        self::assertFalse($first['json']['data']['show_on_cards']);
        self::assertTrue($first['json']['data']['enabled']);

        $replay = $this->call('PUT', '/api/ext/siro/product-compare/admin/settings', $body, $this->headers($admin['access'], 'default', 'web', $key));
        self::assertSame(200, $replay['status']);
        self::assertIsArray($replay['json']);
        self::assertSame($first['json']['data']['id'], $replay['json']['data']['id']);

        $same = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $same['status']);
        self::assertIsArray($same['json']);
        self::assertSame(2, $same['json']['data']['max_items']);

        $otherStore = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $otherStore['status']);
        self::assertIsArray($otherStore['json']);
        self::assertTrue($otherStore['json']['data']['enabled']);
        self::assertSame(4, $otherStore['json']['data']['max_items']);

        $otherChannel = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access'], 'default', 'mobile'));
        self::assertSame(200, $otherChannel['status']);
        self::assertIsArray($otherChannel['json']);
        self::assertTrue($otherChannel['json']['data']['enabled']);

        $public = $this->call('GET', '/api/ext/siro/product-compare/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['active']);
        self::assertSame(2, $public['json']['data']['max_items']);
        self::assertFalse($public['json']['data']['highlight_differences']);
        self::assertFalse($public['json']['data']['show_on_cards']);

        $publicOther = $this->call('GET', '/api/ext/siro/product-compare/public', [], [], ['store_id' => 'store-b', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $publicOther['status']);
        self::assertIsArray($publicOther['json']);
        self::assertTrue($publicOther['json']['data']['active']);
        self::assertSame(4, $publicOther['json']['data']['max_items']);
    }

    public function testPublicReflectsDisabledAndServiceScope(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $body = $this->settingsBody(false);
        $saved = $this->call('PUT', '/api/ext/siro/product-compare/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $saved['status']);

        $public = $this->call('GET', '/api/ext/siro/product-compare/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(200, $public['status'], json_encode($public['json']));
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['active']);

        $service = new ProductCompareService();
        $scope = new CommerceScope('svc-store', 'svc-channel', 'en', 'USD');
        $row = $service->save($scope, [
            'enabled' => '1',
            'max_items' => '3',
            'highlight_differences' => '0',
            'show_on_cards' => '1',
        ]);
        self::assertSame(3, $row['max_items']);
        self::assertFalse($row['highlight_differences']);
        self::assertTrue($row['show_on_cards']);
        self::assertTrue($row['enabled']);
        self::assertTrue($service->publicSettings($scope)['active']);
        self::assertSame(3, $service->publicSettings($scope)['max_items']);
        self::assertFalse($service->publicSettings($scope)['highlight_differences']);
        // A scope with no saved row falls back to defaults: enabled.
        self::assertTrue($service->publicSettings(new CommerceScope('other', 'svc-channel', 'en', 'USD'))['active']);
        self::assertSame(4, $service->publicSettings(new CommerceScope('other', 'svc-channel', 'en', 'USD'))['max_items']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $cases = [
            ['max_items' => 1],
            ['max_items' => 5],
            ['max_items' => 'NaN'],
            ['max_items' => 2.5],
            ['max_items' => null],
            ['highlight_differences' => 'yes'],
            ['highlight_differences' => null],
            ['show_on_cards' => 'yes'],
            ['show_on_cards' => null],
            ['enabled' => 'yes'],
            ['enabled' => null],
        ];
        foreach ($cases as $override) {
            $body = array_merge($this->settingsBody(), $override);
            $response = $this->call('PUT', '/api/ext/siro/product-compare/admin/settings', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/product-compare/admin/settings', $this->settingsBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $service = new ProductCompareService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $ok = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(ProductCompareExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/product-compare/public', [], [], ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        self::assertSame(404, $publicGone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        // PLATFORM-BUG-1 watch: uninstall-with-remove-data drops the settings
        // table after reads on the same connection; the service releases
        // statements via closeCursor() (C6 pattern) so no SQLITE_LOCKED
        // must occur here.
        $lifecycle->uninstall(ProductCompareExtension::id(), true);
        self::assertSame([], $this->tablesNamed('ext_compare_settings'));
        self::assertSame(['orders'], $this->tablesNamed('orders'));
    }

    public function testUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $service = new ProductCompareService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody(true, 2));

        $lifecycle = $this->service();
        $lifecycle->uninstall(ProductCompareExtension::id(), false);
        self::assertSame(['ext_compare_settings'], $this->tablesNamed('ext_compare_settings'));

        $this->enableProductCompare();
        $again = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertSame(2, $again['json']['data']['max_items']);
        self::assertTrue($again['json']['data']['enabled']);
    }

    public function testUpgradeKeepsSettingsAndEndsEnabled(): void
    {
        $this->enableProductCompare();
        $service = new ProductCompareService();
        $service->save(new CommerceScope('default', 'web', 'en', 'VND'), $this->settingsBody());

        $manifest = (new ProductCompareExtension())->manifest();
        $manifest['version'] = '1.0.1';
        $lifecycle = $this->service();
        $lifecycle->upgrade(ExtensionManifest::fromArray($manifest));

        $admin = $this->token('admin');
        $again = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertSame(4, $again['json']['data']['max_items']);
    }

    public function testVersionMismatchBlocksInstall(): void
    {
        $manifest = (new ProductCompareExtension())->manifest();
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
            (new ProductCompareExtension())->manifest(),
            ['slots' => ['storefront' => ['no-such-slot']]]
        ));
        $this->service()->install($manifest);
    }
}
