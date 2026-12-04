<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Application\CatalogCompletenessService;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\UploadedFile;
use Tests\TestCase;

/**
 * CatalogCompletenessService gap coverage: the addMedia/addUploadedMedia
 * guards, bulkImport's non-object row, and the import-failure catch.
 *
 * The bulk of addUploadedMedia (MIME/size/storage/derivatives, lines
 * 90-129) is NOT coverable in CLI: UploadedFile::isValid() requires
 * is_uploaded_file(), which is always false for fabricated files in a
 * CLI process — the same limitation as MediaLibraryController::store().
 * A fabricated file is pinned below to throw 'Invalid uploaded file'.
 */
final class CatalogCompletenessServiceTest extends TestCase
{
    private CatalogCompletenessService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->service = Container::getInstance()->make(CatalogCompletenessService::class);
    }

    public function testAddMediaRejectsInvalidProductId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid product id');
        $this->service->addMedia('bad id!', ['url' => 'https://example.com/a.jpg']);
    }

    public function testAddUploadedMediaRejectsInvalidProductId(): void
    {
        $file = new UploadedFile(['name' => 'a.png', 'tmp_name' => __FILE__, 'type' => 'image/png', 'size' => 1, 'error' => UPLOAD_ERR_OK]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid product id');
        $this->service->addUploadedMedia('bad id!', $file);
    }

    public function testAddUploadedMediaRejectsFabricatedFileInCli(): void
    {
        // is_uploaded_file() is false for every fabricated file under CLI,
        // so even a well-formed PNG can never pass isValid() here.
        $png = sys_get_temp_dir() . '/siro-cat-test-' . uniqid() . '.png';
        file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        try {
            $file = new UploadedFile(['name' => 'a.png', 'tmp_name' => $png, 'type' => 'image/png', 'size' => (int) filesize($png), 'error' => UPLOAD_ERR_OK]);
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Invalid uploaded file');
            $this->service->addUploadedMedia('prod-1', $file);
        } finally {
            @unlink($png);
        }
    }

    public function testAddMediaRejectsNonHttpUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Media URL must be an http(s) URL');
        $this->service->addMedia('prod-1', ['url' => 'ftp://example.com/a.jpg']);
    }

    public function testRemoveMediaDeletesAndReturnsNullForMissing(): void
    {
        (new \App\Repositories\ProductRepository())->store(['id' => 'catalog-media-1', 'name' => 'Shirt', 'slug' => 'catalog-media-1', 'status' => 'draft']);
        $media = $this->service->addMedia('catalog-media-1', ['url' => 'https://cdn.test/shirt.jpg']);
        $removed = $this->service->removeMedia('catalog-media-1', (string) $media['id']);
        self::assertNotNull($removed);
        self::assertSame($media['id'], $removed['id']);
        self::assertNull(\App\Models\ProductImage::query()->where('id', (string) $media['id'])->first());
        self::assertNull($this->service->removeMedia('catalog-media-1', (string) $media['id']));
    }

    public function testReorderMediaReordersImages(): void
    {
        (new \App\Repositories\ProductRepository())->store(['id' => 'catalog-media-2', 'name' => 'Shirt', 'slug' => 'catalog-media-2', 'status' => 'draft']);
        $first = $this->service->addMedia('catalog-media-2', ['url' => 'https://cdn.test/one.jpg']);
        $second = $this->service->addMedia('catalog-media-2', ['url' => 'https://cdn.test/two.jpg']);
        $this->service->reorderMedia('catalog-media-2', [(string) $second['id'], (string) $first['id']]);
        $ordered = \App\Models\ProductImage::query()->where('product_id', 'catalog-media-2')->orderBy('sort')->get();
        self::assertSame((string) $second['id'], (string) $ordered[0]->toArray()['id']);
        self::assertSame((string) $first['id'], (string) $ordered[1]->toArray()['id']);
    }

    public function testAddVariantHappyAndGuards(): void
    {
        (new \App\Repositories\ProductRepository())->store(['id' => 'catalog-variant-1', 'name' => 'Shirt', 'slug' => 'catalog-variant-1', 'status' => 'draft']);
        $option = $this->service->addOption('catalog-variant-1', ['name' => 'Size']);
        $value = $this->service->addOptionValue('catalog-variant-1', (string) $option['id'], ['value' => 'M']);
        $variant = $this->service->addVariant('catalog-variant-1', [
            'sku' => 'SHIRT-M', 'option_value_ids' => [(string) $value['id']], 'price_minor' => 50000,
        ]);
        self::assertSame('SHIRT-M', $variant['sku']);
        self::assertNotNull(\App\Models\ProductVariant::query()->where('id', (string) $variant['id'])->first());

        $this->expectException(\InvalidArgumentException::class);
        $this->service->addVariant('catalog-variant-1', ['sku' => '', 'option_value_ids' => []]);
    }

    public function testAddVariantRejectsDuplicateAndForeignOptionValues(): void
    {
        (new \App\Repositories\ProductRepository())->store(['id' => 'catalog-variant-2', 'name' => 'Shirt', 'slug' => 'catalog-variant-2', 'status' => 'draft']);
        (new \App\Repositories\ProductRepository())->store(['id' => 'catalog-variant-3', 'name' => 'Pants', 'slug' => 'catalog-variant-3', 'status' => 'draft']);
        $option = $this->service->addOption('catalog-variant-2', ['name' => 'Size']);
        $value = $this->service->addOptionValue('catalog-variant-2', (string) $option['id'], ['value' => 'M']);
        $foreign = $this->service->addOption('catalog-variant-3', ['name' => 'Size']);
        $foreignValue = $this->service->addOptionValue('catalog-variant-3', (string) $foreign['id'], ['value' => 'L']);

        try {
            $this->service->addVariant('catalog-variant-2', ['sku' => 'X1', 'option_value_ids' => [(string) $value['id'], (string) $value['id']]]);
            self::fail('duplicate option values must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Variant option values must be unique', $e->getMessage());
        }
        try {
            $this->service->addVariant('catalog-variant-2', ['sku' => 'X2', 'option_value_ids' => [(string) $foreignValue['id']]]);
            self::fail('foreign option values must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Variant option value does not belong to product', $e->getMessage());
        }
        $this->service->addVariant('catalog-variant-2', ['sku' => 'SHIRT-M', 'option_value_ids' => [(string) $value['id']], 'price_minor' => 50000]);
        try {
            $this->service->addVariant('catalog-variant-2', ['sku' => 'SHIRT-M2', 'option_value_ids' => [(string) $value['id']], 'price_minor' => 50000]);
            self::fail('duplicate combination must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Variant combination already exists', $e->getMessage());
        }
    }

    public function testBulkImportRejectsNonObjectRow(): void
    {
        $result = $this->service->bulkImport(['not-an-array']);
        self::assertSame(0, $result['imported']);
        self::assertSame([['row' => 1, 'errors' => ['Row must be an object']]], $result['errors']);
    }

    public function testBulkImportReportsImportFailureInsteadOfThrowing(): void
    {
        // productBySlug (SELECT) must keep working while importProduct
        // (INSERT) fails: an INSERT trigger aborts the insert only.
        Database::connection()->exec("CREATE TRIGGER trg_fail_product_insert BEFORE INSERT ON products BEGIN SELECT RAISE(ABORT, 'insert boom'); END");
        try {
            $result = $this->service->bulkImport([['name' => 'Trigger Product', 'slug' => 'trigger-product', 'price_minor' => 1000]]);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS trg_fail_product_insert');
        }
        self::assertSame(0, $result['imported']);
        self::assertCount(1, $result['errors']);
        self::assertSame(1, $result['errors'][0]['row']);
        self::assertStringContainsString('insert boom', $result['errors'][0]['errors'][0]);
    }

    public function testBulkImportHappyPathPersistsProduct(): void
    {
        $result = $this->service->bulkImport([['name' => 'Imported Widget', 'slug' => 'imported-widget', 'price_minor' => 25000]]);
        self::assertSame(1, $result['imported']);
        self::assertSame([], $result['errors']);
        $rows = Database::select('SELECT name, slug, status FROM products WHERE slug = ?', ['imported-widget']);
        self::assertCount(1, $rows);
        self::assertSame('Imported Widget', $rows[0]['name']);
        self::assertSame('draft', $rows[0]['status']);
    }
}
