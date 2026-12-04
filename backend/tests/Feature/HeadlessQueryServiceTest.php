<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Headless\Application\HeadlessQueryService;
use App\Modules\Headless\Domain\HeadlessException;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

final class HeadlessQueryServiceTest extends TestCase
{
    private HeadlessQueryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->service = Container::getInstance()->make(HeadlessQueryService::class);
        // Catalog/CMS reads are cached process-wide (30s) while TestCase
        // swaps the DB per test, so a stale page from an earlier test would
        // leak in. Forget the exact keys this class touches.
        \Siro\Core\Cache::forget('catalog:active:global:1:20:' . md5((string) json_encode([])));
        foreach (['widget', 'widget-a', 'widget-b', 'missing'] as $slug) {
            \Siro\Core\Cache::forget('catalog:slug:global:' . $slug);
        }
        foreach (['about', 'missing'] as $slug) {
            \Siro\Core\Cache::forget('cms:published:legacy:en:' . $slug);
        }
    }

    private function seedProduct(string $slug, string $name = 'Widget'): string
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id, 'name' => $name, 'slug' => $slug,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $id, 'sku' => 'SKU-' . $variantId, 'price_minor' => 50000,
        ]);
        // findBySlug() overrides status from stock: without inventory the
        // detail row reports 'out_of_stock'.
        if (Database::select('SELECT id FROM inventory_sources WHERE source_id = ?', ['default']) === []) {
            Database::table('inventory_sources')->insert([
                'id' => Ids::new(), 'source_id' => 'default', 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'source_id' => 'default', 'on_hand' => 10, 'reserved' => 0, 'low_threshold' => 0,
        ]);
        return $id;
    }

    private function seedPage(string $slug, ?string $seoSchemaJson = null): string
    {
        $id = Ids::new();
        Database::table('cms_pages')->insert([
            'id' => $id, 'slug' => $slug, 'title' => 'About us', 'body' => 'Hello',
            'status' => 'published', 'locale' => 'en', 'published_at' => date('Y-m-d H:i:s'),
            'seo_schema_json' => $seoSchemaJson,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('cms_blocks')->insert([
            'id' => Ids::new(), 'page_id' => $id, 'type' => 'text', 'content' => 'Intro',
            'sort' => 0, 'status' => 'published',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedMenu(): void
    {
        $menuId = Ids::new();
        Database::table('cms_menus')->insert([
            'id' => $menuId, 'key' => 'main', 'locale' => 'en', 'status' => 'published', 'version' => 1,
        ]);
        Database::table('cms_menu_items')->insert([
            'id' => Ids::new(), 'menu_id' => $menuId, 'label' => 'Home', 'target' => '/',
            'sort' => 0, 'status' => 'published',
        ]);
    }

    /** @return array{0:string,1:string} [orderId, customerId] */
    private function seedOrder(string $email = 'owner@example.com', string $token = ''): array
    {
        $customerId = Ids::new();
        Database::table('customers')->insert([
            'id' => $customerId, 'email' => $email, 'name' => 'Owner',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $orderId = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $orderId, 'number' => 'ORD-' . uniqid(), 'customer_id' => $customerId,
            'subtotal_minor' => 100000, 'discount_minor' => 10000, 'shipping_minor' => 5000,
            'tax_minor' => 0, 'grand_total_minor' => 95000, 'idempotency_key' => 'idem-' . uniqid(),
        ]);
        if ($token !== '') {
            Database::table('guest_order_access')->insert([
                'id' => Ids::new(), 'order_id' => $orderId, 'token_hash' => hash('sha256', $token),
            ]);
        }
        Database::table('order_lines')->insert([
            'id' => Ids::new(), 'order_id' => $orderId, 'variant_id' => 'var-1',
            'sku' => 'SKU-1', 'name' => 'Widget', 'qty' => 2, 'unit_price_minor' => 50000,
        ]);
        return [$orderId, $customerId];
    }

    /** @param array<string, mixed> $variables @return array<string, mixed> */
    private function executeQuery(string $source, ?array $user = null, array $variables = []): array
    {
        return $this->service->execute($source, $user, $variables);
    }

    private function expectHeadless(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected HeadlessException ' . $code);
        } catch (HeadlessException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    public function testProductReturnsProjectedFieldsWithVariants(): void
    {
        $this->seedProduct('widget');
        $data = $this->executeQuery('{ product(slug: "widget") { id name slug status variants { id sku price_minor } } }');
        self::assertSame('Widget', $data['product']['name']);
        self::assertSame('widget', $data['product']['slug']);
        self::assertSame('active', $data['product']['status']);
        self::assertCount(1, $data['product']['variants']);
        self::assertSame(50000, (int) $data['product']['variants'][0]['price_minor']);
    }

    public function testProductAliasAndVariables(): void
    {
        $this->seedProduct('widget');
        $data = $this->executeQuery(
            'query($slug: String) { widget: product(slug: $slug) { id name } }',
            null,
            ['slug' => 'widget'],
        );
        self::assertSame('Widget', $data['widget']['name']);
    }

    public function testProductNotFoundReturnsNull(): void
    {
        $data = $this->executeQuery('{ product(slug: "missing") { id } }');
        self::assertNull($data['product']);
    }

    public function testProductRequiresSlug(): void
    {
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ product { id } }'));
    }

    public function testProductUnknownField(): void
    {
        $this->seedProduct('widget');
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ product(slug: "widget") { nope } }'));
    }

    public function testProductsPaginationFieldsAreNull(): void
    {
        // PRODUCTION QUIRK (verified 3 Dec 2026): CatalogService::listActive
        // nests pagination under 'meta', but HeadlessQueryService::project()
        // reads page/perPage/total/lastPage as top-level keys, so they are
        // always null through the headless endpoint. Pinned as-is.
        $this->seedProduct('widget-a', 'Widget A');
        $this->seedProduct('widget-b', 'Widget B');
        $data = $this->executeQuery('{ products { nodes page perPage total lastPage } }');
        self::assertNull($data['products']['total']);
        self::assertNull($data['products']['page']);
        self::assertNull($data['products']['perPage']);
        self::assertNull($data['products']['lastPage']);
        // Nodes are pre-projected by listActive, then re-projected with an
        // empty allowed set, so bare `nodes` yields empty objects.
        self::assertCount(2, $data['products']['nodes']);
        self::assertSame([], $data['products']['nodes'][0]);
    }

    public function testProductsNodesChildrenAreRejected(): void
    {
        // PRODUCTION QUIRK (verified 3 Dec 2026): projectNested() has no
        // allowed fields for parent 'nodes', so selecting any field inside
        // products.nodes throws even though listActive already projected
        // those rows. Pinned as-is.
        $this->seedProduct('widget');
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ products { nodes { id } } }'));
    }

    public function testMenuReturnsScalars(): void
    {
        $this->seedMenu();
        $data = $this->executeQuery('{ menu(key: "main") { key locale } }');
        self::assertSame('main', $data['menu']['key']);
        self::assertSame('en', $data['menu']['locale']);
    }

    public function testMenuItemsChildrenAreRejected(): void
    {
        // Same empty-allowed-set quirk as products.nodes: 'menu' is not a
        // known projectNested parent, so item fields throw.
        $this->seedMenu();
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ menu(key: "main") { items { label } } }'));
    }

    public function testMenuRequiresValidKey(): void
    {
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ menu(key: "BAD KEY!") { key } }'));
    }

    public function testMenuNotFoundReturnsNull(): void
    {
        $data = $this->executeQuery('{ menu(key: "missing") { key } }');
        self::assertNull($data['menu']);
    }

    public function testPageReturnsProjectedFieldsWithSeoAndBlocks(): void
    {
        $this->seedPage('about');
        $data = $this->executeQuery('{ page(slug: "about") { id slug title body seo { title robots } blocks { id type content } } }');
        self::assertSame('about', $data['page']['slug']);
        self::assertSame('About us', $data['page']['title']);
        self::assertSame('Hello', $data['page']['body']);
        self::assertNull($data['page']['seo']['title']);
        self::assertSame('index,follow', $data['page']['seo']['robots']);
        self::assertCount(1, $data['page']['blocks']);
        self::assertSame('text', $data['page']['blocks'][0]['type']);
        self::assertSame('Intro', $data['page']['blocks'][0]['content']);
    }

    public function testPageRequiresSlug(): void
    {
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ page { id } }'));
    }

    public function testPageNotFoundReturnsNull(): void
    {
        $data = $this->executeQuery('{ page(slug: "missing") { id } }');
        self::assertNull($data['page']);
    }

    public function testOrderReturnsTotalsAndLinesForOwner(): void
    {
        [$orderId] = $this->seedOrder();
        $data = $this->executeQuery(
            '{ order(id: "' . $orderId . '") { id number state totals lines { id qty unit_price_minor } createdAt } }',
            ['email' => 'owner@example.com'],
        );
        self::assertSame($orderId, $data['order']['id']);
        self::assertSame(100000, (int) $data['order']['totals']['subtotal_minor']);
        self::assertSame(10000, (int) $data['order']['totals']['discount_minor']);
        self::assertSame(95000, (int) $data['order']['totals']['grand_total_minor']);
        self::assertCount(1, $data['order']['lines']);
        self::assertSame(2, (int) $data['order']['lines'][0]['qty']);
        self::assertArrayHasKey('createdAt', $data['order']);
    }

    public function testOrderWithGuestToken(): void
    {
        [$orderId] = $this->seedOrder('owner@example.com', 'tok-123');
        $data = $this->executeQuery('{ order(id: "' . $orderId . '", token: "tok-123") { id number } }');
        self::assertSame($orderId, $data['order']['id']);
    }

    public function testOrderForbiddenForStranger(): void
    {
        [$orderId] = $this->seedOrder();
        $this->expectHeadless('FORBIDDEN', fn () => $this->executeQuery(
            '{ order(id: "' . $orderId . '") { id } }',
            ['email' => 'stranger@example.com'],
        ));
    }

    public function testOrderUnknownIdIsForbiddenNotNotFound(): void
    {
        // The service never discloses whether an order exists.
        $this->expectHeadless('FORBIDDEN', fn () => $this->executeQuery('{ order(id: "ord-nope") { id } }'));
    }

    public function testOrderRequiresId(): void
    {
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ order { id } }'));
    }

    public function testUnknownRootField(): void
    {
        $this->expectHeadless('VALIDATION_ERROR', fn () => $this->executeQuery('{ nope { id } }'));
    }

    public function testTooManyVariables(): void
    {
        $variables = [];
        for ($i = 0; $i < 21; $i++) $variables['v' . $i] = 'x';
        $this->expectHeadless('REQUEST_LIMIT', fn () => $this->executeQuery('{ product(slug: "widget") { id } }', null, $variables));
    }

    public function testComplexityLimit(): void
    {
        $fields = implode(' ', array_fill(0, 50, 'product(slug: "widget") { id }'));
        $this->expectHeadless('COMPLEXITY_LIMIT', fn () => $this->executeQuery('{ ' . $fields . ' }'));
    }

    public function testProductOptionsNestedValues(): void
    {
        $productId = $this->seedProduct('widget');
        $optionId = Ids::new();
        Database::table('product_options')->insert([
            'id' => $optionId, 'product_id' => $productId, 'name' => 'Size', 'sort' => 0,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        foreach (['S', 'M'] as $sort => $value) {
            Database::table('product_option_values')->insert([
                'id' => Ids::new(), 'option_id' => $optionId, 'value' => $value, 'sort' => $sort,
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $data = $this->executeQuery('{ product(slug: "widget") { options { id name values { id value sort } } } }');
        // findBySlug() replaces options with storefrontOptions(): each
        // option is {name, values: string[]} with no id, so the nested
        // values project through as bare strings (the normalizeRow-null
        // arm of projectNested's map).
        self::assertCount(1, $data['product']['options']);
        self::assertSame('Size', $data['product']['options'][0]['name']);
        self::assertNull($data['product']['options'][0]['id']);
        self::assertSame(['S', 'M'], $data['product']['options'][0]['values']);
    }

    public function testPageSeoSchemaPassthrough(): void
    {
        $this->seedPage('about', '[{"@type":"Article"}]');
        $data = $this->executeQuery('{ page(slug: "about") { seo { schema } } }');
        self::assertSame([['@type' => 'Article']], $data['page']['seo']['schema']);
    }

    public function testProductsWithoutNodesChild(): void
    {
        $this->seedProduct('widget-a', 'Widget A');
        $data = $this->executeQuery('{ products { page } }');
        self::assertArrayHasKey('page', $data['products']);
        self::assertNull($data['products']['page']);
    }

    public function testDepthLimit(): void
    {
        $this->seedProduct('widget');
        $this->expectHeadless(
            'DEPTH_LIMIT',
            fn () => $this->executeQuery('{ product(slug: "widget") { options { values { id { x { y { z { w { v } } } } } } } } }'),
        );
    }
}
