<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ShopifyConnector\ChannelSync\InventoryPolicy;
use App\Extensions\Siro\ShopifyConnector\ChannelSync\Money;
use App\Extensions\Siro\ShopifyConnector\Extension as ShopifyExtension;
use App\Extensions\Siro\ShopifyConnector\Shopify\FakeShopifyTransport;
use App\Extensions\Siro\ShopifyConnector\Shopify\HttpShopifyTransport;
use App\Extensions\Siro\ShopifyConnector\Shopify\ShopifyApiException;
use App\Extensions\Siro\ShopifyConnector\ShopifyConnectorService;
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
 * siro/shopify-connector + channel-sync core: scoped accounts with
 * masked/encrypted credentials, product/price/inventory push with
 * oversell buffer, order import (verbatim money, duplicate guard,
 * oversell race), HMAC webhook + replay, polling reconcile, queue
 * idempotency/backoff, 429 bulkhead, token expiry, auth matrix,
 * packaging/QIT. No live Shopify call is made.
 */
final class ExtensionShopifyConnectorTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ShopifyExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        FakeShopifyTransport::reset();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        FakeShopifyTransport::reset();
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
        $email = 'shopify-connector-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'shopify-connector', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'shopify-connector-' . bin2hex(random_bytes(6)),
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
            'Idempotency-Key' => 'shopify-connector-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ShopifyExtension())->manifest()));
        $service->enable(ShopifyExtension::id());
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

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'USD');
    }

    /** @return array{0: string, 1: string} [productId, variantId] */
    private function seedVariant(int $onHand = 10, string $sku = '', ?string $categoryId = null, int $priceMinor = 2599): array
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $productId,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'category_id' => $categoryId,
            'store_id' => 'default', 'channel_id' => 'web',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId,
            'sku' => $sku !== '' ? $sku : 'SKU-' . $variantId, 'price_minor' => $priceMinor,
        ]);
        if (Database::select('SELECT id FROM inventory_sources WHERE source_id = ?', ['default']) === []) {
            Database::table('inventory_sources')->insert([
                'id' => Ids::new(), 'source_id' => 'default', 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'source_id' => 'default',
            'on_hand' => $onHand, 'reserved' => 0, 'low_threshold' => 0,
        ]);
        return [$productId, $variantId];
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function createFakeAccount(ShopifyConnectorService $service, array $overrides = []): array
    {
        return $service->createAccount($this->scope(), array_merge([
            'name' => 'Fake store',
            'provider' => 'fake',
            'shop_domain' => 'demo-store.myshopify.com',
            'webhook_secret' => 'webhook-secret-9876',
            'enabled' => true,
            'inventory_buffer' => 2,
            'currency' => 'USD',
        ], $overrides));
    }

    public function testManifestMigrationAndDiscovery(): void
    {
        self::assertContains(ShopifyExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new ShopifyExtension())->manifest();
        self::assertSame('siro/shopify-connector', $manifest['id']);
        self::assertSame(['shopify-connector:read', 'shopify-connector:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261208160001_create_ext_channel_sync.php', $manifest['migrations'][0]);
        self::assertSame('admin/accounts', $manifest['admin']['panels'][0]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/ShopifyConnector/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/shopify-connector', $package['id'] ?? null);

        $this->enablePlugin();
        foreach (['ext_channel_accounts', 'ext_channel_mappings', 'ext_channel_jobs', 'ext_channel_sync_log', 'ext_channel_webhook_events', 'ext_channel_order_imports'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testMoneyAndInventoryPolicy(): void
    {
        self::assertSame(123456, Money::toMinor('1234.56', 'USD'));
        self::assertSame(150000, Money::toMinor('150000', 'VND'));
        self::assertSame(-500, Money::toMinor('-5.00', 'USD'));
        self::assertSame(101, Money::toMinor('1.005', 'USD'));
        self::assertSame(0, Money::toMinor('not-a-number', 'USD'));
        self::assertSame('1234.56', Money::toDecimal(123456, 'USD'));
        self::assertSame('150000', Money::toDecimal(150000, 'VND'));
        self::assertSame('0.05', Money::toDecimal(5, 'USD'));

        self::assertSame(7, InventoryPolicy::sellable(10, 1, 2));
        self::assertSame(0, InventoryPolicy::sellable(2, 2, 5));
        self::assertSame(0, InventoryPolicy::sellable(0, 0, 0));
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/shopify-connector/admin/accounts', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        foreach ([
            ['GET', '/api/ext/siro/shopify-connector/admin/accounts'],
            ['POST', '/api/ext/siro/shopify-connector/admin/accounts'],
            ['POST', '/api/ext/siro/shopify-connector/admin/process-queue'],
        ] as [$method, $path]) {
            $denied = $this->call($method, $path, [], $this->headers($viewer['access']));
            self::assertSame(403, $denied['status'], $method . ' ' . $path);
        }

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/shopify-connector/admin/accounts', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertSame([], $allowed['json']['data']['accounts']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testAccountCredentialsMaskedEncryptedAndScopeIsolated(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $created = $this->call('POST', '/api/ext/siro/shopify-connector/admin/accounts', [
            'name' => 'Live store', 'provider' => 'shopify',
            'shop_domain' => 'https://live-store.myshopify.com/admin',
            'access_token' => 'shpat_secret_token_1234',
            'webhook_secret' => 'webhook-secret-9876',
            'enabled' => true,
        ], $this->headers($admin['access']));
        self::assertSame(200, $created['status'], (string) json_encode($created['json']));
        self::assertIsArray($created['json']);
        $account = $created['json']['data'];
        self::assertSame('live-store.myshopify.com', $account['shop_domain']);
        self::assertSame('••••1234', $account['access_token']);
        self::assertTrue($account['has_access_token']);
        self::assertStringNotContainsString('shpat_secret_token', (string) json_encode($created['json']));

        $stored = (string) Database::connection()->query('SELECT access_token_enc FROM ext_channel_accounts LIMIT 1')->fetchColumn();
        self::assertStringStartsWith('enc:v1:', $stored);
        self::assertStringNotContainsString('shpat_secret_token', $stored);

        // Masked placeholder on update keeps the stored token.
        $updated = $this->call('PUT', '/api/ext/siro/shopify-connector/admin/accounts/' . $account['id'], [
            'access_token' => '••••1234', 'inventory_buffer' => 3,
        ], $this->headers($admin['access']));
        self::assertSame(200, $updated['status'], (string) json_encode($updated['json']));
        self::assertIsArray($updated['json']);
        self::assertSame('••••1234', $updated['json']['data']['access_token']);
        self::assertSame(3, $updated['json']['data']['inventory_buffer']);

        // Duplicate shop domain in the same scope is rejected.
        $duplicate = $this->call('POST', '/api/ext/siro/shopify-connector/admin/accounts', [
            'provider' => 'fake', 'shop_domain' => 'live-store.myshopify.com',
        ], $this->headers($admin['access']));
        self::assertSame(422, $duplicate['status']);

        // Another scope sees nothing and cannot mutate the account.
        $other = $this->call('GET', '/api/ext/siro/shopify-connector/admin/accounts', [], $this->headers($admin['access'], 'other-store', 'web'));
        self::assertIsArray($other['json']);
        self::assertSame([], $other['json']['data']['accounts']);
        $crossScope = $this->call('DELETE', '/api/ext/siro/shopify-connector/admin/accounts/' . $account['id'], [], $this->headers($admin['access'], 'other-store', 'web'));
        self::assertSame(422, $crossScope['status']);

        // Live provider without a token is rejected; bad domain too.
        $noToken = $this->call('POST', '/api/ext/siro/shopify-connector/admin/accounts', [
            'provider' => 'shopify', 'shop_domain' => 'no-token.myshopify.com',
        ], $this->headers($admin['access']));
        self::assertSame(422, $noToken['status']);
        $badDomain = $this->call('POST', '/api/ext/siro/shopify-connector/admin/accounts', [
            'provider' => 'fake', 'shop_domain' => 'evil.example.com',
        ], $this->headers($admin['access']));
        self::assertSame(422, $badDomain['status']);
    }

    public function testFakeEndToEndPushSimulateFulfillmentAndHealth(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $account = $this->createFakeAccount($service);
        $accountId = (string) $account['id'];
        [$productId, $variantId] = $this->seedVariant(10, 'WIDGET-1');

        $connection = $service->testConnection($this->scope(), $accountId);
        self::assertTrue($connection['connected']);
        self::assertTrue($connection['sandbox']);
        self::assertSame('gid://shopify/Location/1001', $connection['location_id']);

        $accountRow = $service->store()->account($this->scope(), 'shopify', $accountId);
        self::assertNotNull($accountRow);
        $pushed = $service->pushProduct($accountRow, $productId);
        self::assertSame('linked', $pushed['status']);
        // Second push is a hash no-op.
        self::assertSame('unchanged', $service->pushProduct($accountRow, $productId)['reason'] ?? '');

        // Sellable = 10 on hand - 0 reserved - 2 buffer = 8.
        $inventory = $service->pushInventory($accountRow, $variantId);
        self::assertSame(8, $inventory['sellable']);
        self::assertSame('25.99', $service->pushPrice($accountRow, $variantId)['price']);

        $simulated = $service->simulateOrder($this->scope(), $accountId);
        self::assertSame('imported', $simulated['state']);
        $order = Database::connection()->query('SELECT * FROM orders LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($order);
        self::assertSame(2599, (int) $order['grand_total_minor']);
        self::assertSame('paid', $order['state']);
        // Stock committed: on_hand drops by the imported quantity.
        $item = Database::connection()->query('SELECT on_hand, reserved FROM inventory_items LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($item);
        self::assertSame(9, (int) $item['on_hand']);
        self::assertSame(0, (int) $item['reserved']);

        $fulfillment = $service->pushFulfillment($this->scope(), $accountId, (string) $simulated['local_order_id'], 'TRACK-1', 'DHL', 'https://track.example/TRACK-1');
        self::assertSame('success', $fulfillment['status']);

        $health = $service->health($this->scope(), $accountId);
        self::assertSame(1, $health['order_imports']['imported'] ?? 0);
        self::assertGreaterThanOrEqual(2, $health['mappings']['linked'] ?? 0);
        $log = $service->syncLog($this->scope(), $accountId, '', 50, 0);
        self::assertNotEmpty($log['log']);
    }

    public function testUnmappedCategoryHoldsProductPush(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $account = $this->createFakeAccount($service);
        $accountId = (string) $account['id'];
        $categoryId = Ids::new();
        Database::table('categories')->insert(['id' => $categoryId, 'name' => 'Shoes', 'slug' => 'shoes-' . $categoryId]);
        [$productId] = $this->seedVariant(5, 'SHOE-1', $categoryId);
        $accountRow = $service->store()->account($this->scope(), 'shopify', $accountId);
        self::assertNotNull($accountRow);

        $held = $service->pushProduct($accountRow, $productId);
        self::assertSame('skipped', $held['status']);
        self::assertSame('category_unmapped', $held['reason']);

        $categories = $service->categoryMappings($this->scope(), $accountId);
        self::assertSame('', $categories['categories'][0]['shopify_product_type']);
        $service->saveCategoryMapping($this->scope(), $accountId, $categoryId, 'Footwear');
        self::assertSame('linked', $service->pushProduct($accountRow, $productId)['status']);
    }

    public function testOrderImportDuplicateVerbatimMoneyAndOversellRace(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $account = $this->createFakeAccount($service);
        $accountId = (string) $account['id'];
        [, $variantId] = $this->seedVariant(1, 'LAST-1');
        $accountRow = $service->store()->account($this->scope(), 'shopify', $accountId);
        self::assertNotNull($accountRow);

        $remote = [
            'remote_id' => 'gid://shopify/Order/5001', 'remote_number' => '#5001',
            'email' => 'buyer@example.test', 'currency' => 'USD', 'financial_status' => 'paid',
            'cancelled_at' => '', 'subtotal' => '25.99', 'discount' => '5.00',
            'shipping' => '4.50', 'tax' => '1.68', 'total' => '27.17',
            'lines' => [['sku' => 'LAST-1', 'title' => 'Widget', 'quantity' => 1, 'unit_price' => '25.99']],
        ];
        $first = $service->importOrder($accountRow, $remote);
        self::assertSame('imported', $first['state']);
        $order = Database::connection()->query('SELECT * FROM orders LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($order);
        // Totals verbatim from Shopify, never recomputed.
        self::assertSame(2599, (int) $order['subtotal_minor']);
        self::assertSame(500, (int) $order['discount_minor']);
        self::assertSame(450, (int) $order['shipping_minor']);
        self::assertSame(168, (int) $order['tax_minor']);
        self::assertSame(2717, (int) $order['grand_total_minor']);

        // Duplicate import (webhook + pull both deliver) is a no-op.
        $duplicate = $service->importOrder($accountRow, $remote);
        self::assertSame('duplicate', $duplicate['state']);
        self::assertSame($first['local_order_id'], $duplicate['local_order_id']);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM orders')->fetchColumn());

        // Second channel order races for the last unit: oversell hold,
        // order visible, no double reservation.
        $second = $remote;
        $second['remote_id'] = 'gid://shopify/Order/5002';
        $second['remote_number'] = '#5002';
        $held = $service->importOrder($accountRow, $second);
        self::assertSame('oversell_hold', $held['state']);
        $item = Database::connection()->query('SELECT on_hand, reserved FROM inventory_items WHERE variant_id = ' . Database::connection()->quote($variantId))->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($item);
        self::assertSame(0, (int) $item['on_hand']);
        self::assertSame(0, (int) $item['reserved']);
        self::assertSame(2, (int) Database::connection()->query('SELECT COUNT(*) FROM orders')->fetchColumn());

        // Cancellation mirrors onto the imported order.
        $cancelled = $remote;
        $cancelled['cancelled_at'] = '2026-12-08T10:00:00Z';
        $service->importOrder($accountRow, $cancelled);
        $state = (string) Database::connection()->query('SELECT state FROM orders WHERE id = ' . Database::connection()->quote((string) $first['local_order_id']))->fetchColumn();
        self::assertSame('cancelled', $state);
    }

    public function testWebhookHmacReplayAndBadSignature(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $this->createFakeAccount($service);
        $this->seedVariant(5, 'HOOK-1');

        $payload = [
            'id' => 7001, 'admin_graphql_api_id' => 'gid://shopify/Order/7001',
            'name' => '#7001', 'email' => 'hook@example.test', 'currency' => 'USD',
            'financial_status' => 'paid', 'subtotal_price' => '25.99',
            'total_discounts' => '0.00', 'total_tax' => '0.00', 'total_price' => '30.49',
            'shipping_lines' => [['price' => '4.50']],
            'line_items' => [['sku' => 'HOOK-1', 'title' => 'Widget', 'quantity' => 1, 'price' => '25.99']],
        ];
        $body = (string) json_encode($payload);
        $headers = [
            'x-shopify-shop-domain' => 'demo-store.myshopify.com',
            'x-shopify-topic' => 'orders/create',
            'x-shopify-webhook-id' => 'webhook-delivery-1',
            'x-shopify-hmac-sha256' => base64_encode(hash_hmac('sha256', $body, 'webhook-secret-9876', true)),
        ];
        $handled = $service->handleWebhook($body, $headers);
        self::assertSame('processed', $handled['status']);
        self::assertSame('imported', $handled['order']['state']);
        $order = Database::connection()->query('SELECT grand_total_minor, shipping_minor FROM orders LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($order);
        self::assertSame(3049, (int) $order['grand_total_minor']);
        self::assertSame(450, (int) $order['shipping_minor']);

        // Replay of the same delivery id: deduped, no second order.
        $replay = $service->handleWebhook($body, $headers);
        self::assertSame('duplicate', $replay['status']);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM orders')->fetchColumn());

        // Bad signature: rejected before any state change.
        $bad = $headers;
        $bad['x-shopify-webhook-id'] = 'webhook-delivery-2';
        $bad['x-shopify-hmac-sha256'] = base64_encode('forged');
        try {
            $service->handleWebhook($body, $bad);
            self::fail('Forged webhook must be rejected');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('signature', $exception->getMessage());
        }
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM orders')->fetchColumn());

        // HTTP path: Shopify sends no Idempotency-Key; the webhook route
        // must still accept a correctly signed delivery.
        $payload['id'] = 7002;
        $payload['admin_graphql_api_id'] = 'gid://shopify/Order/7002';
        $body2 = (string) json_encode($payload);
        $request = new Request('POST', '/api/ext/siro/shopify-connector/webhook', [], [
            'X-Shopify-Shop-Domain' => 'demo-store.myshopify.com',
            'X-Shopify-Topic' => 'orders/create',
            'X-Shopify-Webhook-Id' => 'webhook-delivery-3',
            'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $body2, 'webhook-secret-9876', true)),
        ], $payload, '127.0.0.1');
        $rawCache = (new \ReflectionClass(Request::class))->getProperty('rawBodyCache');
        $rawCache->setAccessible(true);
        $rawCache->setValue(null, $body2);
        try {
            $response = $this->router->dispatch($request);
        } finally {
            $rawCache->setValue(null, null);
        }
        self::assertSame(200, $response->statusCode());
        self::assertSame(2, (int) Database::connection()->query('SELECT COUNT(*) FROM orders')->fetchColumn());
    }

    public function testQueueIdempotencyBackoffDeadAndRetry(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $account = $this->createFakeAccount($service);
        $accountId = (string) $account['id'];
        [$productId] = $this->seedVariant(5, 'QUEUE-1');
        $service->testConnection($this->scope(), $accountId);

        $first = $service->enqueueSync($this->scope(), $accountId, 'product_push', $productId);
        $again = $service->enqueueSync($this->scope(), $accountId, 'product_push', $productId);
        self::assertTrue($first['queued']);
        self::assertFalse($again['queued']);
        self::assertSame($first['job_id'], $again['job_id']);

        $summary = $service->processQueue($this->scope());
        self::assertSame(1, $summary['done']);
        $jobs = $service->jobs($this->scope(), $accountId, '', 10, 0);
        self::assertSame('done', $jobs['jobs'][0]['status']);

        // Re-queueing the same sync after it finished creates a fresh job
        // (terminal jobs do not block a merchant retry within the hour).
        $requeued = $service->enqueueSync($this->scope(), $accountId, 'product_push', $productId);
        self::assertTrue($requeued['queued']);
        self::assertNotSame($first['job_id'], $requeued['job_id']);
        $summary = $service->processQueue($this->scope());
        self::assertSame(1, $summary['done']);

        // A failing job backs off, dies after 5 attempts, then retries.
        $accountRow = $service->store()->account($this->scope(), 'shopify', $accountId);
        self::assertNotNull($accountRow);
        // Change the product so the push is not a hash no-op.
        Database::execute("UPDATE products SET name = 'Widget v2' WHERE id = ?", [$productId]);
        $queued = $service->store()->enqueue($accountRow, 'product_push', 'product', $productId, 'test-dead-job');
        $store = $service->store();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            Database::execute("UPDATE ext_channel_jobs SET next_run_at = ? WHERE status = 'queued'", [date('Y-m-d H:i:s', time() - 60)]);
            FakeShopifyTransport::failNext(new ShopifyApiException('Shopify exploded'));
            $service->processQueue($this->scope());
            $row = $store->row('SELECT * FROM ext_channel_jobs WHERE id = ? LIMIT 1', [(string) $queued['job']['id']]);
            self::assertNotNull($row);
            self::assertSame($attempt < 5 ? 'queued' : 'dead', $row['status'] ?? null, 'attempt ' . $attempt);
            self::assertSame($attempt, (int) ($row['attempts'] ?? -1));
        }
        self::assertTrue($service->retryJob($this->scope(), $accountId, (string) $queued['job']['id'])['retried']);
        $summary = $service->processQueue($this->scope());
        self::assertSame(1, $summary['done']);
    }

    public function testRateLimitBulkheadAndTokenExpiryPauseOnlyThatAccount(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $throttled = $this->createFakeAccount($service, ['shop_domain' => 'throttled.myshopify.com']);
        $healthy = $this->createFakeAccount($service, ['shop_domain' => 'healthy.myshopify.com']);
        [$productId] = $this->seedVariant(5, 'BULK-1');
        $service->testConnection($this->scope(), (string) $throttled['id']);
        $service->testConnection($this->scope(), (string) $healthy['id']);
        $service->enqueueSync($this->scope(), (string) $throttled['id'], 'product_push', $productId);
        $service->enqueueSync($this->scope(), (string) $healthy['id'], 'product_push', $productId);

        // First account hits 429; the second must still sync (bulkhead).
        FakeShopifyTransport::failNextForDomain('throttled.myshopify.com', new ShopifyApiException('Shopify rate limit (429)', 429, true, false, 120));
        $summary = $service->processQueue($this->scope());
        self::assertSame(1, $summary['done']);
        self::assertSame(1, $summary['retried']);
        $throttledRow = $service->store()->account($this->scope(), 'shopify', (string) $throttled['id']);
        self::assertNotNull($throttledRow);
        self::assertTrue($service->store()->circuitOpen($throttledRow));
        $job = $service->store()->row('SELECT * FROM ext_channel_jobs WHERE account_id = ? LIMIT 1', [(string) $throttled['id']]);
        self::assertNotNull($job);
        self::assertSame('queued', $job['status'] ?? null);
        self::assertSame(0, (int) ($job['attempts'] ?? -1)); // 429 does not burn an attempt

        // Token expiry: account paused as error, job kept for reconnect.
        Database::execute('UPDATE ext_channel_accounts SET circuit_open_until = NULL WHERE id = ?', [(string) $throttled['id']]);
        Database::execute("UPDATE ext_channel_jobs SET next_run_at = ? WHERE account_id = ?", [date('Y-m-d H:i:s', time() - 60), (string) $throttled['id']]);
        FakeShopifyTransport::failNextForDomain('throttled.myshopify.com', new ShopifyApiException('Shopify rejected the access token (401)', 401, false, true));
        $service->processQueue($this->scope());
        $paused = $service->store()->account($this->scope(), 'shopify', (string) $throttled['id']);
        self::assertNotNull($paused);
        self::assertSame('error', $paused['status'] ?? null);
        $jobAfter = $service->store()->row('SELECT * FROM ext_channel_jobs WHERE account_id = ? LIMIT 1', [(string) $throttled['id']]);
        self::assertNotNull($jobAfter);
        self::assertSame('queued', $jobAfter['status'] ?? null);
    }

    public function testPollingReconcileImportsMissedOrderAndReassertsInventory(): void
    {
        $this->enablePlugin();
        $service = new ShopifyConnectorService();
        $account = $this->createFakeAccount($service);
        $accountId = (string) $account['id'];
        [$productId, $variantId] = $this->seedVariant(4, 'RECON-1');
        $service->testConnection($this->scope(), $accountId);
        $accountRow = $service->store()->account($this->scope(), 'shopify', $accountId);
        self::assertNotNull($accountRow);
        $service->pushProduct($accountRow, $productId);

        // Webhook was missed; the order only exists on Shopify.
        FakeShopifyTransport::seedOrder('demo-store.myshopify.com', [
            'id' => 'gid://shopify/Order/9001', 'name' => '#9001',
            'email' => 'recon@example.test', 'currencyCode' => 'USD',
            'displayFinancialStatus' => 'PAID', 'cancelledAt' => null,
            'subtotalPriceSet' => ['shopMoney' => ['amount' => '25.99', 'currencyCode' => 'USD']],
            'totalDiscountsSet' => ['shopMoney' => ['amount' => '0.00', 'currencyCode' => 'USD']],
            'totalShippingPriceSet' => ['shopMoney' => ['amount' => '0.00', 'currencyCode' => 'USD']],
            'totalTaxSet' => ['shopMoney' => ['amount' => '0.00', 'currencyCode' => 'USD']],
            'totalPriceSet' => ['shopMoney' => ['amount' => '25.99', 'currencyCode' => 'USD']],
            'lineItems' => ['nodes' => [[
                'id' => 'gid://shopify/LineItem/1', 'sku' => 'RECON-1', 'quantity' => 2,
                'title' => 'Widget',
                'originalUnitPriceSet' => ['shopMoney' => ['amount' => '25.99', 'currencyCode' => 'USD']],
            ]]],
        ]);
        $result = $service->reconcile($accountRow);
        self::assertSame(1, $result['orders']['imported'] ?? 0);
        self::assertSame(1, $result['inventory_pushed']);
        $item = Database::connection()->query('SELECT on_hand FROM inventory_items WHERE variant_id = ' . Database::connection()->quote($variantId))->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($item);
        self::assertSame(2, (int) $item['on_hand']);

        // Second reconcile: duplicate, no double import.
        $again = $service->reconcile($accountRow);
        self::assertSame(1, $again['orders']['duplicate'] ?? 0);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM orders')->fetchColumn());
    }

    public function testHttpTransportClassification(): void
    {
        class_exists(\Siro\Core\Http::class);
        $throttled = new HttpResponse(429, '{"errors":"throttled"}', "Retry-After: 45\r\n");
        try {
            HttpShopifyTransport::decode($throttled);
            self::fail('429 must throw');
        } catch (ShopifyApiException $exception) {
            self::assertTrue($exception->throttled);
            self::assertSame(45, $exception->retryAfterSeconds);
        }
        try {
            HttpShopifyTransport::decode(new HttpResponse(401, '{}', ''));
            self::fail('401 must throw');
        } catch (ShopifyApiException $exception) {
            self::assertTrue($exception->authFailure);
        }
        try {
            HttpShopifyTransport::decode(new HttpResponse(200, (string) json_encode([
                'data' => ['productSet' => ['product' => null, 'userErrors' => [['field' => ['title'], 'message' => 'Title is blank']]]],
            ]), ''));
            self::fail('userErrors must throw');
        } catch (ShopifyApiException $exception) {
            self::assertStringContainsString('Title is blank', $exception->getMessage());
        }
        $ok = HttpShopifyTransport::decode(new HttpResponse(200, '{"data":{"shop":{"name":"S"}}}', ''));
        self::assertSame('S', $ok['shop']['name'] ?? null);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/ShopifyConnector';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shopify-connector-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok'], (string) json_encode($pack));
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
        $this->call('POST', '/api/ext/siro/shopify-connector/admin/accounts', [
            'provider' => 'fake', 'shop_domain' => 'demo-store.myshopify.com', 'enabled' => true,
        ], $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(ShopifyExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/shopify-connector/admin/accounts', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(ShopifyExtension::id(), true);
        foreach (['ext_channel_accounts', 'ext_channel_mappings', 'ext_channel_jobs', 'ext_channel_sync_log', 'ext_channel_webhook_events', 'ext_channel_order_imports'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }
}
