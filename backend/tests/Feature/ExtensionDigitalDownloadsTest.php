<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\DigitalDownloads\DigitalDownloadsService;
use App\Extensions\Siro\DigitalDownloads\Extension as DigitalDownloadsExtension;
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
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/digital-downloads: scoped assets, manual + payment.captured
 * grants, HMAC token download (valid/expired/exhausted/revoked),
 * lookup, scope isolation, validation, packaging and QIT-lite.
 */
final class ExtensionDigitalDownloadsTest extends TestCase
{
    private const SECRET = 'test-digital-downloads-secret-0123456789';

    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    private string $storageDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        putenv('DIGITAL_DOWNLOADS_SECRET=' . self::SECRET);
        $_ENV['DIGITAL_DOWNLOADS_SECRET'] = self::SECRET;
        $this->storageDir = $this->basePath() . '/storage/app/digital-downloads-test-' . bin2hex(random_bytes(4));
        mkdir($this->storageDir, 0775, true);
        file_put_contents($this->storageDir . '/ebook.txt', 'ebook-bytes');
        putenv('DIGITAL_DOWNLOADS_STORAGE_DIR=' . $this->storageDir);
        $_ENV['DIGITAL_DOWNLOADS_STORAGE_DIR'] = $this->storageDir;
        class_exists(DigitalDownloadsExtension::class);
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
        if ($this->storageDir !== '' && is_dir($this->storageDir)) {
            foreach (glob($this->storageDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->storageDir);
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
     * @param array<string, string> $query
     * @return array{status: int, json: mixed, raw: string, headers: array<string, string>}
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
        return [
            'status' => $response->statusCode(),
            'json' => json_decode($output, true),
            'raw' => $output,
            'headers' => $response->headers(),
        ];
    }

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function token(string $role = 'viewer'): string
    {
        $email = 'dd-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'dd', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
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
            'Idempotency-Key' => $idempotencyKey ?? ('dd-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => 'dd-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new DigitalDownloadsExtension())->manifest()));
        $service->enable(DigitalDownloadsExtension::id());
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

    /** @param array<string, mixed> $override @return array<string, mixed> */
    private function assetBody(array $override = []): array
    {
        return array_merge([
            'name' => 'Ebook PDF',
            'storage_path' => 'ebook.txt',
            'product_sku' => 'EBOOK-1',
            'download_limit' => 2,
            'expiry_days' => 30,
            'enabled' => true,
        ], $override);
    }

    /** Create an asset through the admin API and return its id. */
    private function createAsset(string $admin, array $override = [], string $store = 'default', string $channel = 'web'): string
    {
        $response = $this->call('POST', '/api/ext/siro/digital-downloads/admin/assets', $this->assetBody($override), $this->headers($admin, $store, $channel));
        self::assertSame(201, $response['status'], $response['raw']);
        self::assertIsArray($response['json']);
        return (string) $response['json']['data']['id'];
    }

    /** Grant through the admin API; returns the decoded data payload. @return array<string, mixed> */
    private function grant(string $admin, string $assetId, string $orderNumber = 'SC-100', string $email = 'buyer@example.com', string $store = 'default', string $channel = 'web'): array
    {
        $response = $this->call('POST', '/api/ext/siro/digital-downloads/admin/entitlements', [
            'asset_id' => $assetId,
            'order_number' => $orderNumber,
            'email' => $email,
        ], $this->headers($admin, $store, $channel));
        self::assertContains($response['status'], [200, 201], $response['raw']);
        self::assertIsArray($response['json']);
        return $response['json']['data'];
    }

    private function tokenFromUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        return basename($path);
    }

    public function testManifestAndMigrationDeclareScopedDigitalDownloads(): void
    {
        self::assertContains(DigitalDownloadsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new DigitalDownloadsExtension())->manifest();
        self::assertSame('siro/digital-downloads', $manifest['id']);
        self::assertSame(['digital-downloads:read', 'digital-downloads:manage'], $manifest['capabilities']);
        self::assertSame(['digital-downloads:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261206000003_create_ext_digital_downloads_tables.php', $manifest['migrations'][0]);
        self::assertContains('my-account', $manifest['slots']['storefront']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/DigitalDownloads/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/digital-downloads', $package['id'] ?? null);
        self::assertSame(['my-account'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_digital_download_assets', 'ext_digital_download_entitlements'] as $table) {
            $statement = Database::connection()->query('SELECT store_id, channel_id FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement);
            self::assertSame(2, $statement->columnCount());
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/digital-downloads/admin/assets', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/digital-downloads/admin/assets', [], $this->headers($viewer));
        self::assertSame(403, $denied['status']);
        $writeDenied = $this->call('POST', '/api/ext/siro/digital-downloads/admin/assets', $this->assetBody(), $this->headers($viewer));
        self::assertSame(403, $writeDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/digital-downloads/admin/overview', [], $this->headers($admin));
        self::assertSame(200, $allowed['status'], $allowed['raw']);
        self::assertIsArray($allowed['json']);
        self::assertArrayHasKey('stats', $allowed['json']['data']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testGrantLookupAndPrivateFileDownloadUntilLimit(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $assetId = $this->createAsset($admin);
        $grant = $this->grant($admin, $assetId);
        self::assertFalse($grant['replayed']);
        self::assertSame('active', $grant['entitlement']['state']);
        self::assertSame(2, $grant['entitlement']['downloads_remaining']);
        self::assertIsString($grant['download_url']);

        // Replay: same asset + order + email returns the active row.
        $replay = $this->grant($admin, $assetId);
        self::assertTrue($replay['replayed']);
        self::assertSame($grant['entitlement']['id'], $replay['entitlement']['id']);

        // Lookup mints a fresh signed URL and never exposes the path.
        $lookup = $this->call('POST', '/api/ext/siro/digital-downloads/lookup', [
            'order_number' => 'SC-100',
            'email' => 'Buyer@Example.com',
        ], $this->scopeHeaders());
        self::assertSame(200, $lookup['status'], $lookup['raw']);
        self::assertIsArray($lookup['json']);
        self::assertCount(1, $lookup['json']['data']['entitlements']);
        $row = $lookup['json']['data']['entitlements'][0];
        self::assertSame('Ebook PDF', $row['asset_name']);
        self::assertArrayNotHasKey('storage_path', $row);
        self::assertArrayNotHasKey('file_url', $row);
        $token = $this->tokenFromUrl((string) $row['download_url']);

        $first = $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token);
        self::assertSame(200, $first['status'], $first['raw']);
        // CLI send() renders a file response as a placeholder naming the
        // resolved private file; the disposition carries the public name.
        self::assertStringContainsString('ebook.txt', $first['raw']);
        self::assertStringContainsString('ebook.txt', $first['headers']['Content-Disposition'] ?? '');

        $second = $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token);
        self::assertSame(200, $second['status']);

        // Limit is 2: the third claim is exhausted.
        $third = $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token);
        self::assertSame(410, $third['status']);

        $after = $this->call('POST', '/api/ext/siro/digital-downloads/lookup', [
            'order_number' => 'SC-100',
            'email' => 'buyer@example.com',
        ], $this->scopeHeaders());
        self::assertIsArray($after['json']);
        self::assertSame('exhausted', $after['json']['data']['entitlements'][0]['state']);
        self::assertNull($after['json']['data']['entitlements'][0]['download_url']);
    }

    public function testExternalUrlRedirectsOnlyAfterChecks(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $assetId = $this->createAsset($admin, [
            'storage_path' => null,
            'file_url' => 'https://cdn.example.com/files/ebook.pdf',
            'download_limit' => 1,
        ]);
        $grant = $this->grant($admin, $assetId, 'SC-200', 'ext@example.com');
        $token = $this->tokenFromUrl((string) $grant['download_url']);

        $download = $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token);
        self::assertSame(302, $download['status'], $download['raw']);
        self::assertSame('https://cdn.example.com/files/ebook.pdf', $download['headers']['Location'] ?? null);

        $again = $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token);
        self::assertSame(410, $again['status']);
    }

    public function testExpiredRevokedDisabledAndTamperedTokensFail(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $assetId = $this->createAsset($admin, ['download_limit' => 5]);

        // Revoked entitlement: token dies with it.
        $grant = $this->grant($admin, $assetId, 'SC-300', 'revoke@example.com');
        $token = $this->tokenFromUrl((string) $grant['download_url']);
        $revoke = $this->call('POST', '/api/ext/siro/digital-downloads/admin/entitlements/' . $grant['entitlement']['id'] . '/revoke', [], $this->headers($admin));
        self::assertSame(200, $revoke['status'], $revoke['raw']);
        self::assertSame('revoked', $revoke['json']['data']['state']);
        self::assertSame(410, $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token)['status']);
        // Revoke is idempotent.
        $again = $this->call('POST', '/api/ext/siro/digital-downloads/admin/entitlements/' . $grant['entitlement']['id'] . '/revoke', [], $this->headers($admin));
        self::assertSame(200, $again['status']);

        // Expired entitlement.
        $grant2 = $this->grant($admin, $assetId, 'SC-301', 'expired@example.com');
        $token2 = $this->tokenFromUrl((string) $grant2['download_url']);
        Database::connection()->prepare('UPDATE ext_digital_download_entitlements SET expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 3600), $grant2['entitlement']['id']]);
        self::assertSame(410, $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token2)['status']);

        // Expired token signature payload (entitlement itself still active).
        $grant3 = $this->grant($admin, $assetId, 'SC-302', 'token@example.com');
        $expiredToken = $this->craftToken((string) $grant3['entitlement']['id'], time() - 60);
        self::assertSame(410, $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $expiredToken)['status']);

        // Tampered signature and garbage tokens are 404.
        $good = $this->tokenFromUrl((string) $grant3['download_url']);
        $tampered = substr($good, 0, -2) . 'xx';
        self::assertSame(404, $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $tampered)['status']);
        self::assertSame(404, $this->call('GET', '/api/ext/siro/digital-downloads/download/not-a-token')['status']);

        // Disabled asset blocks downloads without consuming the count.
        $disable = $this->call('PUT', '/api/ext/siro/digital-downloads/admin/assets/' . $assetId, ['enabled' => false], $this->headers($admin));
        self::assertSame(200, $disable['status'], $disable['raw']);
        self::assertSame(410, $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $good)['status']);
        $list = $this->call('GET', '/api/ext/siro/digital-downloads/admin/entitlements', [], $this->headers($admin), ['order_number' => 'SC-302']);
        self::assertIsArray($list['json']);
        self::assertSame(0, $list['json']['data']['entitlements'][0]['download_count']);
        self::assertSame('disabled', $list['json']['data']['entitlements'][0]['state']);
    }

    public function testScopeIsolationAcrossStoreAndChannel(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $assetId = $this->createAsset($admin);
        $this->grant($admin, $assetId);

        // Other store/channel see no assets, no entitlements, no lookup hits.
        foreach ([['store-b', 'web'], ['default', 'mobile']] as [$store, $channel]) {
            $assets = $this->call('GET', '/api/ext/siro/digital-downloads/admin/assets', [], $this->headers($admin, $store, $channel));
            self::assertIsArray($assets['json']);
            self::assertSame([], $assets['json']['data']['assets']);
            $lookup = $this->call('POST', '/api/ext/siro/digital-downloads/lookup', [
                'order_number' => 'SC-100',
                'email' => 'buyer@example.com',
            ], $this->scopeHeaders($store, $channel));
            self::assertIsArray($lookup['json']);
            self::assertSame([], $lookup['json']['data']['entitlements']);
            // Granting against another scope's asset id is a validation error.
            $cross = $this->call('POST', '/api/ext/siro/digital-downloads/admin/entitlements', [
                'asset_id' => $assetId,
                'order_number' => 'SC-100',
                'email' => 'buyer@example.com',
            ], $this->headers($admin, $store, $channel));
            self::assertSame(422, $cross['status'], $cross['raw']);
        }

        // Wrong email/order pair: empty list, not an oracle.
        $wrong = $this->call('POST', '/api/ext/siro/digital-downloads/lookup', [
            'order_number' => 'SC-100',
            'email' => 'someone-else@example.com',
        ], $this->scopeHeaders());
        self::assertSame(200, $wrong['status']);
        self::assertIsArray($wrong['json']);
        self::assertSame([], $wrong['json']['data']['entitlements']);
    }

    public function testValidationRejectsBadAssetsAndGrants(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $cases = [
            ['name' => ''],
            ['file_url' => 'https://cdn.example.com/x.pdf'], // both sources
            ['storage_path' => null], // no source
            ['storage_path' => '../secret.txt'],
            ['storage_path' => '/etc/passwd'],
            ['storage_path' => null, 'file_url' => 'http://cdn.example.com/x.pdf'],
            ['storage_path' => null, 'file_url' => 'https://user:pass@cdn.example.com/x.pdf'],
            ['product_sku' => null], // no binding
            ['product_slug' => 'Not A Slug'],
            ['download_limit' => -1],
            ['expiry_days' => 99999],
            ['enabled' => 'maybe'],
        ];
        foreach ($cases as $override) {
            $response = $this->call('POST', '/api/ext/siro/digital-downloads/admin/assets', $this->assetBody($override), $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override) . ' got ' . $response['raw']);
        }

        $assetId = $this->createAsset($admin);
        $badGrants = [
            ['asset_id' => $assetId, 'order_number' => '', 'email' => 'buyer@example.com'],
            ['asset_id' => $assetId, 'order_number' => 'SC-1', 'email' => 'not-an-email'],
            ['asset_id' => 'missing-asset-id-0000000', 'order_number' => 'SC-1', 'email' => 'buyer@example.com'],
        ];
        foreach ($badGrants as $body) {
            $response = $this->call('POST', '/api/ext/siro/digital-downloads/admin/entitlements', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body) . ' got ' . $response['raw']);
        }

        // Disabled asset cannot be granted; asset with entitlements cannot be deleted.
        $this->grant($admin, $assetId);
        $delete = $this->call('DELETE', '/api/ext/siro/digital-downloads/admin/assets/' . $assetId, [], $this->headers($admin));
        self::assertSame(409, $delete['status']);
        $this->call('PUT', '/api/ext/siro/digital-downloads/admin/assets/' . $assetId, ['enabled' => false], $this->headers($admin));
        $grantDisabled = $this->call('POST', '/api/ext/siro/digital-downloads/admin/entitlements', [
            'asset_id' => $assetId,
            'order_number' => 'SC-999',
            'email' => 'late@example.com',
        ], $this->headers($admin));
        self::assertSame(422, $grantDisabled['status']);

        // Missing private file: 409 and the download is not consumed.
        $missingId = $this->createAsset($admin, ['name' => 'Missing', 'storage_path' => 'nope.txt', 'product_sku' => 'MISS-1']);
        $grant = $this->grant($admin, $missingId, 'SC-400', 'miss@example.com');
        $token = $this->tokenFromUrl((string) $grant['download_url']);
        self::assertSame(409, $this->call('GET', '/api/ext/siro/digital-downloads/download/' . $token)['status']);
        $list = $this->call('GET', '/api/ext/siro/digital-downloads/admin/entitlements', [], $this->headers($admin), ['order_number' => 'SC-400']);
        self::assertIsArray($list['json']);
        self::assertSame(0, $list['json']['data']['entitlements'][0]['download_count']);
    }

    public function testPaymentCapturedAutoGrantsBySkuAndSlug(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->createAsset($admin); // bound to SKU EBOOK-1
        $this->createAsset($admin, ['name' => 'Slug asset', 'product_sku' => null, 'product_slug' => 'ebook-product']);
        $this->createAsset($admin, ['name' => 'Other', 'product_sku' => 'OTHER-1']);

        $orderId = $this->seedOrder('SC-500', 'auto@example.com', 'captured');
        $service = new DigitalDownloadsService();
        $granted = $service->grantForPaidOrder($orderId);
        self::assertCount(2, $granted);
        foreach ($granted as $entitlement) {
            self::assertSame('payment_captured', $entitlement['granted_via']);
            self::assertSame('SC-500', $entitlement['order_number']);
            self::assertSame('auto@example.com', $entitlement['email']);
            self::assertSame('active', $entitlement['state']);
        }
        // Idempotent: a second capture grants nothing new.
        $again = $service->grantForPaidOrder($orderId);
        self::assertCount(2, $again);
        $lookup = $this->call('POST', '/api/ext/siro/digital-downloads/lookup', [
            'order_number' => 'SC-500',
            'email' => 'auto@example.com',
        ], $this->scopeHeaders());
        self::assertIsArray($lookup['json']);
        self::assertCount(2, $lookup['json']['data']['entitlements']);

        // Partial / uncaptured payment grants nothing.
        $pendingOrderId = $this->seedOrder('SC-501', 'pending@example.com', 'pending');
        self::assertSame([], $service->grantForPaidOrder($pendingOrderId));
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $headers = $this->headers($admin);
        unset($headers['Idempotency-Key']);
        $response = $this->call('POST', '/api/ext/siro/digital-downloads/admin/assets', $this->assetBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/DigitalDownloads';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'digital-downloads-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->createAsset($admin);

        $lifecycle = $this->service();
        $lifecycle->disable(DigitalDownloadsExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/digital-downloads/admin/assets', [], $this->headers($admin));
        self::assertSame(404, $gone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(DigitalDownloadsExtension::id(), true);
        foreach (['ext_digital_download_assets', 'ext_digital_download_entitlements'] as $table) {
            $tables = Database::connection()
                ->query("SELECT name FROM sqlite_master WHERE type='table' AND name='" . $table . "'")
                ->fetchAll(\PDO::FETCH_COLUMN);
            self::assertSame([], $tables);
        }
        $orders = Database::connection()->query("SELECT name FROM sqlite_master WHERE type='table' AND name='orders'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['orders'], $orders);
    }

    private function craftToken(string $entitlementId, int $exp): string
    {
        $payload = json_encode([
            'v' => 1,
            'eid' => $entitlementId,
            'store_id' => 'default',
            'channel_id' => 'web',
            'exp' => $exp,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $body = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, self::SECRET, true)), '+/', '-_'), '=');
        return $body . '.' . $signature;
    }

    /** Seed a product/variant/order/line/payment; returns the order id. */
    private function seedOrder(string $number, string $email, string $paymentState): string
    {
        $orderId = Ids::new();
        $existing = Database::connection()
            ->query("SELECT pv.id AS variant_id FROM product_variants pv WHERE pv.sku = 'EBOOK-1' LIMIT 1")
            ->fetch(\PDO::FETCH_ASSOC);
        if (is_array($existing) && is_string($existing['variant_id'] ?? null)) {
            $variantId = $existing['variant_id'];
        } else {
            $productId = Ids::new();
            $variantId = Ids::new();
            Database::table('products')->insert([
                'id' => $productId,
                'name' => 'Ebook Product',
                'slug' => 'ebook-product',
                'status' => 'active',
            ]);
            Database::table('product_variants')->insert([
                'id' => $variantId,
                'product_id' => $productId,
                'sku' => 'EBOOK-1',
                'price_minor' => 1000,
            ]);
        }
        Database::table('orders')->insert([
            'id' => $orderId,
            'number' => $number,
            'guest_email' => $email,
            'currency' => 'USD',
            'subtotal_minor' => 1000,
            'grand_total_minor' => 1000,
            'state' => 'paid',
            'idempotency_key' => 'dd-order-' . $number,
            'store_id' => 'default',
            'channel_id' => 'web',
        ]);
        Database::table('order_lines')->insert([
            'id' => Ids::new(),
            'order_id' => $orderId,
            'variant_id' => $variantId,
            'sku' => 'EBOOK-1',
            'name' => 'Ebook Product',
            'qty' => 1,
            'unit_price_minor' => 1000,
        ]);
        Database::table('payments')->insert([
            'id' => Ids::new(),
            'order_id' => $orderId,
            'provider' => 'test',
            'amount_minor' => 1000,
            'state' => $paymentState,
            'idempotency_key' => 'dd-payment-' . $number,
        ]);
        return $orderId;
    }
}
