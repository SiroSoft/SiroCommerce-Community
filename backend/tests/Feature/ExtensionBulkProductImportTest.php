<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\BulkProductImport\BulkImportReader;
use App\Extensions\Siro\BulkProductImport\BulkImportService;
use App\Extensions\Siro\BulkProductImport\BulkImportValues;
use App\Extensions\Siro\BulkProductImport\Extension as BulkImportExtension;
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
use Siro\Core\UploadedFile;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/bulk-product-import: CSV/XLSX preview + column mapping, dry-run
 * purity, batched jobs with progress/resume, upsert-by-SKU idempotency,
 * modes, per-row errors with partial success, locale money parsing,
 * category/brand resolution, image URL guards, encoding/delimiter
 * tolerance, zip-bomb refusal, error report escaping, auth matrix,
 * packaging/QIT, disable/uninstall.
 */
final class ExtensionBulkProductImportTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(BulkImportExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        $this->tmpFiles = [];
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
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = [], ?string $uploadContents = null, string $uploadName = 'products.csv'): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
        if ($uploadContents !== null) {
            $tmp = tempnam(sys_get_temp_dir(), 'bulk-upload-');
            self::assertIsString($tmp);
            file_put_contents($tmp, $uploadContents);
            $this->tmpFiles[] = $tmp;
            $ref = new \ReflectionProperty(Request::class, 'uploadedFiles');
            $ref->setAccessible(true);
            $ref->setValue($request, ['file' => new UploadedFile([
                'name' => $uploadName, 'tmp_name' => $tmp, 'type' => 'text/csv',
                'size' => strlen($uploadContents), 'error' => UPLOAD_ERR_OK,
            ])]);
        }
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

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'bulk-import-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'bulk-import', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $locale = 'vi', string $currency = 'VND'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => $locale,
            'X-Currency' => $currency,
            'Idempotency-Key' => 'bulk-import-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'vi',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'bulk-import-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new BulkImportExtension())->manifest()));
        $service->enable(BulkImportExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    private function scope(string $locale = 'vi', string $currency = 'VND'): CommerceScope
    {
        return new CommerceScope('default', 'web', $locale, $currency);
    }

    /** @return array<string, string> */
    private function mapping(): array
    {
        return [
            '0' => 'sku', '1' => 'name', '2' => 'price', '3' => 'compare_at_price',
            '4' => 'stock', '5' => 'description', '6' => 'category', '7' => 'brand',
            '8' => 'image_url', '9' => 'status', '10' => 'tags', '11' => 'weight_g',
            '12' => 'attributes',
        ];
    }

    private function sampleCsv(): string
    {
        return "sku,name,price,compare_at_price,stock,description,category,brand,image_url,status,tags,weight_g,attributes\n"
            . "AO-001,Áo thun cotton,199.000,249.000,120,Áo thun thoáng mát,thoi-trang,,https://cdn.example.com/ao.jpg,active,\"cotton, basic\",180,color=Trắng; size=M\n"
            . "MUG-002,Ceramic mug,129000,,40,Stoneware mug,home-living,,,draft,kitchen,320,material=Ceramic\n";
    }

    /** @return array<string, mixed>|null */
    private function productBySku(string $sku): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT p.*, v.id AS variant_id, v.price_minor, v.compare_price_minor, v.currency, v.weight_g '
            . 'FROM products p JOIN product_variants v ON v.product_id = p.id WHERE UPPER(v.sku) = ? LIMIT 1'
        );
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $stmt->execute([strtoupper($sku)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function countRows(string $table): int
    {
        $stmt = Database::connection()->query('SELECT COUNT(*) FROM ' . $table);
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        return (int) $stmt->fetchColumn();
    }

    /** Run a job to completion in small batches, asserting progress moves. */
    private function runJob(BulkImportService $service, string $jobId, int $batch = 1): array
    {
        $job = $service->processJob($this->scope(), $jobId, $batch);
        $guard = 0;
        while (in_array($job['status'], ['queued', 'running'], true) && $guard++ < 50) {
            $job = $service->processJob($this->scope(), $jobId, $batch);
        }
        return $job;
    }

    public function testManifestAndMigrationDeclareScopedBulkImport(): void
    {
        self::assertContains(BulkImportExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new BulkImportExtension())->manifest();
        self::assertSame('siro/bulk-product-import', $manifest['id']);
        self::assertSame(['bulk-product-import:read', 'bulk-product-import:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261207010001_create_ext_bulk_product_import.php', $manifest['migrations'][0]);
        self::assertSame('admin/jobs', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][1]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/BulkProductImport/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/bulk-product-import', $package['id'] ?? null);

        // rows_json must never regress to TEXT: MySQL caps TEXT at
        // 65,535 bytes, which a 500-row sheet already exceeds.
        $migration = file_get_contents(
            $this->basePath() . '/app/Extensions/Siro/BulkProductImport/migrations/20261207010001_create_ext_bulk_product_import.php'
        );
        self::assertIsString($migration);
        self::assertStringContainsString('->json(\'rows_json\')', $migration);
        self::assertStringNotContainsString('->text(\'rows_json\')', $migration);

        $this->enablePlugin();
        $statement = Database::connection()->query('SELECT * FROM ext_bulk_import_jobs LIMIT 0');
        self::assertNotFalse($statement);
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/bulk-product-import/admin/jobs', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/bulk-product-import/admin/jobs', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $marketer = $this->token('marketer');
        $marketerDenied = $this->call('GET', '/api/ext/siro/bulk-product-import/admin/status', [], $this->headers($marketer['access']));
        self::assertSame(403, $marketerDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/bulk-product-import/admin/jobs', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertSame([], $allowed['json']['data']['jobs']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testPreviewSuggestsMappingFromVietnameseHeaders(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $csv = "\xEF\xBB\xBFMã sản phẩm;Tên sản phẩm;Giá bán;Tồn kho;Danh mục;Trạng thái;Ghi chú riêng\n"
            . "SP-1;Áo thun;199.000;10;thoi-trang;active;hello\n";
        $preview = $service->preview($this->scope(), 'san-pham.csv', $csv);
        self::assertSame('csv', $preview['format']);
        self::assertSame(1, $preview['total_rows']);
        self::assertSame('sku', $preview['suggested_mapping']['0']);
        self::assertSame('name', $preview['suggested_mapping']['1']);
        self::assertSame('price', $preview['suggested_mapping']['2']);
        self::assertSame('stock', $preview['suggested_mapping']['3']);
        self::assertSame('category', $preview['suggested_mapping']['4']);
        self::assertSame('status', $preview['suggested_mapping']['5']);
        self::assertNull($preview['suggested_mapping']['6']);
        self::assertNull($preview['previous_job']);
        self::assertSame('Áo thun', $preview['sample_rows'][0][1]);
        // Preview writes nothing.
        self::assertSame(0, $this->countRows('products'));
        self::assertSame(0, $this->countRows('ext_bulk_import_jobs'));
    }

    public function testDryRunValidatesWithoutWritingAnything(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $report = $service->validate($this->scope(), 'products.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        self::assertTrue($report['dry_run']);
        self::assertSame(2, $report['created']);
        self::assertSame(0, $report['failed']);
        $warnings = array_filter($report['issues'], static fn (array $i): bool => $i['level'] === 'warning');
        self::assertNotEmpty($warnings, 'missing categories are reported as would-create warnings');
        // Absolutely no writes: no products, variants, categories or jobs.
        self::assertSame(0, $this->countRows('products'));
        self::assertSame(0, $this->countRows('product_variants'));
        self::assertSame(0, $this->countRows('categories'));
        self::assertSame(0, $this->countRows('ext_bulk_import_jobs'));
    }

    public function testImportCreatesProductsAndRerunIsIdempotent(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $job = $service->createJob($this->scope(), 'admin@test.local', 'products.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        self::assertSame('queued', $job['status']);
        self::assertSame(2, $job['total_rows']);

        $done = $this->runJob($service, $job['id'], 1);
        self::assertSame('completed', $done['status']);
        self::assertSame(100, $done['progress_percent']);
        self::assertSame(2, $done['created_count']);
        self::assertSame(0, $done['failed_count']);

        $ao = $this->productBySku('AO-001');
        self::assertIsArray($ao);
        self::assertSame('Áo thun cotton', $ao['name']);
        self::assertSame('active', $ao['status']);
        self::assertSame('published', $ao['publish_state']);
        self::assertSame(199000, (int) $ao['price_minor']);
        self::assertSame(249000, (int) $ao['compare_price_minor']);
        self::assertSame('VND', $ao['currency']);
        self::assertSame(180, (int) $ao['weight_g']);
        self::assertNotEmpty($ao['category_id']);
        $stock = Database::connection()->query(
            "SELECT on_hand FROM inventory_items WHERE variant_id = '" . $ao['variant_id'] . "'"
        );
        self::assertInstanceOf(\PDOStatement::class, $stock);
        self::assertSame(120, (int) $stock->fetchColumn());
        $images = Database::connection()->query(
            "SELECT url FROM product_images WHERE product_id = '" . $ao['id'] . "'"
        );
        self::assertInstanceOf(\PDOStatement::class, $images);
        self::assertSame(['https://cdn.example.com/ao.jpg'], $images->fetchAll(\PDO::FETCH_COLUMN));
        $attrs = Database::connection()->query(
            "SELECT code, value FROM product_attributes WHERE product_id = '" . $ao['id'] . "' ORDER BY code"
        );
        self::assertInstanceOf(\PDOStatement::class, $attrs);
        self::assertSame(
            [['code' => 'color', 'value' => 'Trắng'], ['code' => 'size', 'value' => 'M']],
            $attrs->fetchAll(\PDO::FETCH_ASSOC),
        );

        // Re-running the identical file: everything skipped, no duplicates.
        $again = $service->createJob($this->scope(), 'admin@test.local', 'products.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        $preview = $service->preview($this->scope(), 'products.csv', $this->sampleCsv());
        self::assertIsArray($preview['previous_job']);
        $doneAgain = $this->runJob($service, $again['id'], 10);
        self::assertSame('completed', $doneAgain['status']);
        self::assertSame(0, $doneAgain['created_count']);
        self::assertSame(0, $doneAgain['updated_count']);
        self::assertSame(2, $doneAgain['skipped_count']);
        self::assertSame(2, $this->countRows('products'));
        self::assertSame(2, $this->countRows('product_variants'));
    }

    public function testUpdateChangesOnlyProvidedFields(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $job = $service->createJob($this->scope(), 'a@b.c', 'p.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        $this->runJob($service, $job['id'], 10);

        $update = "sku,name,price,compare_at_price,stock,description,category,brand,image_url,status,tags,weight_g,attributes\n"
            . "AO-001,,179.000,,90,,,,,draft,,,\n";
        $job2 = $service->createJob($this->scope(), 'a@b.c', 'u.csv', $update, $this->mapping(), []);
        $done = $this->runJob($service, $job2['id'], 10);
        self::assertSame(1, $done['updated_count']);
        $ao = $this->productBySku('AO-001');
        self::assertIsArray($ao);
        self::assertSame('Áo thun cotton', $ao['name'], 'empty name cell keeps the current name');
        self::assertSame(179000, (int) $ao['price_minor']);
        self::assertSame(249000, (int) $ao['compare_price_minor'], 'empty compare cell keeps the current value');
        self::assertSame('draft', $ao['status']);
        self::assertSame('draft', $ao['publish_state']);
        $stock = Database::connection()->query(
            "SELECT on_hand FROM inventory_items WHERE variant_id = '" . $ao['variant_id'] . "'"
        );
        self::assertInstanceOf(\PDOStatement::class, $stock);
        self::assertSame(90, (int) $stock->fetchColumn());
    }

    public function testPartialFailureImportsGoodRowsAndReportsBadOnes(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $row = static fn (array $cells): string => implode(',', array_pad($cells, 13, '')) . "\n";
        $csv = "sku,name,price,compare_at_price,stock,description,category,brand,image_url,status,tags,weight_g,attributes\n"
            . $row(['GOOD-1', 'Good product', '100000', '', '5', '', '', '', '', 'active'])
            . $row(['BAD-PRICE', 'Bad price', '-5000', '', '5', '', '', '', '', 'active'])
            . $row(['BAD-STOCK', 'Bad stock', '100000', '', '-3', '', '', '', '', 'active'])
            . $row(['BAD-CAT', 'Bad category', '100000', '', '5', '', 'no-such-category', '', '', 'active'])
            . $row(['GOOD-1', 'Duplicate sku', '100000', '', '5', '', '', '', '', 'active'])
            . $row(['', 'Missing sku', '100000', '', '5', '', '', '', '', 'active'])
            . $row(['BAD-IMG', 'Bad image', '100000', '', '5', '', '', '', 'http://127.0.0.1/admin', 'active'])
            . $row(['BAD-COMPARE', 'Compare below price', '100000', '90000', '5', '', '', '', '', 'active'])
            . $row(['GOOD-2', 'Another good', '200000', '', '7', '', '', '', '', 'draft']);
        $job = $service->createJob($this->scope(), 'a@b.c', 'mixed.csv', $csv, $this->mapping(), []);
        $done = $this->runJob($service, $job['id'], 3);
        self::assertSame('completed_with_errors', $done['status']);
        self::assertSame(2, $done['created_count']);
        self::assertSame(7, $done['failed_count']);
        self::assertNotNull($this->productBySku('GOOD-1'));
        self::assertNotNull($this->productBySku('GOOD-2'));
        self::assertNull($this->productBySku('BAD-PRICE'));

        $detail = $service->job($this->scope(), $job['id']);
        self::assertIsArray($detail);
        $messages = implode(' | ', array_column($detail['issues'], 'message'));
        self::assertStringContainsString('duplicated in this file', $messages);
        self::assertStringContainsString('category not found', $messages);
        self::assertStringContainsString('private or reserved IP', $messages);
        self::assertStringContainsString('compare_at_price must be greater', $messages);

        $report = $service->errorReportCsv($this->scope(), $job['id']);
        self::assertStringStartsWith("\xEF\xBB\xBF", $report);
        self::assertStringContainsString('BAD-PRICE', $report);
        self::assertStringContainsString('row,sku,level,field,message', $report);
    }

    public function testModesCreateOnlyAndUpdateOnly(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $job = $service->createJob($this->scope(), 'a@b.c', 'p.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        $this->runJob($service, $job['id'], 10);

        $createOnly = $service->validate($this->scope(), 'p.csv', $this->sampleCsv(), $this->mapping(), [
            'mode' => 'create_only', 'create_missing_categories' => true,
        ]);
        self::assertSame(2, $createOnly['skipped']);
        self::assertSame(0, $createOnly['created']);

        $newCsv = "sku,name,price\nNEW-1,New product,50000\n";
        $updateOnly = $service->validate($this->scope(), 'n.csv', $newCsv, ['0' => 'sku', '1' => 'name', '2' => 'price'], [
            'mode' => 'update_only',
        ]);
        self::assertSame(1, $updateOnly['skipped']);
        self::assertSame(0, $updateOnly['created']);
    }

    public function testSkuOwnedByAnotherScopeIsRefused(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $job = $service->createJob($this->scope(), 'a@b.c', 'p.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        $this->runJob($service, $job['id'], 10);

        $usd = new CommerceScope('default', 'web', 'en', 'USD');
        $report = $service->validate($usd, 'p.csv', "sku,name,price\nAO-001,Hijack,10.00\n", [
            '0' => 'sku', '1' => 'name', '2' => 'price',
        ], []);
        self::assertSame(1, $report['failed']);
        self::assertStringContainsString('another store/channel', $report['issues'][0]['message']);
    }

    public function testMoneyParsingMatrix(): void
    {
        $cases = [
            // [raw, currency, locale, expected minor]
            ['199000', 'VND', 'vi', 199000],
            ['199.000', 'VND', 'vi', 199000],
            ['1.299.000', 'VND', 'vi', 1299000],
            ['1,299,000', 'VND', 'en', 1299000],
            ['1.299.000₫', 'VND', 'vi', 1299000],
            ['₫1.299.000', 'VND', 'vi', 1299000],
            ['19.99', 'USD', 'en', 1999],
            ['19,99', 'EUR', 'de', 1999],
            ['19,99', 'USD', 'en', 1999],
            ['19.99', 'USD', 'vi', 1999],
            ['1,299.50', 'USD', 'en', 129950],
            ['1.299,50', 'EUR', 'de', 129950],
            ['1,299', 'USD', 'en', 129900],
            ['1.299', 'EUR', 'de', 129900],
            ['$19.99', 'USD', 'en', 1999],
            ['19.9', 'USD', 'en', 1990],
            ['0', 'USD', 'en', 0],
            ['0.00', 'USD', 'en', 0],
            ['1299000.00', 'VND', 'vi', 1299000],
            ['12 990', 'JPY', 'ja', 12990],
        ];
        foreach ($cases as [$raw, $currency, $locale, $expected]) {
            self::assertSame(
                $expected,
                BulkImportValues::parseMoney($raw, $currency, $locale),
                $raw . ' ' . $currency . '/' . $locale,
            );
        }
        $bad = [
            ['-5', 'USD', 'en'],
            ['19.999', 'USD', 'en'],
            ['1.29.000', 'VND', 'vi'],
            ['abc', 'USD', 'en'],
            ['1e5', 'USD', 'en'],
            ['19,999', 'EUR', 'de'],
            ['', 'USD', 'en'],
            ['9999999999999', 'USD', 'en'],
        ];
        foreach ($bad as [$raw, $currency, $locale]) {
            try {
                BulkImportValues::parseMoney($raw, $currency, $locale);
                self::fail('Expected rejection: ' . $raw);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertSame(1000, BulkImportValues::parseCount('1.000', 'stock', 1000000));
        self::assertSame(1000, BulkImportValues::parseCount('1,000', 'stock', 1000000));
        self::assertSame(100, BulkImportValues::parseCount('100.0', 'stock', 1000000));
    }

    public function testImageUrlGuards(): void
    {
        $good = [
            'https://cdn.example.com/a.jpg',
            'http://example.com/a.jpg',
            '/catalog/a.jpg',
            'https://8.8.8.8/a.jpg',
            'http://134744072/a.jpg', // 8.8.8.8 as a single number
            'http://8.8.2056/a.jpg', // 8.8.8.8 short form
            'https://[2606:4700:4700::1111]/a.jpg',
            'https://[::ffff:8.8.8.8]/a.jpg',
            'https://123.example.com/a.jpg',
        ];
        foreach ($good as $url) {
            self::assertSame($url, BulkImportValues::validateImageUrl($url));
        }
        $bad = [
            'javascript:alert(1)',
            'data:image/png;base64,AAAA',
            'file:///etc/passwd',
            '//evil.example.com/a.jpg',
            'https://user:pass@example.com/a.jpg',
            'https://example.com:8080/a.jpg',
            'http://localhost/a.jpg',
            'http://127.0.0.1/a.jpg',
            'http://10.0.0.5/a.jpg',
            'http://192.168.1.1/a.jpg',
            'http://[::1]/a.jpg',
            'http://2130706433/a.jpg',
            'http://0x7f000001/a.jpg',
            // inet_aton spellings browsers resolve to 127.0.0.1:
            'http://127.1/a.jpg',
            'http://0177.0.0.1/a.jpg',
            'http://0x7f.1/a.jpg',
            'http://[::ffff:127.0.0.1]/a.jpg',
            'http://[::ffff:7f00:1]/a.jpg',
            'http://127.0.0.1./a.jpg',
            'http://localhost./a.jpg',
            'http://%31%32%37.0.0.1/a.jpg',
            'http://100.64.0.1/a.jpg', // CGNAT
            'http://[64:ff9b::7f00:1]/a.jpg', // NAT64 embedding 127.0.0.1
            'http://[2002:7f00:1::]/a.jpg', // 6to4 embedding 127.0.0.1
            'http://[ff02::1]/a.jpg', // IPv6 multicast
            'http://256.0.0.1/a.jpg', // numeric but out of range
            'http://1.2.3.4.5/a.jpg', // numeric tail, too many parts
            'https://printer.local/a.jpg',
            'https://db.internal/a.jpg',
        ];
        foreach ($bad as $url) {
            try {
                BulkImportValues::validateImageUrl($url);
                self::fail('Expected rejection: ' . $url);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCsvEncodingsAndDelimiters(): void
    {
        $this->enablePlugin();
        $reader = new BulkImportReader();
        // UTF-16LE with BOM (Excel "Unicode text").
        $utf16 = "\xFF\xFE" . mb_convert_encoding("sku\tname\tprice\nSP-1\tÁo thun\t199000\n", 'UTF-16LE', 'UTF-8');
        $parsed = $reader->parse('a.csv', $utf16);
        self::assertSame(['sku', 'name', 'price'], $parsed['headers']);
        self::assertSame('Áo thun', $parsed['rows'][0]['cells'][1]);

        // Windows-1258 legacy Vietnamese bytes.
        $legacy = iconv('UTF-8', 'CP1258', "sku,name,price\nSP-2,Áo dài,299000\n");
        self::assertIsString($legacy);
        $parsedLegacy = $reader->parse('b.csv', $legacy);
        self::assertSame('Áo dài', $parsedLegacy['rows'][0]['cells'][1]);

        // Quoted multiline + pipe delimiter.
        $piped = "sku|name|description\nSP-3|Mug|\"line one\nline two\"\n";
        $parsedPiped = $reader->parse('c.csv', $piped);
        self::assertSame("line one\nline two", $parsedPiped['rows'][0]['cells'][2]);
    }

    public function testXlsxRoundTripAndZipBombRefusal(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $template = $service->templateXlsx();
        self::assertStringStartsWith("PK\x03\x04", $template);
        $preview = $service->preview($this->scope(), 'template.xlsx', $template);
        self::assertSame('xlsx', $preview['format']);
        self::assertSame(2, $preview['total_rows']);
        self::assertSame('sku', $preview['suggested_mapping']['0']);

        $job = $service->createJob($this->scope(), 'a@b.c', 'template.xlsx', $template, $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        $done = $this->runJob($service, $job['id'], 10);
        self::assertSame('completed', $done['status'], (string) json_encode($done));
        self::assertSame(2, $done['created_count']);
        self::assertNotNull($this->productBySku('AO-THUN-001'));

        // Zip bomb: a tiny archive expanding far beyond the caps.
        $tmp = tempnam(sys_get_temp_dir(), 'bulk-bomb-');
        self::assertIsString($tmp);
        $this->tmpFiles[] = $tmp;
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tmp, \ZipArchive::OVERWRITE));
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('A', 60 * 1024 * 1024));
        $zip->close();
        $bomb = file_get_contents($tmp);
        self::assertIsString($bomb);
        try {
            (new BulkImportReader())->parse('bomb.xlsx', $bomb);
            self::fail('Expected zip bomb refusal');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('oversized', $exception->getMessage());
        }

        // Legacy .xls magic is refused with guidance.
        try {
            (new BulkImportReader())->parse('old.xls', "\xD0\xCF\x11\xE0" . str_repeat("\0", 100));
            self::fail('Expected .xls refusal');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('.xlsx or .csv', $exception->getMessage());
        }
    }

    public function testBatchProgressCancelAndResumeFromHistory(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $rows = ["sku,name,price,stock"];
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = 'BATCH-' . $i . ',Product ' . $i . ',100000,' . $i;
        }
        $csv = implode("\n", $rows) . "\n";
        $mapping = ['0' => 'sku', '1' => 'name', '2' => 'price', '3' => 'stock'];
        $job = $service->createJob($this->scope(), 'a@b.c', 'batch.csv', $csv, $mapping, []);

        $first = $service->processJob($this->scope(), $job['id'], 2);
        self::assertSame('running', $first['status']);
        self::assertSame(2, $first['processed_rows']);
        self::assertSame(40, $first['progress_percent']);
        self::assertSame(2, $first['created_count']);

        // History lists the in-flight job; another scope cannot see it.
        $history = $service->jobs($this->scope());
        self::assertSame(1, $history['total']);
        $otherScope = new CommerceScope('other-store', 'web', 'vi', 'VND');
        self::assertNull($service->job($otherScope, $job['id']));

        $done = $this->runJob($service, $job['id'], 2);
        self::assertSame('completed', $done['status']);
        self::assertSame(5, $done['created_count']);
        // Processing a finished job is a no-op returning the final state.
        $again = $service->processJob($this->scope(), $job['id'], 2);
        self::assertSame('completed', $again['status']);
        self::assertSame(5, $again['processed_rows']);

        // Cancel stops a queued job; delete then removes it.
        $job2 = $service->createJob($this->scope(), 'a@b.c', 'batch.csv', $csv, $mapping, []);
        $cancelled = $service->cancelJob($this->scope(), $job2['id']);
        self::assertSame('cancelled', $cancelled['status']);
        $deleted = $service->deleteJob($this->scope(), $job2['id']);
        self::assertTrue($deleted['deleted']);
        self::assertNull($service->job($this->scope(), $job2['id']));
    }

    public function testErrorReportEscapesFormulaInjection(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        // Formula payloads in the header, the SKU cell and a name cell:
        // every written report cell must be escaped, not just the
        // original row cells.
        $csv = "=cmd,name,price\n=EVIL,\"=2+5+cmd|' /C calc'!A0\",not-a-price\n";
        $job = $service->createJob($this->scope(), 'a@b.c', 'evil.csv', $csv, [
            '0' => 'sku', '1' => 'name', '2' => 'price',
        ], []);
        $this->runJob($service, $job['id'], 10);
        $report = $service->errorReportCsv($this->scope(), $job['id']);
        self::assertStringContainsString("'=cmd", $report, 'header cell escaped');
        self::assertStringContainsString("'=EVIL", $report, 'sku cell escaped');
        self::assertStringContainsString("'=2+5", $report, 'original cell escaped');
        self::assertStringNotContainsString(',=2+5', $report);
        self::assertStringNotContainsString(',=EVIL', $report);
        self::assertStringNotContainsString(',=cmd', $report);
        // Field/message cells go through the same escaper.
        self::assertSame("'=cmd", BulkImportValues::csvCell('=cmd'));
        self::assertSame("' +cmd", BulkImportValues::csvCell(' +cmd'));
        self::assertSame("'@cmd", BulkImportValues::csvCell('@cmd'));
        self::assertSame('plain', BulkImportValues::csvCell('plain'));
    }

    public function testArchivedAndTooDeepTaxonomyAreRowErrorsNotSilentNulls(): void
    {
        $this->enablePlugin();
        $db = Database::connection();
        $now = date('Y-m-d H:i:s');
        $db->prepare('INSERT INTO categories (id, parent_id, name, slug, sort, archived_at) VALUES (?, NULL, ?, ?, 0, ?)')
            ->execute(['cat-old-archived', 'Old Cat', 'old-cat', $now]);
        $db->prepare('INSERT INTO categories (id, parent_id, name, slug, sort) VALUES (?, NULL, ?, ?, 0)')
            ->execute(['cat-parent', 'Parent', 'parent']);
        $db->prepare('INSERT INTO categories (id, parent_id, name, slug, sort, archived_at) VALUES (?, ?, ?, ?, 0, ?)')
            ->execute(['cat-old-child', 'cat-parent', 'Old Child', 'old-child', $now]);
        $db->prepare('INSERT INTO brands (id, name, slug, archived_at) VALUES (?, ?, ?, ?)')
            ->execute(['brand-old-archived', 'Old Brand', 'old-brand', $now]);

        $service = new BulkImportService();
        $csv = "sku,name,price,category,brand\n"
            . "ARCH-CAT,One,1000,old-cat,\n"
            . "ARCH-BRAND,Two,1000,,old-brand\n"
            . "DEEP,Three,1000,A > B > C > D > E > F,\n"
            . "ARCH-CHILD,Four,1000,Parent > Old Child,\n"
            . "GOOD,Five,1000,Brand New Cat,Brand New Brand\n";
        $mapping = ['0' => 'sku', '1' => 'name', '2' => 'price', '3' => 'category', '4' => 'brand'];
        $settings = ['create_missing_categories' => true];

        // Dry-run must not promise "will be created" for rows the
        // import cannot honour.
        $dry = $service->validate($this->scope(), 'tax.csv', $csv, $mapping, $settings);
        self::assertSame(1, $dry['created'], (string) json_encode($dry));
        self::assertSame(4, $dry['failed']);
        $messages = implode("\n", array_column($dry['issues'], 'message'));
        self::assertStringContainsString('category is archived: old-cat', $messages);
        self::assertStringContainsString('brand is archived: old-brand', $messages);
        self::assertStringContainsString('category path has more than 5 levels', $messages);
        self::assertStringContainsString('category is archived: Old Child', $messages);
        self::assertStringContainsString('category will be created: Brand New Cat', $messages);
        self::assertSame(3, $this->countRows('categories'), 'dry-run creates no taxonomy');
        self::assertSame(0, $this->countRows('products'));

        // Archived stays "archived" (not "not found") without
        // create-missing too.
        $dryStrict = $service->validate($this->scope(), 'tax.csv', $csv, $mapping, []);
        $strictMessages = implode("\n", array_column($dryStrict['issues'], 'message'));
        self::assertStringContainsString('category is archived: old-cat', $strictMessages);
        self::assertStringContainsString('brand is archived: old-brand', $strictMessages);

        // Import: the four bad rows fail outright — no product with a
        // silently-NULL category/brand — and the good row imports
        // with its created taxonomy attached.
        $job = $service->createJob($this->scope(), 'a@b.c', 'tax.csv', $csv, $mapping, $settings);
        $done = $this->runJob($service, $job['id'], 2);
        self::assertSame('completed_with_errors', $done['status'], (string) json_encode($done));
        self::assertSame(1, $done['created_count']);
        self::assertSame(4, $done['failed_count']);
        foreach (['ARCH-CAT', 'ARCH-BRAND', 'DEEP', 'ARCH-CHILD'] as $sku) {
            self::assertNull($this->productBySku($sku), $sku . ' must not import');
        }
        $good = $this->productBySku('GOOD');
        self::assertNotNull($good);
        self::assertNotEmpty($good['category_id'] ?? null);
        self::assertNotEmpty($good['brand_id'] ?? null);

        // Updating an existing product onto an archived category
        // fails the row and leaves the product untouched.
        $updateCsv = "sku,name,price,category\nGOOD,Five,1000,old-cat\n";
        $updateJob = $service->createJob($this->scope(), 'a@b.c', 'tax2.csv', $updateCsv, [
            '0' => 'sku', '1' => 'name', '2' => 'price', '3' => 'category',
        ], $settings);
        $updateDone = $this->runJob($service, $updateJob['id'], 10);
        self::assertSame(1, $updateDone['failed_count']);
        $after = $this->productBySku('GOOD');
        self::assertNotNull($after);
        self::assertSame($good['category_id'], $after['category_id']);
    }

    public function testDuplicateExplicitSlugInFileFailsConsistently(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $csv = "sku,name,slug,price\n"
            . "SLUG-1,One,same-slug,1000\n"
            . "SLUG-2,Two,same-slug,1000\n"
            . "SLUG-3,Three,other-slug,1000\n";
        $mapping = ['0' => 'sku', '1' => 'name', '2' => 'slug', '3' => 'price'];

        $dry = $service->validate($this->scope(), 'slugs.csv', $csv, $mapping, []);
        self::assertSame(2, $dry['created'], (string) json_encode($dry));
        self::assertSame(1, $dry['failed']);
        $messages = implode("\n", array_column($dry['issues'], 'message'));
        self::assertStringContainsString('slug is duplicated in this file (first seen on row 2): same-slug', $messages);

        // Batch size 1: the duplicate is in a later batch than the
        // first claim, exactly where seen-slug state must survive.
        $job = $service->createJob($this->scope(), 'a@b.c', 'slugs.csv', $csv, $mapping, []);
        $done = $this->runJob($service, $job['id'], 1);
        self::assertSame(2, $done['created_count'], (string) json_encode($done));
        self::assertSame(1, $done['failed_count']);
        self::assertNull($this->productBySku('SLUG-2'));
        $first = $this->productBySku('SLUG-1');
        self::assertNotNull($first);
        self::assertSame('same-slug', $first['slug']);
    }

    public function testLargeJobBeyondTextLimitCreatesAndProcesses(): void
    {
        // Regression for the TEXT rows_json ceiling: on MySQL this
        // job's stored sheet is far beyond 65,535 bytes, so creating
        // and processing it proves the JSON column end to end. Run
        // under TEST_DB_DRIVER=mysql for the real-MySQL gate.
        $this->enablePlugin();
        $service = new BulkImportService();
        $rows = ['sku,name,price,stock,description'];
        for ($i = 1; $i <= 1200; $i++) {
            $rows[] = 'BULK-' . $i . ',Product ' . $i . ',100000,5,' . str_repeat('durable description ', 4) . $i;
        }
        $csv = implode("\n", $rows) . "\n";
        $job = $service->createJob($this->scope(), 'a@b.c', 'large.csv', $csv, [
            '0' => 'sku', '1' => 'name', '2' => 'price', '3' => 'stock', '4' => 'description',
        ], []);
        self::assertSame(1200, $job['total_rows']);

        $stmt = Database::connection()->prepare('SELECT LENGTH(rows_json) FROM ext_bulk_import_jobs WHERE id = ?');
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $stmt->execute([$job['id']]);
        self::assertGreaterThan(65535, (int) $stmt->fetchColumn(), 'stored sheet exceeds the old TEXT ceiling');

        if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $type = Database::connection()->query(
                "SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME = 'ext_bulk_import_jobs' AND COLUMN_NAME = 'rows_json'"
            );
            self::assertInstanceOf(\PDOStatement::class, $type);
            self::assertSame('json', $type->fetchColumn());
        }

        $done = $service->processJob($this->scope(), $job['id'], 1000);
        self::assertSame(1000, $done['processed_rows']);
        $done = $service->processJob($this->scope(), $job['id'], 1000);
        self::assertSame('completed', $done['status'], (string) json_encode($done));
        self::assertSame(1200, $done['created_count']);
        self::assertSame(0, $done['failed_count']);
        self::assertSame(1200, $this->countRows('products'));
    }

    public function testMappingAndFileValidation(): void
    {
        $this->enablePlugin();
        $service = new BulkImportService();
        $csv = "sku,name,price\nSP-1,Name,1000\n";
        try {
            $service->validate($this->scope(), 'a.csv', $csv, ['1' => 'name'], []);
            self::fail('Expected missing sku mapping refusal');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('sku', $exception->getMessage());
        }
        try {
            $service->validate($this->scope(), 'a.csv', $csv, ['0' => 'sku', '1' => 'sku'], []);
            self::fail('Expected duplicate mapping refusal');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('more than once', $exception->getMessage());
        }
        try {
            $service->preview($this->scope(), 'a.csv', '');
            self::fail('Expected empty file refusal');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('empty', $exception->getMessage());
        }
        try {
            $service->preview($this->scope(), 'a.csv', str_repeat('x', BulkImportReader::MAX_BYTES + 1));
            self::fail('Expected oversize refusal');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('2MB', $exception->getMessage());
        }
    }

    public function testHttpContractEndToEnd(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $base = '/api/ext/siro/bulk-product-import';

        $template = $this->call('GET', $base . '/admin/template', [], $this->headers($admin['access']));
        self::assertSame(200, $template['status']);
        self::assertStringContainsString('sku,name,price', $template['raw']);

        $preview = $this->call('POST', $base . '/admin/preview', ['content' => $this->sampleCsv(), 'filename' => 'products.csv'], $this->headers($admin['access']));
        self::assertSame(200, $preview['status'], $preview['raw']);
        self::assertSame(2, $preview['json']['data']['total_rows']);

        $body = [
            'content' => $this->sampleCsv(),
            'filename' => 'products.csv',
            'mapping' => (string) json_encode($this->mapping()),
            'settings' => (string) json_encode(['create_missing_categories' => true]),
        ];
        $validate = $this->call('POST', $base . '/admin/validate', $body, $this->headers($admin['access']));
        self::assertSame(200, $validate['status'], $validate['raw']);
        self::assertSame(2, $validate['json']['data']['created']);
        self::assertSame(0, $this->countRows('products'));

        $created = $this->call('POST', $base . '/admin/jobs', $body, $this->headers($admin['access']));
        self::assertSame(201, $created['status'], $created['raw']);
        $jobId = $created['json']['data']['id'];
        self::assertIsString($jobId);

        $processed = $this->call('POST', $base . '/admin/jobs/' . $jobId . '/process', ['batch_size' => 1], $this->headers($admin['access']));
        self::assertSame(200, $processed['status'], $processed['raw']);
        self::assertSame(1, $processed['json']['data']['processed_rows']);
        $processed = $this->call('POST', $base . '/admin/jobs/' . $jobId . '/process', ['batch_size' => 10], $this->headers($admin['access']));
        self::assertSame('completed', $processed['json']['data']['status']);

        $jobs = $this->call('GET', $base . '/admin/jobs', [], $this->headers($admin['access']));
        self::assertSame(200, $jobs['status']);
        self::assertArrayHasKey('table', $jobs['json']['data']);
        self::assertSame(1, $jobs['json']['data']['total']);

        $status = $this->call('GET', $base . '/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $status['status']);
        self::assertSame(1, $status['json']['data']['jobs_total']);
        self::assertArrayHasKey('table', $status['json']['data']);

        $missing = $this->call('GET', $base . '/admin/jobs/nope', [], $this->headers($admin['access']));
        self::assertSame(404, $missing['status']);

        $noFile = $this->call('POST', $base . '/admin/preview', [], $this->headers($admin['access']));
        self::assertSame(422, $noFile['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/BulkProductImport';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bulk-import-' . bin2hex(random_bytes(4)) . '.zip';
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
        $service = new BulkImportService();
        $job = $service->createJob($this->scope(), 'a@b.c', 'p.csv', $this->sampleCsv(), $this->mapping(), [
            'create_missing_categories' => true,
        ]);
        $this->runJob($service, $job['id'], 10);
        self::assertSame(2, $this->countRows('products'));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(BulkImportExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
        $gone = $this->call('GET', '/api/ext/siro/bulk-product-import/admin/jobs', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(BulkImportExtension::id(), true);
        self::assertSame([], $this->tableNamesLike('ext_bulk_import_jobs'));
        // Imported catalog data is core data and survives uninstall.
        self::assertSame(2, $this->countRows('products'));
    }
}
