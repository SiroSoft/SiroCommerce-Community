<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProductController;
use App\Controllers\SkeletonProductController;
use App\Models\SearchTerm;
use App\Modules\Catalog\Application\CatalogService;
use App\Modules\Inventory\Application\StockAlertService;
use App\Modules\Platform\Infrastructure\ProductCatalogReader;
use App\Modules\Promotion\Application\FlashSaleService;
use App\Repositories\ProductRepository;
use App\Support\Ids;
use Siro\Core\Cache;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

final class ProductControllerTest extends TestCase
{
    private ProductController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $console = (new \ReflectionClass(SkeletonProductController::class))->newInstanceWithoutConstructor();
        $this->controller = new ProductController(
            new CatalogService(new ProductCatalogReader(new ProductRepository())),
            $console,
        );
    }

    /** @return array{0:string,1:string} [productId, variantId] */
    private function seedProduct(string $slug, string $name = 'Widget', ?string $minTier = null, ?string $id = null): array
    {
        $id ??= Ids::new();
        Database::table('products')->insert(array_filter([
            'id' => $id, 'name' => $name, 'slug' => $slug,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'min_tier' => $minTier,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ], static fn ($v): bool => $v !== null));
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $id, 'sku' => 'SKU-' . $variantId, 'price_minor' => 50000,
        ]);
        if (Database::select('SELECT id FROM inventory_sources WHERE source_id = ?', ['default']) === []) {
            Database::table('inventory_sources')->insert([
                'id' => Ids::new(), 'source_id' => 'default', 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'source_id' => 'default', 'on_hand' => 10, 'reserved' => 0, 'low_threshold' => 0,
        ]);
        return [$id, $variantId];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $body @param array<string, string> $headers */
    private function request(string $method, string $path, array $query = [], array $body = [], array $headers = [], ?array $params = null): Request
    {
        $request = new Request($method, $path, $query, $headers, $body);
        if ($params !== null) $request->setParams($params);
        return $request;
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    public function testStockAlertSubscribes(): void
    {
        [$productId] = $this->seedProduct('widget');
        $response = $this->controller->stockAlert($this->request('POST', '/products/' . $productId . '/stock-alert', [], [
            'email' => 'fan@example.com', 'type' => 'back_in_stock',
        ], [], ['id' => $productId]));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame('pending', $data['state']);
        self::assertSame('back_in_stock', $data['type']);
        self::assertNotSame('', $data['unsubscribe_token']);
    }

    public function testStockAlertInvalidTypeIs422(): void
    {
        [$productId] = $this->seedProduct('widget');
        $response = $this->controller->stockAlert($this->request('POST', '/x', [], [
            'email' => 'fan@example.com', 'type' => 'bogus',
        ], [], ['id' => $productId]));
        self::assertSame(422, $response->statusCode());
    }

    public function testStockAlertRequiresEmailOrSignIn(): void
    {
        [$productId] = $this->seedProduct('widget');
        $response = $this->controller->stockAlert($this->request('POST', '/x', [], [], [], ['id' => $productId]));
        self::assertSame(422, $response->statusCode());
    }

    public function testStockAlertSaveFailureIs503(): void
    {
        [$productId] = $this->seedProduct('widget');
        Database::connection()->exec('DROP TABLE stock_alerts');
        $response = $this->controller->stockAlert($this->request('POST', '/x', [], [
            'email' => 'fan@example.com',
        ], [], ['id' => $productId]));
        self::assertSame(503, $response->statusCode());
        self::assertSame('Alert could not be saved', $response->payload()['message']);
    }

    public function testStockAlertUnsubscribe(): void
    {
        [$productId] = $this->seedProduct('widget');
        $row = (new StockAlertService())->subscribe($productId, null, 'fan@example.com', null, 'back_in_stock');
        $response = $this->controller->stockAlertUnsubscribe($this->request('POST', '/x', [], ['token' => $row['unsubscribe_token']]));
        self::assertSame(200, $response->statusCode());
        $missing = $this->controller->stockAlertUnsubscribe($this->request('POST', '/x', [], ['token' => 'no-such-token']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testStockAlertsListsWithoutSecrets(): void
    {
        [$productId] = $this->seedProduct('widget');
        (new StockAlertService())->subscribe($productId, null, 'fan@example.com', null, 'back_in_stock');
        $response = $this->controller->stockAlerts($this->request('GET', '/stock-alerts', ['product_id' => $productId]));
        self::assertSame(200, $response->statusCode());
        $rows = $response->payload()['data'];
        self::assertCount(1, $rows);
        self::assertArrayNotHasKey('unsubscribe_token', $rows[0]);
        self::assertArrayNotHasKey('email', $rows[0]);
        self::assertSame($productId, $rows[0]['product_id']);
    }

    public function testIndexListsProducts(): void
    {
        $this->seedProduct('widget');
        $response = $this->controller->index($this->request('GET', '/products', [], [], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertCount(1, $data);
        self::assertSame('widget', $data[0]['slug']);
        self::assertSame(1, $response->payload()['meta']['total']);
    }

    public function testIndexWithoutScopeHeadersUsesTheSeededWebChannel(): void
    {
        [$productId] = $this->seedProduct('seeded-web-widget');
        Database::table('products')->where('id', $productId)->update([
            'store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'USD',
        ]);
        $response = $this->controller->index($this->request('GET', '/products'));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertCount(1, $data);
        self::assertSame('seeded-web-widget', $data[0]['slug']);
    }

    public function testIndexRejectsUnsupportedSort(): void
    {
        $response = $this->controller->index($this->request('GET', '/products', ['sort' => 'bogus'], [], $this->scopeHeaders()));
        self::assertSame(422, $response->statusCode());
    }

    public function testIndexRejectsLongSearchAndBadPrices(): void
    {
        $long = $this->controller->index($this->request('GET', '/products', ['search' => str_repeat('a', 81)], [], $this->scopeHeaders()));
        self::assertSame(422, $long->statusCode());
        $badMin = $this->controller->index($this->request('GET', '/products', ['min_price' => 'abc'], [], $this->scopeHeaders()));
        self::assertSame(422, $badMin->statusCode());
        $badMax = $this->controller->index($this->request('GET', '/products', ['max_price' => '-1'], [], $this->scopeHeaders()));
        self::assertSame(422, $badMax->statusCode());
    }

    public function testIndexLogsSearchTermOnCreate(): void
    {
        $this->seedProduct('widget');
        $response = $this->controller->index($this->request('GET', '/products', ['search' => 'widget'], [], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode());
        $term = SearchTerm::query()->where('term', 'widget')->where('store_id', 'default')->where('channel_id', 'default')->first();
        self::assertNotNull($term);
        self::assertSame(1, (int) $term->toArray()['hits']);
        self::assertSame(0, (int) $term->toArray()['misses']);
    }

    public function testIndexLogsSearchTermOnUpdate(): void
    {
        $this->seedProduct('gadget', 'Gadget');
        $this->controller->index($this->request('GET', '/products', ['search' => 'gadget'], [], $this->scopeHeaders()));
        $this->controller->index($this->request('GET', '/products', ['search' => 'gadget'], [], $this->scopeHeaders()));
        $term = SearchTerm::query()->where('term', 'gadget')->first();
        self::assertNotNull($term);
        self::assertSame(2, (int) $term->toArray()['hits']);
        self::assertSame(0, (int) $term->toArray()['misses']);
    }

    public function testIndexSearchTermLoggingFailureIsSwallowed(): void
    {
        $this->seedProduct('widget');
        Database::connection()->exec('DROP TABLE search_terms');
        $response = $this->controller->index($this->request('GET', '/products', ['search' => 'widget'], [], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode());
    }

    public function testShowReturnsProduct(): void
    {
        $this->seedProduct('widget');
        $response = $this->controller->show($this->request('GET', '/products/widget', [], [], $this->scopeHeaders(), ['slug' => 'widget']));
        self::assertSame(200, $response->statusCode());
        self::assertSame('widget', $response->payload()['data']['slug']);
    }

    public function testShowUnknownSlugIs404(): void
    {
        $response = $this->controller->show($this->request('GET', '/products/nope', [], [], $this->scopeHeaders(), ['slug' => 'nope']));
        self::assertSame(404, $response->statusCode());
    }

    public function testShowTierGatedProductIs404ForGuest(): void
    {
        $this->seedProduct('gold-widget', 'Gold Widget', 'gold');
        $response = $this->controller->show($this->request('GET', '/products/gold-widget', [], [], $this->scopeHeaders(), ['slug' => 'gold-widget']));
        self::assertSame(404, $response->statusCode());
    }

    public function testShowKeepsVisibleFlashSales(): void
    {
        [, $variantId] = $this->seedProduct('widget');
        $sale = (new FlashSaleService())->createSale([
            'name' => 'Noon Deal', 'starts_at' => date('Y-m-d H:i:s', time() - 60),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'state' => 'active',
        ]);
        (new FlashSaleService())->addItem($sale['id'], ['variant_id' => $variantId, 'sale_price_minor' => 40000]);
        $response = $this->controller->show($this->request('GET', '/products/widget', [], [], $this->scopeHeaders(), ['slug' => 'widget']));
        self::assertSame(200, $response->statusCode());
        $flash = $response->payload()['data']['flash_sales'] ?? [];
        self::assertNotSame([], $flash);
        self::assertSame($sale['id'], $flash[0]['sale_id']);
    }

    public function testTypesListsTypes(): void
    {
        $response = $this->controller->types($this->request('GET', '/products/types'));
        self::assertSame(200, $response->statusCode());
        $types = array_column($response->payload()['data'], 'type');
        self::assertSame(['simple', 'configurable', 'grouped', 'bundle', 'virtual', 'downloadable', 'voucher', 'booking'], $types);
    }

    public function testTypesScopeErrorIs400(): void
    {
        $response = $this->controller->types($this->request('GET', '/products/types', [], [], ['X-Store-Id' => 'default']));
        self::assertSame(400, $response->statusCode());
        self::assertSame('SCOPE_ERROR', $response->payload()['meta']['error_code']);
    }

    public function testIndexAdminConsoleDelegates(): void
    {
        $this->seedProduct('widget');
        $request = $this->request('GET', '/products');
        $request->setUser(['id' => '1', 'role' => 'admin']);
        $response = $this->controller->index($request);
        self::assertSame(200, $response->statusCode());
        self::assertSame(1, $response->payload()['meta']['total']);
    }

    public function testShowAdminConsoleDelegatesForNumericSlug(): void
    {
        [$productId] = $this->seedProduct('widget');
        // Console numeric slugs are crc32(id) as an unsigned int.
        $num = (string) sprintf('%u', crc32($productId));
        $request = $this->request('GET', '/products/' . $num, [], [], [], ['slug' => $num]);
        $request->setUser(['id' => '1', 'role' => 'owner']);
        $response = $this->controller->show($request);
        self::assertSame(200, $response->statusCode());
        self::assertSame('widget', $response->payload()['data']['slug']);
        self::assertSame((int) $num, $response->payload()['data']['id']);
    }
}
