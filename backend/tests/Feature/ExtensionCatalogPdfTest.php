<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\CatalogPdf\CatalogPdfService;
use App\Extensions\Siro\CatalogPdf\PdfDocument;
use App\Extensions\Siro\CatalogPdf\TrueTypeFont;
use App\Extensions\Siro\CatalogPdf\Extension as CatalogPdfExtension;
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
 * siro/catalog-pdf: admin-generated A4 catalog PDF from live scoped
 * products. Covers manifest/packaging, auth matrix, settings validation,
 * options counts, real PDF generation (cover/TOC/category pages,
 * embedded PNG, placeholder for remote/WebP images, price conversion
 * via core currency rates, truncation), scope isolation and uninstall.
 */
final class ExtensionCatalogPdfTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(CatalogPdfExtension::class);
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
     * @return array{status: int, json: mixed, body: string, headers: array<string, string>}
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
            'body' => $output,
            'headers' => $response->headers(),
        ];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new CatalogPdfExtension())->manifest()));
        $service->enable(CatalogPdfExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'admin'): array
    {
        $email = 'catalog-pdf-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'catalog-pdf', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $channel = 'web', string $locale = 'vi', string $currency = 'VND'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => $channel,
            'X-Locale' => $locale,
            'X-Currency' => $currency,
            'Idempotency-Key' => 'catalog-pdf-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => $channel,
            'X-Locale' => 'vi',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'catalog-pdf-' . bin2hex(random_bytes(6)),
        ];
    }

    private function seedCategory(string $name, ?string $parentId = null, int $sort = 0): string
    {
        $id = Ids::new();
        Database::table('categories')->insert([
            'id' => $id,
            'parent_id' => $parentId,
            'name' => $name,
            'slug' => 'cat-' . $id,
            'sort' => $sort,
        ]);
        return $id;
    }

    /**
     * @param array{channel?: string, locale?: string, currency?: string, status?: string,
     *              category_id?: string|null, description?: string, sku?: string,
     *              price_minor?: int, compare_price_minor?: int|null, variant_currency?: string,
     *              image_url?: string|null} $options
     */
    private function seedProduct(string $name, array $options = []): string
    {
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('products')->insert([
            'id' => $id,
            'name' => $name,
            'slug' => 'prod-' . $id,
            'status' => $options['status'] ?? 'active',
            'type' => 'simple',
            'bundle_pricing_mode' => 'component_sum',
            'store_id' => 'default',
            'channel_id' => $options['channel'] ?? 'web',
            'locale' => $options['locale'] ?? 'vi',
            'currency' => $options['currency'] ?? 'VND',
            'category_id' => $options['category_id'] ?? null,
            'description' => $options['description'] ?? '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Database::table('product_variants')->insert([
            'id' => Ids::new(),
            'product_id' => $id,
            'sku' => $options['sku'] ?? ('SKU-' . $id),
            'price_minor' => $options['price_minor'] ?? 100000,
            'compare_price_minor' => $options['compare_price_minor'] ?? null,
            'currency' => $options['variant_currency'] ?? ($options['currency'] ?? 'VND'),
        ]);
        if (($options['image_url'] ?? null) !== null) {
            Database::table('product_images')->insert([
                'id' => Ids::new(),
                'product_id' => $id,
                'url' => $options['image_url'],
                'alt' => $name,
                'sort' => 0,
            ]);
        }
        return $id;
    }

    /** A real 4x3 RGBA PNG as a data URI (IDAT is zlib, gzcompress format). */
    private function pngDataUri(): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        $rows = '';
        for ($y = 0; $y < 3; $y++) {
            $rows .= "\0" . str_repeat("\x14\x53\x2D\xFF", 4);
        }
        $png = "\x89PNG\r\n\x1A\n"
            . $chunk('IHDR', pack('NNCCCCC', 4, 3, 8, 6, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress($rows))
            . $chunk('IEND', '');
        return 'data:image/png;base64,' . base64_encode($png);
    }

    /** Seed the standard vi/VND catalog on one channel; returns category ids. */
    private function seedCatalog(string $channel): array
    {
        $skin = $this->seedCategory('Chăm sóc da', null, 1);
        $sun = $this->seedCategory('Chống nắng', $skin, 1);
        $hair = $this->seedCategory('Chăm sóc tóc', null, 2);
        $this->seedProduct('Kem chống nắng SPF50', [
            'channel' => $channel, 'category_id' => $sun,
            'description' => 'Chống nắng phổ rộng, không bết dính.',
            'sku' => 'KCN-50', 'price_minor' => 249000, 'compare_price_minor' => 320000,
            'image_url' => $this->pngDataUri(),
        ]);
        $this->seedProduct('Sữa rửa mặt dịu nhẹ', [
            'channel' => $channel, 'category_id' => $skin,
            'description' => 'Làm sạch sâu cho da nhạy cảm.',
            'sku' => 'SRM-01', 'price_minor' => 159000,
            'image_url' => 'https://cdn.example.test/srm.jpg', // remote: never fetched
        ]);
        $this->seedProduct('Dầu gội thảo dược', [
            'channel' => $channel, 'category_id' => $hair,
            'description' => 'Thảo dược thiên nhiên.',
            'sku' => 'DG-01', 'price_minor' => 1000, 'variant_currency' => 'USD',
            'image_url' => '/catalog/b2c/dau-goi.webp', // WebP: placeholder in v1
        ]);
        // Excluded rows: draft, other locale/currency, other channel.
        $this->seedProduct('Bản nháp', ['channel' => $channel, 'status' => 'draft', 'category_id' => $skin]);
        $this->seedProduct('English only', ['channel' => $channel, 'locale' => 'en', 'currency' => 'USD', 'category_id' => $skin]);
        return ['skin' => $skin, 'sun' => $sun, 'hair' => $hair];
    }

    public function testManifestAndMigrationDeclareCatalogPdf(): void
    {
        self::assertContains(CatalogPdfExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new CatalogPdfExtension())->manifest();
        self::assertSame('siro/catalog-pdf', $manifest['id']);
        self::assertSame(['catalog-pdf:read', 'catalog-pdf:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206240001_create_ext_catalog_pdf.php', $manifest['migrations'][0]);
        self::assertSame('catalog-pdf', $manifest['admin']['panels'][0]['type']);
        self::assertSame('admin/options', $manifest['admin']['panels'][0]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/CatalogPdf/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/catalog-pdf', $package['id'] ?? null);

        $this->enablePlugin();
        foreach (['ext_catalog_pdf_settings', 'ext_catalog_pdf_generations'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/options', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $deniedGenerate = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [], $this->headers($viewer['access']));
        self::assertSame(403, $deniedGenerate['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertTrue($allowed['json']['data']['enabled']);
        self::assertSame(500, $allowed['json']['data']['max_products']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsValidationAndDisableGate(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $channel = 'settings-' . bin2hex(random_bytes(3));
        $this->seedCatalog($channel);

        $tooBig = $this->call('PUT', '/api/ext/siro/catalog-pdf/admin/settings', ['max_products' => 2001], $this->headers($admin['access'], $channel));
        self::assertSame(422, $tooBig['status']);
        $badFont = $this->call('PUT', '/api/ext/siro/catalog-pdf/admin/settings', ['font_regular_path' => '/nope/missing.ttf'], $this->headers($admin['access'], $channel));
        self::assertSame(422, $badFont['status']);

        $saved = $this->call('PUT', '/api/ext/siro/catalog-pdf/admin/settings', [
            'title' => 'Catalog Tết 2026', 'max_products' => 2, 'include_sku' => false,
        ], $this->headers($admin['access'], $channel));
        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertIsArray($saved['json']);
        self::assertSame('Catalog Tết 2026', $saved['json']['data']['title']);
        self::assertSame(2, $saved['json']['data']['max_products']);
        self::assertFalse($saved['json']['data']['include_sku']);

        // Settings cap truncates generation and says so.
        $generated = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [], $this->headers($admin['access'], $channel));
        self::assertSame(200, $generated['status']);
        self::assertSame('2', $generated['headers']['X-Catalog-Products'] ?? null);
        self::assertSame('1', $generated['headers']['X-Catalog-Truncated'] ?? null);

        $this->call('PUT', '/api/ext/siro/catalog-pdf/admin/settings', ['enabled' => false], $this->headers($admin['access'], $channel));
        $blocked = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [], $this->headers($admin['access'], $channel));
        self::assertSame(409, $blocked['status']);
    }

    public function testOptionsReportLiveCounts(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $channel = 'options-' . bin2hex(random_bytes(3));
        $categories = $this->seedCatalog($channel);

        $options = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/options', [], $this->headers($admin['access'], $channel), ['locale' => 'vi', 'currency' => 'VND']);
        self::assertSame(200, $options['status'], $options['body']);
        self::assertIsArray($options['json']);
        self::assertSame(3, $options['json']['data']['total_products']);
        $counts = [];
        foreach ($options['json']['data']['categories'] as $category) {
            $counts[$category['id']] = $category['product_count'];
        }
        // Parent count matches generate(): skin + its sunscreen child.
        self::assertSame(2, $counts[$categories['skin']] ?? null);
        self::assertSame(1, $counts[$categories['sun']] ?? null);
        self::assertSame(1, $counts[$categories['hair']] ?? null);

        // Unsupported locale is rejected by commerce-scope validation.
        $bad = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/options', [], $this->headers($admin['access'], $channel), ['locale' => 'fr', 'currency' => 'VND']);
        self::assertSame(400, $bad['status']);
    }

    public function testGenerateProducesRealPdfWithCoverTocAndCategories(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $channel = 'generate-' . bin2hex(random_bytes(3));
        $this->seedCatalog($channel);
        // Core rate USD->VND 25,000 so the USD-priced variant converts.
        Database::table('pricing_currency_rates')->insert([
            'id' => Ids::new(), 'base_currency' => 'USD', 'quote_currency' => 'VND',
            'rate_numerator' => 25000, 'rate_denominator' => 1, 'state' => 'active',
        ]);

        $generated = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [
            'locale' => 'vi', 'currency' => 'VND',
        ], $this->headers($admin['access'], $channel));
        self::assertSame(200, $generated['status'], $generated['body']);
        self::assertStringStartsWith('%PDF-1.4', $generated['body']);
        self::assertStringEndsWith("%%EOF\n", $generated['body']);
        self::assertSame('application/pdf', $generated['headers']['Content-Type'] ?? null);
        self::assertStringContainsString('attachment; filename="catalog-vi-vnd-', $generated['headers']['Content-Disposition'] ?? '');
        // cover + TOC + 3 category pages
        self::assertSame('5', $generated['headers']['X-Catalog-Pages'] ?? null);
        self::assertSame('3', $generated['headers']['X-Catalog-Products'] ?? null);
        self::assertSame('1', $generated['headers']['X-Catalog-Images-Embedded'] ?? null);
        self::assertSame('2', $generated['headers']['X-Catalog-Images-Failed'] ?? null); // remote + webp
        self::assertSame('0', $generated['headers']['X-Catalog-Prices-Unavailable'] ?? null);
        self::assertSame('0', $generated['headers']['X-Catalog-Missing-Glyphs'] ?? null);
        self::assertSame('0', $generated['headers']['X-Catalog-Truncated'] ?? null);
        // Embedded font + ToUnicode + outline + image XObject are present.
        self::assertStringContainsString('/CIDFontType2', $generated['body']);
        self::assertStringContainsString('/ToUnicode', $generated['body']);
        self::assertStringContainsString('/Type /Outlines', $generated['body']);
        self::assertStringContainsString('/Subtype /Image', $generated['body']);
        $this->assertXrefOffsetsValid($generated['body']);

        // Generation history records the same summary.
        $history = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/generations', [], $this->headers($admin['access'], $channel));
        self::assertSame(200, $history['status']);
        self::assertIsArray($history['json']);
        self::assertCount(1, $history['json']['data']['generations']);
        self::assertSame(3, $history['json']['data']['generations'][0]['product_count']);
        self::assertSame(5, $history['json']['data']['generations'][0]['page_count']);
        self::assertSame(strlen($generated['body']), $history['json']['data']['generations'][0]['byte_size']);

        $status = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/status', [], $this->headers($admin['access'], $channel));
        self::assertIsArray($status['json']);
        self::assertSame(1, $status['json']['data']['generations']);
        self::assertArrayHasKey('stats', $status['json']['data']);
    }

    public function testGenerateCategoryFilterIncludesSubcategoriesAndToggles(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $channel = 'filter-' . bin2hex(random_bytes(3));
        $categories = $this->seedCatalog($channel);

        // Parent category pulls in the subcategory product too.
        $generated = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [
            'category_id' => $categories['skin'],
            'include_image' => false,
            'include_price' => false,
        ], $this->headers($admin['access'], $channel));
        self::assertSame(200, $generated['status'], $generated['body']);
        self::assertSame('2', $generated['headers']['X-Catalog-Products'] ?? null);
        self::assertSame('0', $generated['headers']['X-Catalog-Images-Failed'] ?? null);
        self::assertSame('0', $generated['headers']['X-Catalog-Prices-Unavailable'] ?? null);
        // cover + TOC + 2 category groups (skin, sunscreen)
        self::assertSame('4', $generated['headers']['X-Catalog-Pages'] ?? null);

        $missing = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [
            'category_id' => 'no-such-category',
        ], $this->headers($admin['access'], $channel));
        self::assertSame(422, $missing['status']);

        $empty = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [
            'locale' => 'de', 'currency' => 'EUR',
        ], $this->headers($admin['access'], $channel));
        self::assertSame(422, $empty['status']);
    }

    public function testPriceUnavailableWithoutRateAndScopeIsolation(): void
    {
        $this->enablePlugin();
        $service = new CatalogPdfService();
        $channel = 'norate-' . bin2hex(random_bytes(3));
        $this->seedCatalog($channel);
        // No USD->VND rate may exist from another test on this channel's
        // data — rates are global, so remove any and restore afterwards.
        $existing = Database::connection()->query(
            "SELECT * FROM pricing_currency_rates WHERE base_currency = 'USD' AND quote_currency = 'VND'"
        );
        $rows = $existing instanceof \PDOStatement ? $existing->fetchAll(\PDO::FETCH_ASSOC) : [];
        Database::connection()->exec(
            "DELETE FROM pricing_currency_rates WHERE base_currency = 'USD' AND quote_currency = 'VND'"
        );
        try {
            $scope = new CommerceScope('default', $channel, 'vi', 'VND');
            $result = $service->generate($scope, []);
            self::assertSame(1, $result['generation']['prices_unavailable']);
            self::assertSame(3, $result['generation']['product_count']);
        } finally {
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $clean = [];
                    foreach ($row as $key => $value) {
                        if (is_string($key) && (is_string($value) || is_int($value) || $value === null)) {
                            $clean[$key] = $value;
                        }
                    }
                    Database::table('pricing_currency_rates')->insert($clean);
                }
            }
        }

        // Another channel sees none of these products.
        $other = new CommerceScope('default', 'elsewhere-' . bin2hex(random_bytes(3)), 'vi', 'VND');
        try {
            $service->generate($other, []);
            self::fail('empty scope should throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('No active products', $exception->getMessage());
        }
    }

    public function testMoneyFormattingAcrossLocalesAndCurrencies(): void
    {
        self::assertSame('249.000 ₫', CatalogPdfService::formatMoney(249000, 'VND', 'vi'));
        self::assertSame('$1,234.56', CatalogPdfService::formatMoney(123456, 'USD', 'en'));
        self::assertSame('1.234,56 €', CatalogPdfService::formatMoney(123456, 'EUR', 'de'));
        self::assertSame('¥15,500', CatalogPdfService::formatMoney(15500, 'JPY', 'ja'));
        self::assertSame('¥1,234.56', CatalogPdfService::formatMoney(123456, 'CNY', 'zh'));
        self::assertSame('$0.05', CatalogPdfService::formatMoney(5, 'USD', 'en'));
    }

    public function testOptionsCountsMembershipsAndArchivedCategoriesGroupAsUncategorized(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $channel = 'counts-' . bin2hex(random_bytes(3));
        $categories = $this->seedCatalog($channel);
        // Hair product also belongs to skin via membership: skin counts it
        // once, hair still counts it, total stays 3.
        $hairProduct = Database::connection()->query(
            "SELECT id FROM products WHERE channel_id = '" . $channel . "' AND category_id = '" . $categories['hair'] . "'"
        );
        $hairId = $hairProduct instanceof \PDOStatement ? (string) $hairProduct->fetchColumn() : '';
        Database::table('category_products')->insert([
            'category_id' => $categories['skin'], 'product_id' => $hairId, 'sort' => 0,
        ]);
        // Archived category: not offered, its product groups as Uncategorized.
        $archived = $this->seedCategory('Danh mục đã lưu trữ', null, 9);
        $stmt = Database::connection()->prepare('UPDATE categories SET archived_at = ? WHERE id = ?');
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $stmt->execute([date('Y-m-d H:i:s'), $archived]);
        $this->seedProduct('Sản phẩm mồ côi', ['channel' => $channel, 'category_id' => $archived]);

        $options = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/options', [], $this->headers($admin['access'], $channel));
        self::assertSame(200, $options['status'], $options['body']);
        self::assertIsArray($options['json']);
        self::assertSame(4, $options['json']['data']['total_products']);
        $counts = [];
        foreach ($options['json']['data']['categories'] as $category) {
            $counts[$category['id']] = $category['product_count'];
        }
        self::assertSame(3, $counts[$categories['skin']] ?? null);
        self::assertSame(1, $counts[$categories['hair']] ?? null);
        self::assertArrayNotHasKey($archived, $counts);

        $generated = $this->call('POST', '/api/ext/siro/catalog-pdf/admin/generate', [], $this->headers($admin['access'], $channel));
        self::assertSame(200, $generated['status'], $generated['body']);
        self::assertSame('4', $generated['headers']['X-Catalog-Products'] ?? null);
        // cover + TOC + skin + sunscreen + hair + uncategorized
        self::assertSame('6', $generated['headers']['X-Catalog-Pages'] ?? null);
    }

    public function testInactiveVariantsFutureRatesAndPartialPrices(): void
    {
        $this->enablePlugin();
        $service = new CatalogPdfService();
        $channel = 'variants-' . bin2hex(random_bytes(3));
        $product = $this->seedProduct('Áo thun', [
            'channel' => $channel, 'sku' => 'AO-ACTIVE', 'price_minor' => 200000,
        ]);
        // Cheaper archived variant must not set the printed price/SKU.
        Database::table('product_variants')->insert([
            'id' => Ids::new(), 'product_id' => $product, 'sku' => 'AO-OLD',
            'price_minor' => 1000, 'compare_price_minor' => null,
            'currency' => 'VND', 'status' => 'archived',
        ]);
        // Active EUR variant with only a future-dated rate: price range is
        // partial and must be counted, not silently understated.
        Database::table('product_variants')->insert([
            'id' => Ids::new(), 'product_id' => $product, 'sku' => 'AO-EUR',
            'price_minor' => 500, 'compare_price_minor' => null,
            'currency' => 'EUR', 'status' => 'active',
        ]);
        $rateId = Ids::new();
        Database::table('pricing_currency_rates')->insert([
            'id' => $rateId, 'base_currency' => 'EUR', 'quote_currency' => 'VND',
            'rate_numerator' => 27000, 'rate_denominator' => 1, 'state' => 'active',
            'effective_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        try {
            $result = $service->generate(new CommerceScope('default', $channel, 'vi', 'VND'), []);
            self::assertSame(1, $result['generation']['prices_unavailable']);
            self::assertStringStartsWith('%PDF-1.4', $result['bytes']);
        } finally {
            $stmt = Database::connection()->prepare('DELETE FROM pricing_currency_rates WHERE id = ?');
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$rateId]);
            }
        }
    }

    public function testMediaUploadImagesResolveAndPrivateStorageDoesNot(): void
    {
        $this->enablePlugin();
        $service = new CatalogPdfService();
        $channel = 'media-' . bin2hex(random_bytes(3));
        $png = base64_decode(substr($this->pngDataUri(), strlen('data:image/png;base64,')), true);
        self::assertIsString($png);
        $name = 'catalog-pdf-audit-' . bin2hex(random_bytes(4)) . '.png';
        $uploads = $this->basePath() . '/storage/app/uploads';
        $private = $this->basePath() . '/storage/app/digital-downloads';
        foreach ([$uploads, $private] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
        }
        file_put_contents($uploads . '/' . $name, $png);
        file_put_contents($private . '/' . $name, $png);
        try {
            $this->seedProduct('Ảnh media thật', [
                'channel' => $channel, 'image_url' => '/storage/uploads/' . $name,
            ]);
            $this->seedProduct('Ảnh riêng tư', [
                'channel' => $channel, 'image_url' => '/storage/digital-downloads/' . $name,
            ]);
            $fallback = $this->seedProduct('Ảnh dự phòng', [
                'channel' => $channel, 'image_url' => 'https://cdn.example.test/broken.jpg',
            ]);
            Database::table('product_images')->insert([
                'id' => Ids::new(), 'product_id' => $fallback,
                'url' => $this->pngDataUri(), 'alt' => 'fallback', 'sort' => 1,
            ]);
            $result = $service->generate(new CommerceScope('default', $channel, 'vi', 'VND'), []);
            // media upload + second-image fallback embed; private path does not.
            self::assertSame(2, $result['generation']['images_embedded']);
            self::assertSame(1, $result['generation']['images_failed']);
        } finally {
            @unlink($uploads . '/' . $name);
            @unlink($private . '/' . $name);
        }
    }

    public function testInjectionPayloadsNeverReachPdfOperators(): void
    {
        $this->enablePlugin();
        $service = new CatalogPdfService();
        $channel = 'inject-' . bin2hex(random_bytes(3));
        $category = $this->seedCategory('Cat ) /JavaScript (app.alert(1))', null, 1);
        $this->seedProduct('Evil ) >> /OpenAction << /S /JavaScript /JS (app.alert(1))', [
            'channel' => $channel,
            'category_id' => $category,
            'description' => '<script>alert(1)</script> Fish &amp; Chips &lt;b&gt;bold&lt;/b&gt;',
            'sku' => 'SKU-' . str_repeat('X', 58),
        ]);
        $result = $service->generate(new CommerceScope('default', $channel, 'vi', 'VND'), [
            'title' => 'Title ) /JavaScript (app.alert(2))',
        ]);
        self::assertStringStartsWith('%PDF-1.4', $result['bytes']);
        self::assertStringNotContainsString('/JavaScript', $result['bytes']);
        self::assertStringNotContainsString('app.alert', $result['bytes']);
        self::assertStringNotContainsString('<script>', $result['bytes']);
        self::assertStringNotContainsString('/OpenAction', $result['bytes']);
        $this->assertXrefOffsetsValid($result['bytes']);
    }

    public function testPdfWriterGuardsCjkWrapPngBombAndFontPaths(): void
    {
        $doc = new PdfDocument();
        $doc->addFont('regular', TrueTypeFont::load(
            $this->basePath() . '/app/Extensions/Siro/CatalogPdf/assets/DejaVuSans.ttf'
        ));
        // CJK wrap must not insert spaces between characters.
        $lines = $doc->wrap('regular', 11, '製品カタログ製品カタログ', 60, 2);
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            self::assertStringNotContainsString(' ', $line);
        }
        // Long descriptions ellipsize at maxLines.
        $lines = $doc->wrap('regular', 9, str_repeat('mô tả dài ', 800), 221, 3);
        self::assertCount(3, $lines);
        self::assertStringEndsWith('…', $lines[2]);

        // PNG whose IDAT inflates far beyond the declared raster is rejected.
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        $bomb = "\x89PNG\r\n\x1A\n"
            . $chunk('IHDR', pack('NNCCCCC', 10, 10, 8, 6, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat("\0", 20_000_000)))
            . $chunk('IEND', '');
        $page = $doc->newPage();
        self::assertFalse($doc->image($page, 0, 0, 100, 100, $bomb));

        // Device paths and oversized fonts fail at load, not mid-print.
        try {
            TrueTypeFont::load('/dev/zero');
            self::fail('/dev/zero must be rejected');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $big = tempnam(sys_get_temp_dir(), 'catalog-font-');
        self::assertIsString($big);
        try {
            $handle = fopen($big, 'wb');
            self::assertNotFalse($handle);
            fseek($handle, 33_554_432);
            fwrite($handle, 'x');
            fclose($handle);
            TrueTypeFont::load($big);
            self::fail('oversized font must be rejected');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        } finally {
            @unlink($big);
        }
    }

    public function testPanelLabelsFollowAdminLocale(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $settings = $this->call(
            'GET',
            '/api/ext/siro/catalog-pdf/admin/settings',
            [],
            $this->headers($admin['access'], 'web', 'de', 'EUR')
        );
        self::assertSame(200, $settings['status'], $settings['body']);
        self::assertIsArray($settings['json']);
        self::assertSame('Einstellung', $settings['json']['data']['table']['columns'][0]['label']);
        self::assertSame('Aktiviert', $settings['json']['data']['table']['rows'][0]['key']);
        self::assertSame('Ja', $settings['json']['data']['table']['rows'][0]['value']);
    }

    public function testTruncatedCopyNumberOrderJaZh(): void
    {
        $copy = (new \ReflectionClass(CatalogPdfService::class))->getConstant('COPY');
        self::assertIsArray($copy);
        // sprintf(shown, total): the shown count must come first in copy.
        self::assertStringStartsWith('最初の %d', $copy['ja']['truncated']);
        self::assertStringStartsWith('显示前 %d', $copy['zh']['truncated']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/CatalogPdf';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-pdf-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok'], (string) json_encode($pack));
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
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
        $this->call('PUT', '/api/ext/siro/catalog-pdf/admin/settings', ['title' => 'X'], $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(CatalogPdfExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
        $gone = $this->call('GET', '/api/ext/siro/catalog-pdf/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(CatalogPdfExtension::id(), true);
        foreach (['ext_catalog_pdf_settings', 'ext_catalog_pdf_generations'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }

    /** Every xref offset must point at its "N 0 obj" header. */
    private function assertXrefOffsetsValid(string $pdf): void
    {
        $xrefAt = strrpos($pdf, "\nxref\n");
        self::assertNotFalse($xrefAt);
        $lines = explode("\n", substr($pdf, $xrefAt + 6));
        // lines[0] = "0 <total>", then one entry per object incl. free head
        $total = (int) (explode(' ', $lines[0])[1] ?? 0);
        self::assertGreaterThan(5, $total);
        for ($i = 1; $i < $total; $i++) {
            // lines[1] is the free head entry; object $i sits at lines[$i + 1].
            $offset = (int) substr($lines[$i + 1], 0, 10);
            self::assertStringStartsWith($i . ' 0 obj', substr($pdf, $offset, strlen($i . ' 0 obj')), 'object ' . $i);
        }
    }
}
