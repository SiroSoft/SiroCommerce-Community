<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CatalogTransferController;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** CatalogTransferController — catalog import/export + product CSV endpoints. */
final class CatalogTransferControllerTest extends TestCase
{
    private CatalogTransferController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->controller = Container::getInstance()->make(CatalogTransferController::class);
    }

    private function req(array $body = [], array $headers = [], array $query = []): Request
    {
        return new Request('POST', '/catalog/transfer', $query, $headers, $body);
    }

    private static function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    private function seedProduct(string $name = 'Widget', string $slug = 'widget'): string
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id, 'name' => $name, 'slug' => $slug, 'status' => 'active',
            'type' => 'simple', 'store_id' => 'default', 'channel_id' => 'default',
            'locale' => 'en', 'currency' => 'VND', 'archived_at' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private const CSV_HEADER = "sku,name,slug,status,price_minor,compare_price_minor,stock,description,category,min_tier,allow_backorder,is_preorder\n";

    private function importProductsReq(string $csv, string $key = 'csv-1', array $query = []): Response
    {
        return $this->controller->importProducts($this->req(
            ['csv' => $csv],
            array_merge(self::scopeHeaders(), ['Idempotency-Key' => $key]),
            $query,
        ));
    }

    // ------------------------------------------------------------------ import

    public function testImportJsonlHappyValidateOnlyAndReplay(): void
    {
        $source = '{"schema_version":1,"record":{"name":"Widget","slug":"widget","status":"active","store_id":"default","channel_id":"default","locale":"en","currency":"VND"}}' . "\n";

        $dry = $this->controller->import($this->req(
            ['format' => 'jsonl', 'source' => $source, 'validate_only' => true],
            self::scopeHeaders(),
        ));
        self::assertSame(200, $dry->statusCode(), (string) json_encode($dry->payload()));
        $dryData = self::data($dry);
        self::assertSame(1, (int) $dryData['rows_seen']);
        self::assertSame(0, (int) $dryData['rows_imported']);
        self::assertTrue((bool) $dryData['validate_only']);
        self::assertSame([], $dryData['errors']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM products')->fetchColumn());

        $real = $this->controller->import($this->req(
            ['format' => 'jsonl', 'source' => $source],
            self::scopeHeaders(),
        ));
        self::assertSame(200, $real->statusCode(), (string) json_encode($real->payload()));
        self::assertSame(1, (int) self::data($real)['rows_imported']);
        self::assertFalse((bool) self::data($real)['replayed']);

        $replay = $this->controller->import($this->req(
            ['format' => 'jsonl', 'source' => $source],
            self::scopeHeaders(),
        ));
        self::assertSame(200, $replay->statusCode());
        self::assertTrue((bool) self::data($replay)['replayed']);
        self::assertSame(1, (int) self::data($replay)['rows_imported']);
    }

    public function testImportCsvHappyAndRowErrors(): void
    {
        $source = "name,slug,status\nWidget,widget,active\n";
        $ok = $this->controller->import($this->req(
            ['format' => 'csv', 'source' => $source],
            self::scopeHeaders(),
        ));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame(1, (int) self::data($ok)['rows_imported']);

        $bad = $this->controller->import($this->req(
            ['format' => 'jsonl', 'source' => '{"record":{"slug":"no-name"}}' . "\n"],
            self::scopeHeaders(),
        ));
        self::assertSame(200, $bad->statusCode());
        self::assertSame(0, (int) self::data($bad)['rows_imported']);
        self::assertSame('name is required', self::data($bad)['errors'][0]['errors'][0]);
    }

    public function testImportBadFormatAndMissingScope(): void
    {
        $badFormat = $this->controller->import($this->req(
            ['format' => 'xml', 'source' => 'x'],
            self::scopeHeaders(),
        ));
        self::assertSame(422, $badFormat->statusCode());
        self::assertStringContainsString('Catalog format must be jsonl or csv', (string) $badFormat->payload()['message']);

        $noScope = $this->controller->import($this->req(['format' => 'jsonl', 'source' => '{}']));
        self::assertSame(400, $noScope->statusCode());
    }

    // ------------------------------------------------------------------ export

    public function testExportJsonlAndCsv(): void
    {
        $this->seedProduct();

        $jsonl = $this->controller->export($this->req([], self::scopeHeaders(), ['format' => 'jsonl']));
        self::assertSame(200, $jsonl->statusCode());
        self::assertSame('jsonl', self::data($jsonl)['format']);
        self::assertSame(1, (int) self::data($jsonl)['schema_version']);
        self::assertStringContainsString('"name":"Widget"', (string) self::data($jsonl)['content']);

        $csv = $this->controller->export($this->req([], self::scopeHeaders(), ['format' => 'csv']));
        self::assertSame(200, $csv->statusCode());
        self::assertSame('csv', self::data($csv)['format']);
        self::assertStringStartsWith("name,slug,status,type,store_id,channel_id,locale,currency,description,tags_json\n", (string) self::data($csv)['content']);
        self::assertStringContainsString('Widget', (string) self::data($csv)['content']);
    }

    public function testExportBadFormatAndMissingScope(): void
    {
        $badFormat = $this->controller->export($this->req([], self::scopeHeaders(), ['format' => 'xml']));
        self::assertSame(422, $badFormat->statusCode());
        self::assertStringContainsString('Catalog format must be jsonl or csv', (string) $badFormat->payload()['message']);

        $noScope = $this->controller->export($this->req());
        self::assertSame(400, $noScope->statusCode());
    }

    // ------------------------------------------------------------ exportProducts

    public function testExportProductsMissingScopeReturns400(): void
    {
        $response = $this->controller->exportProducts($this->req());
        self::assertSame(400, $response->statusCode());
    }

    // ------------------------------------------------------------ importProducts

    public function testImportProductsNoCsvAndMissingScope(): void
    {
        $noCsv = $this->controller->importProducts($this->req(
            [],
            array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'csv-nocsv']),
        ));
        self::assertSame(422, $noCsv->statusCode());
        self::assertStringContainsString('Provide a CSV file upload or a csv string', (string) $noCsv->payload()['message']);

        $noScope = $this->controller->importProducts($this->req(
            ['csv' => self::CSV_HEADER],
            ['Idempotency-Key' => 'csv-noscope'],
        ));
        self::assertSame(400, $noScope->statusCode());
    }

    public function testImportProductsOversizeAndEmptyCsv(): void
    {
        $big = $this->importProductsReq(str_repeat('x', 2 * 1024 * 1024 + 1), 'csv-big');
        self::assertSame(422, $big->statusCode());
        self::assertStringContainsString('CSV exceeds the 2MB limit', (string) $big->payload()['message']);

        $empty = $this->importProductsReq('', 'csv-empty');
        self::assertSame(422, $empty->statusCode());
        self::assertStringContainsString('CSV content is required', (string) $empty->payload()['message']);
    }

    public function testImportProductsInvalidFileUpload(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv');
        self::assertIsString($tmp);
        file_put_contents($tmp, "sku,name\nSKU-1,One\n");
        $savedServer = $_SERVER;
        $savedFiles = $_FILES;
        $savedPost = $_POST;
        $savedGet = $_GET;
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/api/admin/products/import';
            $_SERVER['CONTENT_TYPE'] = 'multipart/form-data; boundary=----test';
            $_SERVER['HTTP_X_STORE_ID'] = 'default';
            $_SERVER['HTTP_X_CHANNEL_ID'] = 'default';
            $_SERVER['HTTP_X_LOCALE'] = 'en';
            $_SERVER['HTTP_X_CURRENCY'] = 'VND';
            $_SERVER['HTTP_IDEMPOTENCY_KEY'] = 'csv-file-1';
            $_FILES = ['file' => [
                'name' => 'products.csv', 'type' => 'text/csv',
                'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 123,
            ]];
            $_POST = [];
            $_GET = [];
            // In CLI, is_uploaded_file() is always false, so the upload is
            // reported invalid before the size/content branches run.
            $response = $this->controller->importProducts(Request::fromGlobals());
            self::assertSame(422, $response->statusCode());
            self::assertStringContainsString('Uploaded CSV file is invalid', (string) $response->payload()['message']);
        } finally {
            $_SERVER = $savedServer;
            $_FILES = $savedFiles;
            $_POST = $savedPost;
            $_GET = $savedGet;
            @unlink($tmp);
        }
    }

    public function testImportProductsRowErrors(): void
    {
        // Bad boolean field → per-row error entry.
        $badBool = $this->importProductsReq(
            self::CSV_HEADER . "SKU-BOOL,Bool Product,bool-product,active,100,,1,, , ,maybe,\n",
            'csv-bool',
        );
        self::assertSame(200, $badBool->statusCode());
        self::assertSame('allow_backorder must be a boolean (1/0)', self::data($badBool)['errors'][0]['error']);

        // Duplicate SKU inside one file → error entry, first row still imports.
        $dupe = $this->importProductsReq(
            self::CSV_HEADER . "SKU-DUP,First,dup-one,active,100,,1,,,,,\nSKU-DUP,Second,dup-two,active,100,,1,,,,,\n",
            'csv-dupe',
        );
        self::assertSame(200, $dupe->statusCode());
        self::assertSame(1, (int) self::data($dupe)['created']);
        self::assertSame('sku is duplicated in this import', self::data($dupe)['errors'][0]['error']);
    }

    public function testImportProductsSlugConflictAndSuffix(): void
    {
        $seed = $this->importProductsReq(
            self::CSV_HEADER . "SKU-A,Product A,slug-a,active,100,,1,,,,,\nSKU-B,Product B,slug-b,active,100,,1,,,,,\n",
            'csv-seed-slugs',
        );
        self::assertSame(200, $seed->statusCode());
        self::assertSame(2, (int) self::data($seed)['created']);

        // Updating B to A's slug → per-row 'slug already exists' error.
        $conflict = $this->importProductsReq(
            self::CSV_HEADER . "SKU-B,Product B,slug-a,active,100,,1,,,,,\n",
            'csv-slug-conflict',
        );
        self::assertSame(200, $conflict->statusCode());
        self::assertSame('slug already exists: slug-a', self::data($conflict)['errors'][0]['error']);

        // A new SKU with a taken slug gets a suffixed slug instead.
        $suffixed = $this->importProductsReq(
            self::CSV_HEADER . "SKU-C,Product C,slug-a,active,100,,1,,,,,\n",
            'csv-slug-suffix',
        );
        self::assertSame(200, $suffixed->statusCode());
        self::assertSame(1, (int) self::data($suffixed)['created']);
        $slug = Database::connection()->query("SELECT slug FROM products WHERE name = 'Product C'")->fetchColumn();
        self::assertSame('slug-a-2', $slug);
    }
}
