<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AnalyticsPixels\AnalyticsPixelsService;
use App\Extensions\Siro\AnalyticsPixels\Extension as AnalyticsPixelsExtension;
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
 * siro/analytics-pixels: scoped settings, identifier validation, public
 * storefront payload, auth matrix, scope isolation, packaging and QIT-lite.
 */
final class ExtensionAnalyticsPixelsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AnalyticsPixelsExtension::class);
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
        $email = 'pixels-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'pixels', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'X-Currency' => 'USD',
            'Idempotency-Key' => $idempotencyKey ?? ('pixels-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
        ];
    }

    private function enableAnalyticsPixels(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AnalyticsPixelsExtension())->manifest()));
        $service->enable(AnalyticsPixelsExtension::id());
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
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'ga4_measurement_id' => 'G-ABC123XYZ0',
            'meta_pixel_id' => '123456789012345',
            'tiktok_pixel_id' => 'C9A1B2C3D4E5F6G7H8I9',
            'pinterest_tag_id' => '2612345678901',
            'consent_required' => true,
        ];
    }

    public function testManifestAndMigrationDeclareScopedAnalyticsPixels(): void
    {
        self::assertContains(AnalyticsPixelsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new AnalyticsPixelsExtension())->manifest();
        self::assertSame('siro/analytics-pixels', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['analytics-pixels:read', 'analytics-pixels:manage'], $manifest['capabilities']);
        self::assertSame(['analytics-pixels:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261206000002_create_ext_analytics_pixels.php', $manifest['migrations'][0]);
        self::assertContains('footer', $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('analytics-pixels:manage', $manifest['admin']['panels'][0]['permission']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/AnalyticsPixels/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/analytics-pixels', $package['id'] ?? null);
        self::assertSame('module', $package['type'] ?? null);
        self::assertSame(['footer'], $package['slots']['storefront'] ?? null);

        $this->enableAnalyticsPixels();
        $statement = Database::connection()->query(
            'SELECT id, store_id, channel_id, enabled, ga4_measurement_id, meta_pixel_id, '
            . 'tiktok_pixel_id, pinterest_tag_id, consent_required, created_at, updated_at '
            . 'FROM ext_analytics_pixels LIMIT 0'
        );
        self::assertNotFalse($statement);
        self::assertSame(11, $statement->columnCount());
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableAnalyticsPixels();

        $noAuth = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $writeDenied = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $this->settingsBody(), $this->headers($viewer['access']));
        self::assertSame(403, $writeDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertTrue($allowed['json']['data']['consent_required']);
        self::assertSame('', $allowed['json']['data']['ga4_measurement_id']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsSaveGetIsIdempotentAndScoped(): void
    {
        $this->enableAnalyticsPixels();
        $admin = $this->token('admin');
        $body = $this->settingsBody();

        $first = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        self::assertIsArray($first['json']);
        self::assertTrue($first['json']['data']['enabled']);
        self::assertSame('G-ABC123XYZ0', $first['json']['data']['ga4_measurement_id']);
        self::assertSame('123456789012345', $first['json']['data']['meta_pixel_id']);
        self::assertSame('C9A1B2C3D4E5F6G7H8I9', $first['json']['data']['tiktok_pixel_id']);
        self::assertSame('2612345678901', $first['json']['data']['pinterest_tag_id']);
        self::assertTrue($first['json']['data']['consent_required']);

        $replay = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $replay['status']);
        self::assertIsArray($replay['json']);
        self::assertSame($first['json']['data']['id'], $replay['json']['data']['id']);

        // Partial update keeps the other channels and can clear one channel.
        $partial = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', [
            'tiktok_pixel_id' => '',
            'consent_required' => false,
        ], $this->headers($admin['access']));
        self::assertSame(200, $partial['status']);
        self::assertIsArray($partial['json']);
        self::assertSame('', $partial['json']['data']['tiktok_pixel_id']);
        self::assertSame('G-ABC123XYZ0', $partial['json']['data']['ga4_measurement_id']);
        self::assertFalse($partial['json']['data']['consent_required']);

        $otherStore = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $otherStore['status']);
        self::assertIsArray($otherStore['json']);
        self::assertFalse($otherStore['json']['data']['enabled']);
        self::assertSame('', $otherStore['json']['data']['meta_pixel_id']);

        $otherChannel = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($admin['access'], 'default', 'mobile'));
        self::assertSame(200, $otherChannel['status']);
        self::assertIsArray($otherChannel['json']);
        self::assertFalse($otherChannel['json']['data']['enabled']);

        $otherSave = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', [
            'enabled' => true,
            'ga4_measurement_id' => 'G-STOREB1234',
        ], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $otherSave['status']);

        $original = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($admin['access']));
        self::assertIsArray($original['json']);
        self::assertSame('G-ABC123XYZ0', $original['json']['data']['ga4_measurement_id']);
    }

    public function testPublicPayloadActiveDisabledAndScoped(): void
    {
        $this->enableAnalyticsPixels();
        $admin = $this->token('admin');

        $inactive = $this->call('GET', '/api/ext/siro/analytics-pixels/public', [], $this->scopeHeaders());
        self::assertSame(200, $inactive['status']);
        self::assertIsArray($inactive['json']);
        self::assertFalse($inactive['json']['data']['enabled']);
        self::assertTrue($inactive['json']['data']['consent_required']);
        self::assertNull($inactive['json']['data']['ga4_measurement_id']);
        self::assertNull($inactive['json']['data']['meta_pixel_id']);

        $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $this->settingsBody(), $this->headers($admin['access']));

        $active = $this->call('GET', '/api/ext/siro/analytics-pixels/public', [], $this->scopeHeaders());
        self::assertSame(200, $active['status']);
        self::assertIsArray($active['json']);
        self::assertTrue($active['json']['data']['enabled']);
        self::assertSame('G-ABC123XYZ0', $active['json']['data']['ga4_measurement_id']);
        self::assertSame('123456789012345', $active['json']['data']['meta_pixel_id']);
        self::assertSame('C9A1B2C3D4E5F6G7H8I9', $active['json']['data']['tiktok_pixel_id']);
        self::assertSame('2612345678901', $active['json']['data']['pinterest_tag_id']);
        self::assertArrayNotHasKey('id', $active['json']['data']);
        self::assertArrayNotHasKey('store_id', $active['json']['data']);

        $otherStore = $this->call('GET', '/api/ext/siro/analytics-pixels/public', [], $this->scopeHeaders('store-b', 'web'));
        self::assertSame(200, $otherStore['status']);
        self::assertIsArray($otherStore['json']);
        self::assertFalse($otherStore['json']['data']['enabled']);
        self::assertNull($otherStore['json']['data']['ga4_measurement_id']);

        // Clearing one channel reports null for it; disabling hides every id.
        $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', ['meta_pixel_id' => null], $this->headers($admin['access']));
        $cleared = $this->call('GET', '/api/ext/siro/analytics-pixels/public', [], $this->scopeHeaders());
        self::assertIsArray($cleared['json']);
        self::assertNull($cleared['json']['data']['meta_pixel_id']);
        self::assertSame('G-ABC123XYZ0', $cleared['json']['data']['ga4_measurement_id']);

        $disable = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', ['enabled' => false], $this->headers($admin['access']));
        self::assertSame(200, $disable['status']);
        $disabled = $this->call('GET', '/api/ext/siro/analytics-pixels/public', [], $this->scopeHeaders());
        self::assertSame(200, $disabled['status']);
        self::assertIsArray($disabled['json']);
        self::assertFalse($disabled['json']['data']['enabled']);
        self::assertNull($disabled['json']['data']['ga4_measurement_id']);
        self::assertNull($disabled['json']['data']['tiktok_pixel_id']);
    }

    public function testInvalidIdentifiersReturn422(): void
    {
        $this->enableAnalyticsPixels();
        $admin = $this->token('admin');
        $cases = [
            ['ga4_measurement_id' => 'UA-12345678-1'],
            ['ga4_measurement_id' => 'G-'],
            ['ga4_measurement_id' => 'G-AB CD1234'],
            ['ga4_measurement_id' => 'GT-ABC123XYZ0'],
            ['ga4_measurement_id' => 123456],
            ['meta_pixel_id' => 'abc123456789012'],
            ['meta_pixel_id' => '1234'],
            ['meta_pixel_id' => '123456789012345678901'],
            ['meta_pixel_id' => ['123456789012345']],
            ['tiktok_pixel_id' => 'short'],
            ['tiktok_pixel_id' => 'C9A1-B2C3-D4E5-F6G7'],
            ['tiktok_pixel_id' => str_repeat('A', 33)],
            ['pinterest_tag_id' => 'pin-2612345678901'],
            ['pinterest_tag_id' => '123'],
            ['enabled' => 'maybe'],
            ['consent_required' => 'sometimes'],
        ];
        foreach ($cases as $override) {
            $body = array_merge($this->settingsBody(), $override);
            $response = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }

        // Empty identifiers are valid: that channel is simply off.
        $empty = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', [
            'enabled' => true,
            'ga4_measurement_id' => '',
            'meta_pixel_id' => '',
            'tiktok_pixel_id' => '',
            'pinterest_tag_id' => '',
        ], $this->headers($admin['access']));
        self::assertSame(200, $empty['status'], (string) json_encode($empty['json']));
    }

    public function testServiceNormalizesAndScopesRows(): void
    {
        $this->enableAnalyticsPixels();
        $service = new AnalyticsPixelsService();
        $scope = new CommerceScope('svc-store', 'svc-channel', 'en', 'USD');
        $saved = $service->save($scope, [
            'enabled' => '1',
            'ga4_measurement_id' => ' g-abc123xyz0 ',
            'meta_pixel_id' => 123456789012345,
            'consent_required' => 'false',
        ]);
        self::assertTrue($saved['enabled']);
        self::assertSame('G-ABC123XYZ0', $saved['ga4_measurement_id']);
        self::assertSame('123456789012345', $saved['meta_pixel_id']);
        self::assertFalse($saved['consent_required']);
        self::assertSame('G-ABC123XYZ0', $service->publicData($scope)['ga4_measurement_id']);
        self::assertNull($service->publicData($scope)['tiktok_pixel_id']);
        self::assertFalse($service->publicData(new CommerceScope('other', 'svc-channel', 'en', 'USD'))['enabled']);
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableAnalyticsPixels();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $this->settingsBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/AnalyticsPixels';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'analytics-pixels-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enableAnalyticsPixels();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/analytics-pixels/admin/settings', $this->settingsBody(), $this->headers($admin['access']));

        $ok = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status']);

        $lifecycle = $this->service();
        $lifecycle->disable(AnalyticsPixelsExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/analytics-pixels/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/analytics-pixels/public', [], $this->scopeHeaders());
        self::assertSame(404, $publicGone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(AnalyticsPixelsExtension::id(), true);
        $tables = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ext_analytics_pixels'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([], $tables);
        $orders = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='orders'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['orders'], $orders);
    }
}
