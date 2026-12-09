<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\GoogleMerchantFeed\Extension as GoogleExtension;
use App\Extensions\Siro\MetaCatalogFeed\Extension as MetaExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Catalog\Application\ProductFeed\FeedFormat;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/google-merchant-feed + siro/meta-catalog-feed: shared pipeline,
 * channel XML schemas validated with SimpleXML against a real catalog
 * fixture, mappings, diagnostics, auth, scope isolation, packaging.
 */
final class ExtensionProductFeedsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(GoogleExtension::class);
        class_exists(MetaExtension::class);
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
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed, raw: string}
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
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function enableBoth(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new GoogleExtension())->manifest()));
        $service->enable(GoogleExtension::id());
        $service->install(ExtensionManifest::fromArray((new MetaExtension())->manifest()));
        $service->enable(MetaExtension::id());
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

    private function token(string $role = 'admin'): string
    {
        $email = 'feeds-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'feeds', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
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
            'Idempotency-Key' => 'feeds-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function feedQuery(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'store_id' => $store,
            'channel_id' => $channel,
            'locale' => 'en',
            'currency' => 'USD',
            'country' => 'US',
        ];
    }

    /**
     * Real catalog fixture: brand, nested categories, a 2-variant
     * product with options/images/inventory, an out-of-stock product,
     * a no-image/no-brand product, a foreign-currency variant, and
     * excluded draft/other-scope rows.
     *
     * @return array{category_id: string, variant_id: string, variant2_id: string, oos_variant_id: string}
     */
    private function seedCatalog(): array
    {
        $now = date('Y-m-d H:i:s');
        $brandId = Ids::new();
        Database::table('brands')->insert(['id' => $brandId, 'name' => 'Acme', 'slug' => 'acme-' . $brandId]);
        $parentId = Ids::new();
        Database::table('categories')->insert(['id' => $parentId, 'parent_id' => null, 'name' => 'Apparel', 'slug' => 'apparel-' . $parentId, 'sort' => 1]);
        $categoryId = Ids::new();
        Database::table('categories')->insert(['id' => $categoryId, 'parent_id' => $parentId, 'name' => 'Shirts', 'slug' => 'shirts-' . $categoryId, 'sort' => 1]);

        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Linen Shirt & Co', 'slug' => 'linen-shirt',
            'status' => 'active', 'type' => 'configurable', 'bundle_pricing_mode' => 'component_sum',
            'store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'USD',
            'category_id' => $categoryId, 'brand_id' => $brandId,
            'description' => '<p>Breathable <b>linen</b> shirt.</p>',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SHIRT-RED-M',
            'price_minor' => 3999, 'compare_price_minor' => 5999, 'currency' => 'USD',
            'status' => 'active', 'weight_g' => 250,
        ]);
        $variant2Id = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variant2Id, 'product_id' => $productId, 'sku' => 'SHIRT-BLU-L',
            'price_minor' => 4499, 'compare_price_minor' => null, 'currency' => 'USD',
            'status' => 'active', 'weight_g' => 260,
        ]);
        Database::table('inventory_items')->insert(['id' => Ids::new(), 'variant_id' => $variantId, 'on_hand' => 10, 'reserved' => 3]);
        Database::table('inventory_items')->insert(['id' => Ids::new(), 'variant_id' => $variant2Id, 'on_hand' => 0, 'reserved' => 0]);
        Database::table('product_images')->insert(['id' => Ids::new(), 'product_id' => $productId, 'url' => 'https://cdn.example.test/shirt.jpg', 'alt' => 'Shirt', 'sort' => 0]);
        Database::table('product_images')->insert(['id' => Ids::new(), 'product_id' => $productId, 'url' => '/media/shirt-back.jpg', 'alt' => 'Back', 'sort' => 1]);

        $colorOption = Ids::new();
        Database::table('product_options')->insert(['id' => $colorOption, 'product_id' => $productId, 'name' => 'Color', 'sort' => 1]);
        $redValue = Ids::new();
        Database::table('product_option_values')->insert(['id' => $redValue, 'option_id' => $colorOption, 'value' => 'Red', 'sort' => 1]);
        Database::table('variant_option_values')->insert(['variant_id' => $variantId, 'option_id' => $colorOption, 'option_value_id' => $redValue]);
        $sizeOption = Ids::new();
        Database::table('product_options')->insert(['id' => $sizeOption, 'product_id' => $productId, 'name' => 'Size', 'sort' => 2]);
        $mValue = Ids::new();
        Database::table('product_option_values')->insert(['id' => $mValue, 'option_id' => $sizeOption, 'value' => 'M', 'sort' => 1]);
        Database::table('variant_option_values')->insert(['variant_id' => $variantId, 'option_id' => $sizeOption, 'option_value_id' => $mValue]);

        // No image, no brand, no identifiers: diagnostics must flag it.
        $bareId = Ids::new();
        Database::table('products')->insert([
            'id' => $bareId, 'name' => 'Mystery Box', 'slug' => 'mystery-box',
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'USD',
            'category_id' => null, 'description' => '',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $oosVariantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $oosVariantId, 'product_id' => $bareId, 'sku' => 'BOX-1',
            'price_minor' => 1000, 'compare_price_minor' => null, 'currency' => 'USD', 'status' => 'active',
        ]);

        // Foreign-currency variant without a rate: excluded, never invented.
        $fxId = Ids::new();
        Database::table('products')->insert([
            'id' => $fxId, 'name' => 'Euro Hat', 'slug' => 'euro-hat',
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'USD',
            'category_id' => $categoryId, 'brand_id' => $brandId, 'description' => 'A hat.',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        Database::table('product_variants')->insert([
            'id' => Ids::new(), 'product_id' => $fxId, 'sku' => 'HAT-EUR',
            'price_minor' => 2000, 'compare_price_minor' => null, 'currency' => 'EUR', 'status' => 'active',
        ]);
        Database::table('product_images')->insert(['id' => Ids::new(), 'product_id' => $fxId, 'url' => 'https://cdn.example.test/hat.jpg', 'alt' => 'Hat', 'sort' => 0]);

        // Excluded: draft + other channel.
        foreach ([['status' => 'draft', 'channel_id' => 'web'], ['status' => 'active', 'channel_id' => 'mobile']] as $i => $row) {
            $id = Ids::new();
            Database::table('products')->insert([
                'id' => $id, 'name' => 'Hidden ' . $i, 'slug' => 'hidden-' . $i,
                'status' => $row['status'], 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
                'store_id' => 'default', 'channel_id' => $row['channel_id'], 'locale' => 'en', 'currency' => 'USD',
                'description' => 'Hidden.', 'created_at' => $now, 'updated_at' => $now,
            ]);
            Database::table('product_variants')->insert([
                'id' => Ids::new(), 'product_id' => $id, 'sku' => 'HIDDEN-' . $i,
                'price_minor' => 500, 'currency' => 'USD', 'status' => 'active',
            ]);
        }

        return [
            'category_id' => $categoryId,
            'variant_id' => $variantId,
            'variant2_id' => $variant2Id,
            'oos_variant_id' => $oosVariantId,
        ];
    }

    /** @return array<string, mixed> */
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'storefront_base_url' => 'https://shop.example.test',
            'external_account_id' => '123456789',
            'target_country' => 'US',
            'additional_targets' => [['country' => 'VN', 'locale' => 'vi', 'currency' => 'VND']],
            'default_brand' => '',
            'default_channel_category' => '',
            'condition' => 'new',
            'include_out_of_stock' => true,
            'include_variants' => true,
            'max_items' => 10000,
            'shipping_price_minor' => 499,
            'shipping_country' => 'US',
        ];
    }

    public function testManifestsDiscoveryAndTables(): void
    {
        $classes = ExtensionDiscovery::classes($this->basePath());
        self::assertContains(GoogleExtension::class, $classes);
        self::assertContains(MetaExtension::class, $classes);
        foreach ([
            [new GoogleExtension(), 'siro/google-merchant-feed', 'GoogleMerchantFeed'],
            [new MetaExtension(), 'siro/meta-catalog-feed', 'MetaCatalogFeed'],
        ] as [$extension, $id, $dir]) {
            $manifest = $extension->manifest();
            self::assertSame($id, $manifest['id']);
            self::assertSame('1.0.0', $manifest['version']);
            $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/' . $dir . '/manifest.json');
            self::assertIsString($raw);
            $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($package);
            self::assertSame('siro.extension/2', $package['schema'] ?? null);
            self::assertSame($id, $package['id'] ?? null);
            self::assertFalse($package['license']['required'] ?? true);
        }
        $this->enableBoth();
        foreach ([
            'ext_google_merchant_feed_settings', 'ext_meta_catalog_feed_settings',
            'ext_product_feed_identifiers', 'ext_product_feed_category_map', 'ext_product_feed_runs',
        ] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminAuthAndSettingsScopeIsolation(): void
    {
        $this->enableBoth();
        foreach (['google-merchant-feed', 'meta-catalog-feed'] as $slug) {
            $noAuth = $this->call('GET', '/api/ext/siro/' . $slug . '/admin/settings', [], [
                'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'USD',
            ]);
            self::assertSame(401, $noAuth['status'], $slug);
            $viewer = $this->token('viewer');
            $denied = $this->call('GET', '/api/ext/siro/' . $slug . '/admin/settings', [], $this->headers($viewer));
            self::assertSame(403, $denied['status'], $slug);
        }
        $admin = $this->token();
        $saved = $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertSame(200, $saved['status'], $saved['raw']);
        self::assertIsArray($saved['json']);
        self::assertTrue($saved['json']['data']['enabled']);
        self::assertCount(2, $saved['json']['data']['feed_urls']);
        self::assertStringContainsString('/api/ext/siro/google-merchant-feed/feed?', $saved['json']['data']['feed_urls'][0]['path']);
        self::assertStringContainsString('country=VN', $saved['json']['data']['feed_urls'][1]['path']);

        // Replay is idempotent (same row), other scope stays disabled,
        // and Meta settings are independent from Google settings.
        $replay = $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/settings', $this->settingsBody(), $this->headers($admin));
        self::assertIsArray($replay['json']);
        self::assertSame($saved['json']['data']['id'], $replay['json']['data']['id']);
        $other = $this->call('GET', '/api/ext/siro/google-merchant-feed/admin/settings', [], $this->headers($admin, 'store-b'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
        $meta = $this->call('GET', '/api/ext/siro/meta-catalog-feed/admin/settings', [], $this->headers($admin));
        self::assertIsArray($meta['json']);
        self::assertFalse($meta['json']['data']['enabled']);

        foreach ([
            ['storefront_base_url' => 'not-a-url'],
            ['target_country' => 'USA'],
            ['condition' => 'broken'],
            ['max_items' => 0],
            ['max_items' => 999999],
            ['shipping_price_minor' => -5],
            ['additional_targets' => [['country' => 'VN', 'locale' => 'xx', 'currency' => 'VND']]],
            ['enabled' => 'maybe'],
        ] as $override) {
            $response = $this->call(
                'PUT',
                '/api/ext/siro/google-merchant-feed/admin/settings',
                array_merge($this->settingsBody(), $override),
                $this->headers($admin),
            );
            self::assertSame(422, $response['status'], 'Expected 422 for ' . (string) json_encode($override));
        }
    }

    public function testGoogleFeedXmlSchemaAndContent(): void
    {
        $this->enableBoth();
        $seed = $this->seedCatalog();
        $admin = $this->token();

        // Disabled feed 404s; enabled feed serves XML without auth.
        $disabled = $this->call('GET', '/api/ext/siro/google-merchant-feed/feed.xml', [], [], $this->feedQuery());
        self::assertSame(404, $disabled['status']);
        $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/settings', $this->settingsBody(), $this->headers($admin));
        $mapped = $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/mappings', [
            'category_mappings' => [['category_id' => $seed['category_id'], 'channel_category' => 'Apparel & Accessories > Clothing > Shirts']],
            'identifiers' => [['variant_id' => $seed['variant_id'], 'gtin' => '4006381333931', 'mpn' => 'ACME-SHIRT-M', 'condition' => '']],
        ], $this->headers($admin));
        self::assertSame(200, $mapped['status'], $mapped['raw']);

        $feed = $this->call('GET', '/api/ext/siro/google-merchant-feed/feed.xml', [], [], $this->feedQuery());
        self::assertSame(200, $feed['status'], $feed['raw']);
        $xml = simplexml_load_string($feed['raw']);
        self::assertNotFalse($xml, 'feed must be well-formed XML');
        $xml->registerXPathNamespace('g', 'http://base.google.com/ns/1.0');
        $items = $xml->xpath('//item');
        self::assertIsArray($items);
        // 2 shirt variants + mystery box; euro hat excluded (no FX rate).
        self::assertCount(3, $items);
        $byId = [];
        foreach ($items as $item) {
            $item->registerXPathNamespace('g', 'http://base.google.com/ns/1.0');
            $byId[(string) $item->xpath('g:id')[0]] = $item;
        }
        self::assertArrayNotHasKey('HAT-EUR', $byId);
        self::assertArrayNotHasKey('HIDDEN-0', $byId);

        $shirt = $byId['SHIRT-RED-M'];
        self::assertSame('Linen Shirt & Co - Red / M', (string) $shirt->title);
        self::assertSame('Breathable linen shirt.', (string) $shirt->description);
        self::assertSame('https://shop.example.test/product/linen-shirt', (string) $shirt->link);
        self::assertSame('https://cdn.example.test/shirt.jpg', (string) $shirt->xpath('g:image_link')[0]);
        self::assertSame('https://shop.example.test/media/shirt-back.jpg', (string) $shirt->xpath('g:additional_image_link')[0]);
        self::assertSame('in_stock', (string) $shirt->xpath('g:availability')[0]);
        self::assertSame('59.99 USD', (string) $shirt->xpath('g:price')[0]);
        self::assertSame('39.99 USD', (string) $shirt->xpath('g:sale_price')[0]);
        self::assertSame('new', (string) $shirt->xpath('g:condition')[0]);
        self::assertSame('Acme', (string) $shirt->xpath('g:brand')[0]);
        self::assertSame('4006381333931', (string) $shirt->xpath('g:gtin')[0]);
        self::assertSame('ACME-SHIRT-M', (string) $shirt->xpath('g:mpn')[0]);
        self::assertSame('Apparel & Accessories > Clothing > Shirts', (string) $shirt->xpath('g:google_product_category')[0]);
        self::assertSame('Apparel > Shirts', (string) $shirt->xpath('g:product_type')[0]);
        self::assertSame('Red', (string) $shirt->xpath('g:color')[0]);
        self::assertSame('M', (string) $shirt->xpath('g:size')[0]);
        self::assertSame('250 g', (string) $shirt->xpath('g:shipping_weight')[0]);
        $shipping = $shirt->xpath('g:shipping')[0];
        $shipping->registerXPathNamespace('g', 'http://base.google.com/ns/1.0');
        self::assertSame('US', (string) $shipping->xpath('g:country')[0]);
        self::assertSame('4.99 USD', (string) $shipping->xpath('g:price')[0]);

        $blue = $byId['SHIRT-BLU-L'];
        self::assertSame('out_of_stock', (string) $blue->xpath('g:availability')[0]);
        self::assertSame(
            (string) $shirt->xpath('g:item_group_id')[0],
            (string) $blue->xpath('g:item_group_id')[0],
            'variants share item_group_id',
        );
        $box = $byId['BOX-1'];
        self::assertSame('false', (string) $box->xpath('g:identifier_exists')[0]);

        // Fetch was logged for the admin health surface.
        $diagnostics = $this->call('GET', '/api/ext/siro/google-merchant-feed/admin/diagnostics', [], $this->headers($admin));
        self::assertSame(200, $diagnostics['status'], $diagnostics['raw']);
        self::assertIsArray($diagnostics['json']);
        $data = $diagnostics['json']['data'];
        self::assertSame(3, $data['stats']['items']);
        self::assertSame(1, $data['stats']['excluded_currency']);
        self::assertSame(1, $data['runs']['fetches_7d']);
        self::assertSame(3, $data['runs']['last_item_count']);
        self::assertArrayHasKey('missing_image', $data['issues_by_code']);
        self::assertArrayHasKey('missing_brand', $data['issues_by_code']);
        self::assertArrayHasKey('missing_identifiers', $data['issues_by_code']);
        self::assertGreaterThanOrEqual(1, $data['issue_counts']['error']);
    }

    public function testMetaFeedXmlSchemaAndContent(): void
    {
        $this->enableBoth();
        $seed = $this->seedCatalog();
        $admin = $this->token();
        $this->call('PUT', '/api/ext/siro/meta-catalog-feed/admin/settings', $this->settingsBody(), $this->headers($admin));
        // Identifiers are shared: mapping saved via Meta is visible to Google too.
        $mapped = $this->call('PUT', '/api/ext/siro/meta-catalog-feed/admin/mappings', [
            'category_mappings' => [['category_id' => $seed['category_id'], 'channel_category' => 'Apparel & Accessories > Clothing']],
            'identifiers' => [['variant_id' => $seed['variant_id'], 'gtin' => '4006381333931', 'mpn' => '', 'condition' => 'used']],
        ], $this->headers($admin));
        self::assertSame(200, $mapped['status'], $mapped['raw']);
        $googleMappings = $this->call('GET', '/api/ext/siro/google-merchant-feed/admin/mappings', [], $this->headers($admin));
        self::assertIsArray($googleMappings['json']);
        $gtins = array_column($googleMappings['json']['data']['identifiers'], 'gtin', 'sku');
        self::assertSame('4006381333931', $gtins['SHIRT-RED-M'] ?? null);
        // Category mapping is per-channel: Google has none yet.
        $googleCategories = array_column($googleMappings['json']['data']['categories'], 'channel_category', 'category_id');
        self::assertSame('', $googleCategories[$seed['category_id']] ?? 'missing');

        $feed = $this->call('GET', '/api/ext/siro/meta-catalog-feed/feed.xml', [], [], $this->feedQuery());
        self::assertSame(200, $feed['status'], $feed['raw']);
        $xml = simplexml_load_string($feed['raw']);
        self::assertNotFalse($xml);
        $items = $xml->xpath('//item');
        self::assertIsArray($items);
        self::assertCount(3, $items);
        $byId = [];
        foreach ($items as $item) {
            $item->registerXPathNamespace('g', 'http://base.google.com/ns/1.0');
            $byId[(string) $item->xpath('g:id')[0]] = $item;
        }
        $shirt = $byId['SHIRT-RED-M'];
        self::assertSame('in stock', (string) $shirt->xpath('g:availability')[0]);
        self::assertSame('7', (string) $shirt->xpath('g:quantity_to_sell_on_facebook')[0]);
        self::assertSame('59.99 USD', (string) $shirt->xpath('g:price')[0]);
        self::assertSame('39.99 USD', (string) $shirt->xpath('g:sale_price')[0]);
        self::assertSame('used', (string) $shirt->xpath('g:condition')[0]);
        self::assertSame('4006381333931', (string) $shirt->xpath('g:gtin')[0]);
        self::assertSame('out of stock', (string) $byId['SHIRT-BLU-L']->xpath('g:availability')[0]);
        self::assertSame(
            (string) $shirt->xpath('g:item_group_id')[0],
            (string) $byId['SHIRT-BLU-L']->xpath('g:item_group_id')[0],
        );
    }

    public function testMappingValidationAndFeedScopeIsolation(): void
    {
        $this->enableBoth();
        $seed = $this->seedCatalog();
        $admin = $this->token();
        foreach ([
            [['variant_id' => $seed['variant_id'], 'gtin' => '4006381333932', 'mpn' => '', 'condition' => '']], // bad check digit
            [['variant_id' => $seed['variant_id'], 'gtin' => '12345', 'mpn' => '', 'condition' => '']],
            [['variant_id' => 'unknown-variant-id-00000', 'gtin' => '', 'mpn' => 'X', 'condition' => '']],
            [['variant_id' => $seed['variant_id'], 'gtin' => '', 'mpn' => '', 'condition' => 'broken']],
        ] as $identifiers) {
            $response = $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/mappings', [
                'identifiers' => $identifiers,
            ], $this->headers($admin));
            self::assertSame(422, $response['status'], (string) json_encode($identifiers));
        }
        $badCategory = $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/mappings', [
            'category_mappings' => [['category_id' => 'unknown-category-id-0000', 'channel_category' => 'X']],
        ], $this->headers($admin));
        self::assertSame(422, $badCategory['status']);

        // Feed for another store is disabled even though default is on.
        $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/settings', $this->settingsBody(), $this->headers($admin));
        $otherStore = $this->call('GET', '/api/ext/siro/google-merchant-feed/feed.xml', [], [], $this->feedQuery('store-b'));
        self::assertSame(404, $otherStore['status']);
        $badLocale = $this->call('GET', '/api/ext/siro/google-merchant-feed/feed.xml', [], [], array_merge($this->feedQuery(), ['locale' => 'xx']));
        self::assertSame(400, $badLocale['status']);
    }

    public function testFeedFormatPrimitives(): void
    {
        self::assertSame('12.99 USD', FeedFormat::price(1299, 'USD'));
        self::assertSame('249000 VND', FeedFormat::price(249000, 'VND'));
        self::assertSame('500 JPY', FeedFormat::price(500, 'JPY'));
        self::assertTrue(FeedFormat::isValidGtin('4006381333931'));
        self::assertTrue(FeedFormat::isValidGtin('036000291452'));
        self::assertFalse(FeedFormat::isValidGtin('4006381333932'));
        self::assertFalse(FeedFormat::isValidGtin('12345'));
        self::assertSame('a &amp; &lt;b&gt;', FeedFormat::escape('a & <b>'));
    }

    public function testPackageAndQitLitePassForBoth(): void
    {
        foreach (['GoogleMerchantFeed', 'MetaCatalogFeed'] as $dir) {
            $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $dir . '-' . bin2hex(random_bytes(4)) . '.zip';
            try {
                $pack = (new ExtensionPackageInstaller($this->basePath()))->pack(
                    $this->basePath() . '/app/Extensions/Siro/' . $dir,
                    $zip,
                );
                self::assertTrue($pack['ok'], $dir);
                $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
                self::assertTrue($report['ok'], $dir . ': ' . (string) json_encode($report));
            } finally {
                if (is_file($zip)) {
                    @unlink($zip);
                }
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallKeepsSharedMappings(): void
    {
        $this->enableBoth();
        $seed = $this->seedCatalog();
        $admin = $this->token();
        $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->call('PUT', '/api/ext/siro/google-merchant-feed/admin/mappings', [
            'identifiers' => [['variant_id' => $seed['variant_id'], 'gtin' => '4006381333931', 'mpn' => '', 'condition' => '']],
        ], $this->headers($admin));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(GoogleExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/google-merchant-feed/feed.xml', [], [], $this->feedQuery());
        self::assertSame(404, $gone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(GoogleExtension::id(), true);
        $tables = $this->tableNamesLike('ext_%feed%');
        self::assertNotContains('ext_google_merchant_feed_settings', $tables);
        self::assertContains('ext_product_feed_identifiers', $tables);
        self::assertContains('ext_meta_catalog_feed_settings', $tables);
    }
}
