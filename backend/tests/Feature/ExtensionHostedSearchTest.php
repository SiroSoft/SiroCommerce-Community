<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\HostedSearch\Extension as HostedSearchExtension;
use App\Extensions\Siro\HostedSearch\HostedSearchService;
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
use Siro\Core\HttpResponse;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/hosted-search: scoped Algolia/Typesense settings with masked,
 * encrypted keys, fake-transport index sync + search contract, native
 * fallback, auth matrix, packaging and QIT-lite. No live provider call.
 */
final class ExtensionHostedSearchTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(HostedSearchExtension::class);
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

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'hosted-search-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'hosted-search', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'hosted-search-' . bin2hex(random_bytes(6)),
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

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new HostedSearchExtension())->manifest()));
        $service->enable(HostedSearchExtension::id());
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
    private function algoliaBody(): array
    {
        return [
            'enabled' => true,
            'provider' => 'algolia',
            'algolia_app_id' => 'ABC123XYZ9',
            'algolia_admin_api_key' => 'algolia-admin-key-1234',
            'algolia_search_api_key' => 'algolia-search-key-5678',
            'algolia_index_name' => 'siro_products',
        ];
    }

    private function seedProduct(string $name, string $status = 'active', string $store = 'default', string $channel = 'web'): string
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id,
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . substr($id, -4),
            'status' => $status,
            'store_id' => $store,
            'channel_id' => $channel,
            'locale' => 'en',
            'currency' => 'USD',
            'description' => $name . ' description',
            'tags_json' => '["shoes"]',
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId,
            'product_id' => $id,
            'sku' => 'SKU-' . substr($id, -6),
            'price_minor' => 4999,
        ]);
        Database::table('inventory_items')->insert([
            'id' => Ids::new(),
            'variant_id' => $variantId,
            'on_hand' => 5,
            'reserved' => 1,
        ]);
        return $id;
    }

    public function testManifestAndMigrationDeclareScopedHostedSearch(): void
    {
        self::assertContains(HostedSearchExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new HostedSearchExtension())->manifest();
        self::assertSame('siro/hosted-search', $manifest['id']);
        self::assertSame(['hosted-search:read', 'hosted-search:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206000101_create_ext_hosted_search.php', $manifest['migrations'][0]);
        self::assertSame(['header'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][1]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/HostedSearch/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/hosted-search', $package['id'] ?? null);
        self::assertSame(['header'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        $statement = Database::connection()->query('SELECT * FROM ext_hosted_search LIMIT 0');
        self::assertNotFalse($statement);
        self::assertSame(18, $statement->columnCount());
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/hosted-search/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/hosted-search/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $reindexDenied = $this->call('POST', '/api/ext/siro/hosted-search/admin/reindex', [], $this->headers($viewer['access']));
        self::assertSame(403, $reindexDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/hosted-search/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('algolia', $allowed['json']['data']['provider']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptKeysAndScopeIsolation(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/hosted-search/admin/settings', $this->algoliaBody(), $this->headers($admin['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertIsArray($saved['json']);
        self::assertSame('••••1234', $saved['json']['data']['algolia_admin_api_key']);
        self::assertTrue($saved['json']['data']['has_algolia_admin_api_key']);
        self::assertStringNotContainsString('algolia-admin-key', (string) json_encode($saved['json']));

        $raw = Database::connection()->query(
            "SELECT algolia_admin_key_enc FROM ext_hosted_search WHERE store_id = 'default' AND channel_id = 'web'"
        )->fetchColumn();
        self::assertIsString($raw);
        self::assertStringStartsWith('enc:v1:', $raw);
        self::assertStringNotContainsString('algolia-admin-key-1234', $raw);

        // Masked placeholder round-trip keeps the stored key.
        $roundTrip = $this->call('PUT', '/api/ext/siro/hosted-search/admin/settings', [
            'algolia_admin_api_key' => '••••1234',
            'algolia_index_name' => 'siro_products_v2',
        ], $this->headers($admin['access']));
        self::assertSame(200, $roundTrip['status']);
        self::assertIsArray($roundTrip['json']);
        self::assertSame('••••1234', $roundTrip['json']['data']['algolia_admin_api_key']);
        self::assertSame('siro_products_v2', $roundTrip['json']['data']['algolia_index_name']);
        self::assertSame($saved['json']['data']['id'], $roundTrip['json']['data']['id']);

        // Other scope sees defaults, not this scope's keys.
        $other = $this->call('GET', '/api/ext/siro/hosted-search/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
        self::assertSame('', $other['json']['data']['algolia_app_id']);

        // Explicit empty string clears the key.
        $cleared = $this->call('PUT', '/api/ext/siro/hosted-search/admin/settings', [
            'algolia_admin_api_key' => '',
        ], $this->headers($admin['access']));
        self::assertIsArray($cleared['json']);
        self::assertFalse($cleared['json']['data']['has_algolia_admin_api_key']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $cases = [
            ['provider' => 'elasticsearch'],
            ['algolia_app_id' => 'bad app!'],
            ['algolia_index_name' => 'bad index!'],
            ['algolia_admin_api_key' => 'short'],
            ['typesense_host' => 'not-a-url'],
            ['typesense_host' => 'ftp://example.com'],
            ['typesense_collection_name' => 'bad collection!'],
            ['enabled' => 'maybe'],
        ];
        foreach ($cases as $override) {
            $response = $this->call(
                'PUT',
                '/api/ext/siro/hosted-search/admin/settings',
                array_merge($this->algoliaBody(), $override),
                $this->headers($admin['access'])
            );
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testAlgoliaReindexSearchSyncAndDeleteWithFakeTransport(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $activeId = $this->seedProduct('Runner Shoes');
        $this->seedProduct('Draft Shoes', 'draft');
        $this->seedProduct('Other Store Shoes', 'active', 'store-b');

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls, $activeId): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if (str_contains($url, '/query')) {
                return new HttpResponse(200, (string) json_encode([
                    'hits' => [['objectID' => $activeId, 'id' => $activeId, 'name' => 'Runner Shoes', 'slug' => 'runner-shoes', 'price_minor' => 4999, 'currency' => 'USD', 'in_stock' => true]],
                    'nbHits' => 1,
                ]), '');
            }
            return new HttpResponse(200, '{"taskID":1}', '');
        };
        $service = new HostedSearchService($transport);
        $service->save($scope, $this->algoliaBody());

        $reindex = $service->reindex($scope);
        self::assertSame('ok', $reindex['status']);
        self::assertSame(1, $reindex['indexed']);
        self::assertSame(0, $reindex['failed']);
        self::assertCount(1, $calls);
        self::assertSame('POST', $calls[0]['method']);
        self::assertSame('https://abc123xyz9.algolia.net/1/indexes/siro_products/batch', $calls[0]['url']);
        self::assertSame('ABC123XYZ9', $calls[0]['headers']['X-Algolia-Application-Id']);
        self::assertSame('algolia-admin-key-1234', $calls[0]['headers']['X-Algolia-API-Key']);
        $batch = json_decode((string) $calls[0]['body'], true);
        self::assertIsArray($batch);
        self::assertSame('addObject', $batch['requests'][0]['action']);
        self::assertSame($activeId, $batch['requests'][0]['body']['objectID']);
        self::assertSame('Runner Shoes', $batch['requests'][0]['body']['name']);
        self::assertSame(4999, $batch['requests'][0]['body']['price_minor']);
        self::assertTrue($batch['requests'][0]['body']['in_stock']);
        self::assertSame(['shoes'], $batch['requests'][0]['body']['tags']);

        $status = $service->status($scope);
        self::assertTrue($status['configured']);
        self::assertSame(1, $status['products_in_scope']);
        self::assertSame('ok', $status['last_sync_status']);

        $search = $service->search($scope, 'runner', 10, 0);
        self::assertFalse($search['fallback']);
        self::assertSame('algolia', $search['provider']);
        self::assertSame([$activeId], $search['ids']);
        self::assertSame(1, $search['total']);
        $queryCall = $calls[count($calls) - 1];
        self::assertStringContainsString('-dsn.algolia.net', $queryCall['url']);
        self::assertSame('algolia-search-key-5678', $queryCall['headers']['X-Algolia-API-Key']);
        $queryBody = json_decode((string) $queryCall['body'], true);
        self::assertSame('store_id:default AND channel_id:web', $queryBody['filters']);

        // Incremental sync of a draft product deletes it from the index.
        $draftId = $this->seedProduct('Soon Draft', 'draft');
        $sync = $service->syncProduct($scope, $draftId);
        self::assertSame('deleted', $sync['action']);
        $deleteCall = $calls[count($calls) - 1];
        $deleteBody = json_decode((string) $deleteCall['body'], true);
        self::assertSame('deleteObject', $deleteBody['requests'][0]['action']);
        self::assertSame($draftId, $deleteBody['requests'][0]['body']['objectID']);

        $delete = $service->deleteProduct($scope, $activeId);
        self::assertSame('deleted', $delete['action']);
    }

    public function testTypesenseSyncSearchAndDeleteWithFakeTransport(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $activeId = $this->seedProduct('Trail Shoes');

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls, $activeId): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if ($method === 'GET') {
                return new HttpResponse(200, (string) json_encode([
                    'found' => 1,
                    'hits' => [['document' => ['id' => $activeId, 'name' => 'Trail Shoes', 'slug' => 'trail-shoes', 'price_minor' => 4999, 'currency' => 'USD', 'in_stock' => true]]],
                ]), '');
            }
            if ($method === 'DELETE') {
                return new HttpResponse(404, '{"message":"Not Found"}', '');
            }
            return new HttpResponse(200, '{"success":true}', '');
        };
        $service = new HostedSearchService($transport);
        $service->save($scope, [
            'enabled' => true,
            'provider' => 'typesense',
            'typesense_host' => 'https://search.example.com:8108',
            'typesense_api_key' => 'typesense-key-9999',
            'typesense_collection_name' => 'products',
        ]);

        $reindex = $service->reindex($scope);
        self::assertSame(1, $reindex['indexed']);
        self::assertSame(
            'https://search.example.com:8108/collections/products/documents/import?action=upsert',
            $calls[0]['url']
        );
        self::assertSame('typesense-key-9999', $calls[0]['headers']['X-TYPESENSE-API-KEY']);
        $line = json_decode((string) $calls[0]['body'], true);
        self::assertIsArray($line);
        self::assertSame($activeId, $line['id']);
        self::assertSame('Trail Shoes', $line['name']);

        $search = $service->search($scope, 'trail');
        self::assertFalse($search['fallback']);
        self::assertSame('typesense', $search['provider']);
        self::assertSame([$activeId], $search['ids']);
        $getCall = $calls[count($calls) - 1];
        self::assertSame('GET', $getCall['method']);
        self::assertStringContainsString('/collections/products/documents/search?', $getCall['url']);
        self::assertStringContainsString('query_by=name%2Cdescription%2Ctags', $getCall['url']);

        // Typesense 404 on delete is treated as already-removed.
        $delete = $service->deleteProduct($scope, $activeId);
        self::assertSame('deleted', $delete['action']);
    }

    public function testSearchFallsBackToNativeWhenDisabledOrProviderFails(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $activeId = $this->seedProduct('Fallback Shoes');
        $this->seedProduct('Hidden Shoes', 'draft');

        // Disabled/unconfigured: native fallback over HTTP.
        $http = $this->call('GET', '/api/ext/siro/hosted-search/search', [], $this->scopeHeaders(), ['q' => 'Fallback']);
        self::assertSame(200, $http['status'], (string) json_encode($http['json']));
        self::assertIsArray($http['json']);
        self::assertTrue($http['json']['data']['fallback']);
        self::assertSame('native', $http['json']['data']['provider']);
        self::assertSame([$activeId], $http['json']['data']['ids']);
        self::assertSame(4999, $http['json']['data']['items'][0]['price_minor']);

        $empty = $this->call('GET', '/api/ext/siro/hosted-search/search', [], $this->scopeHeaders(), ['q' => '']);
        self::assertSame(422, $empty['status']);

        // Provider outage: still native results, fallback flagged.
        $failing = new HostedSearchService(
            static fn (): HttpResponse => new HttpResponse(503, '{"message":"down"}', '')
        );
        $failing->save($scope, $this->algoliaBody());
        $search = $failing->search($scope, 'Fallback');
        self::assertTrue($search['fallback']);
        self::assertSame([$activeId], $search['ids']);

        // Reindex while disabled is a conflict, not a silent no-op.
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/hosted-search/admin/settings', ['enabled' => false], $this->headers($admin['access']));
        $reindex = $this->call('POST', '/api/ext/siro/hosted-search/admin/reindex', [], $this->headers($admin['access']));
        self::assertSame(409, $reindex['status']);

        $status = $this->call('GET', '/api/ext/siro/hosted-search/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $status['status']);
        self::assertIsArray($status['json']);
        self::assertArrayHasKey('table', $status['json']['data']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/HostedSearch';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hosted-search-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->call('PUT', '/api/ext/siro/hosted-search/admin/settings', $this->algoliaBody(), $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(HostedSearchExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/hosted-search/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        $searchGone = $this->call('GET', '/api/ext/siro/hosted-search/search', [], $this->scopeHeaders(), ['q' => 'x']);
        self::assertSame(404, $searchGone['status']);

        $lifecycle->uninstall(HostedSearchExtension::id(), true);
        $tables = $this->tableNamesLike('ext_hosted_search');
        self::assertSame([], $tables);
    }
}
