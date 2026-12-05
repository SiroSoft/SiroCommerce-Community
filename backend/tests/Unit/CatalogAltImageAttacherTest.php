<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CatalogAltImageAttacher;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CatalogAltImageAttacherTest extends TestCase
{
    private string $publicRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->publicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-alt-images-' . bin2hex(random_bytes(6));
        if (!mkdir($this->publicRoot . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'b2c', 0775, true)) {
            throw new RuntimeException('Could not create temporary public root.');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->publicRoot);
        parent::tearDown();
    }

    public function testAttachIsIdempotentAndAddsAltAfterTheHighestSort(): void
    {
        $pdo = $this->database();
        $this->writeImage('jasmine-oolong-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('b2c-prod-22', 'Jasmine Oolong Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('b2c-prod-22-img-front', 'b2c-prod-22', '/catalog/b2c/jasmine-oolong-tea-front.svg', 'Jasmine Oolong Tea - front view', 0, 'image', 'image/svg+xml', 'gallery')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('b2c-prod-22-img-detail', 'b2c-prod-22', '/catalog/b2c/jasmine-oolong-tea-detail.svg', 'Jasmine Oolong Tea - detail view', 2, 'image', 'image/svg+xml', 'gallery')");

        $attacher = new CatalogAltImageAttacher();
        $first = $attacher->attach($pdo, $this->publicRoot);
        $second = $attacher->attach($pdo, $this->publicRoot);

        self::assertSame(1, $first['scanned']);
        self::assertSame(1, $first['inserted']);
        self::assertSame(0, $first['missing_file']);
        self::assertSame(0, $second['inserted']);
        self::assertSame(1, $second['existing']);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = 'b2c-prod-22' AND url = '/catalog/b2c/jasmine-oolong-tea-alt.webp'")->fetchColumn());

        $row = $pdo->query("SELECT alt, sort, type, mime_type, role FROM product_images WHERE product_id = 'b2c-prod-22' AND url = '/catalog/b2c/jasmine-oolong-tea-alt.webp'")->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('Jasmine Oolong Tea alternate view', $row['alt']);
        self::assertSame(3, (int) $row['sort']);
        self::assertSame('image', $row['type']);
        self::assertSame('image/webp', $row['mime_type']);
        self::assertSame('gallery', $row['role']);
    }

    public function testDryRunReportsWorkWithoutWritingRows(): void
    {
        $pdo = $this->database();
        $this->writeImage('dried-lotus-seed-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('b2c-prod-24', 'Dried Lotus Seed Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('b2c-prod-24-img-front', 'b2c-prod-24', '/catalog/b2c/dried-lotus-seed-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot, true);

        self::assertTrue($summary['dry_run']);
        self::assertSame(1, $summary['would_insert']);
        self::assertSame(0, $summary['inserted']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());
    }

    public function testMissingFileIsSkipped(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('b2c-prod-30', 'Gift Wrapping Service', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('b2c-prod-30-img-front', 'b2c-prod-30', '/catalog/b2c/gift-wrapping-service-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(1, $summary['scanned']);
        self::assertSame(0, $summary['inserted']);
        self::assertSame(1, $summary['missing_file']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());
    }

    public function testUnsafeImageUrlIsRejected(): void
    {
        $pdo = $this->database();
        $this->writeImage('jasmine-oolong-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('b2c-prod-22', 'Jasmine Oolong Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('b2c-prod-22-img-front', 'b2c-prod-22', '/catalog/b2c/../jasmine-oolong-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(0, $summary['inserted']);
        self::assertSame(1, $summary['unsafe_url']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());
    }

    public function testDuplicateFrontRowsAreScannedOnce(): void
    {
        $pdo = $this->database();
        $this->writeImage('tea-a');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('prod-dup', 'Dup Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-dup-img-1', 'prod-dup', '/catalog/b2c/tea-a-front.svg', 'Front A', 0, 'image', 'image/svg+xml', 'gallery')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-dup-img-2', 'prod-dup', '/catalog/b2c/tea-b-front.svg', 'Front B', 1, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(1, $summary['scanned']);
        self::assertSame(1, $summary['inserted']);
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = 'prod-dup' AND url = '/catalog/b2c/tea-b-alt.webp'")->fetchColumn());
    }

    public function testUppercaseFrontUrlCountsUnsafe(): void
    {
        // SQLite LIKE is ASCII case-insensitive, so the row passes the SQL
        // filter but fails the case-sensitive prefix check in slugFromFrontUrl.
        $pdo = $this->database();
        $this->writeImage('upper-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('prod-upper', 'Upper Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-upper-img-front', 'prod-upper', '/CATALOG/B2C/upper-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(1, $summary['scanned']);
        self::assertSame(1, $summary['unsafe_url']);
        self::assertSame(0, $summary['inserted']);
    }

    public function testNullNameRowIsSkipped(): void
    {
        $pdo = $this->database();
        $this->writeImage('nameless-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('prod-noname', NULL, 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-noname-img-front', 'prod-noname', '/catalog/b2c/nameless-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(0, $summary['scanned']);
        self::assertSame(0, $summary['inserted']);
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());
    }

    public function testLongProductIdHashesImageId(): void
    {
        $pdo = $this->database();
        $this->writeImage('long-id-tea');
        $productId = '0123456789abcdefghijklmnop'; // 26 chars: candidate is 34 > 26
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('$productId', 'Long Id Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('$productId-img-front', '$productId', '/catalog/b2c/long-id-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(1, $summary['inserted']);
        $expectedId = 'alt-' . substr(hash('sha256', $productId . '|long-id-tea'), 0, 22);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE id = '$expectedId' AND url = '/catalog/b2c/long-id-tea-alt.webp'")->fetchColumn());
    }

    public function testCollidingImageIdFallsBackToHash(): void
    {
        $pdo = $this->database();
        $this->writeImage('collide-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('prod-a', 'Collide Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-a-img-front', 'prod-a', '/catalog/b2c/collide-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");
        // The natural candidate id is already owned by another product.
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-a-img-alt', 'prod-other', '/catalog/b2c/other-alt.webp', 'Other', 0, 'image', 'image/svg+xml', 'gallery')");

        $summary = (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);

        self::assertSame(1, $summary['inserted']);
        $expectedId = 'alt-' . substr(hash('sha256', 'prod-a|collide-tea|prod-a-img-alt'), 0, 22);
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE id = '$expectedId' AND product_id = 'prod-a'")->fetchColumn());
    }

    public function testMissingPublicRootThrows(): void
    {
        $pdo = $this->database();
        try {
            (new CatalogAltImageAttacher())->attach($pdo, '/nonexistent/siro-public-root', false, true);
            self::fail('Expected RuntimeException for a missing public directory');
        } catch (RuntimeException $e) {
            self::assertSame('Storefront public directory not found: /nonexistent/siro-public-root', $e->getMessage());
        }
    }

    public function testUnreadableImagesThrow(): void
    {
        // A silent-mode PDO with no tables: query() returns false instead
        // of throwing, which is the only way frontImageRows' guard fires.
        // (This PHP build defaults new PDO handles to ERRMODE_EXCEPTION,
        // so the silent mode must be set explicitly.)
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        try {
            (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot, false, false);
            self::fail('Expected RuntimeException for unreadable product images');
        } catch (RuntimeException $e) {
            self::assertSame('Could not read product images.', $e->getMessage());
        }
    }

    public function testInsertFailureRollsBackAndRethrows(): void
    {
        $pdo = $this->database();
        $this->writeImage('rollback-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('prod-b', 'Rollback Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-b-img-front', 'prod-b', '/catalog/b2c/rollback-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");
        // Both the natural candidate and its hash fallback are taken, so
        // the insert violates the primary key inside attach()'s transaction.
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-b-img-alt', 'prod-other', '/catalog/b2c/other-alt.webp', 'Other', 0, 'image', 'image/svg+xml', 'gallery')");
        $fallbackId = 'alt-' . substr(hash('sha256', 'prod-b|rollback-tea|prod-b-img-alt'), 0, 22);
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('$fallbackId', 'prod-other', '/catalog/b2c/other2-alt.webp', 'Other2', 0, 'image', 'image/svg+xml', 'gallery')");

        try {
            (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);
            self::fail('Expected PDOException from the colliding insert');
        } catch (\PDOException $e) {
            self::assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = 'prod-b' AND url = '/catalog/b2c/rollback-tea-alt.webp'")->fetchColumn());
        // The pre-existing rows (committed before attach) survive the rollback.
        self::assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn());
    }

    public function testRollbackFailureDoesNotMaskOriginalError(): void
    {
        $pdo = new RollbackThrowingPDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE products (id TEXT PRIMARY KEY, name TEXT, status TEXT)');
        $pdo->exec('CREATE TABLE product_images (id TEXT PRIMARY KEY, product_id TEXT, url TEXT, alt TEXT, sort INTEGER, type TEXT, mime_type TEXT, role TEXT, created_at TEXT, updated_at TEXT)');
        $this->writeImage('rollback2-tea');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('prod-c', 'Rollback2 Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-c-img-front', 'prod-c', '/catalog/b2c/rollback2-tea-front.svg', 'Front', 0, 'image', 'image/svg+xml', 'gallery')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('prod-c-img-alt', 'prod-other', '/catalog/b2c/other-alt.webp', 'Other', 0, 'image', 'image/svg+xml', 'gallery')");
        $fallbackId = 'alt-' . substr(hash('sha256', 'prod-c|rollback2-tea|prod-c-img-alt'), 0, 22);
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('$fallbackId', 'prod-other', '/catalog/b2c/other2-alt.webp', 'Other2', 0, 'image', 'image/svg+xml', 'gallery')");

        try {
            (new CatalogAltImageAttacher())->attach($pdo, $this->publicRoot);
            self::fail('Expected the original PDOException, not the rollback failure');
        } catch (\PDOException $e) {
            self::assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
            self::assertStringNotContainsString('rollback boom', $e->getMessage());
        }
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE products (id TEXT PRIMARY KEY, name TEXT, status TEXT)');
        $pdo->exec('CREATE TABLE product_images (id TEXT PRIMARY KEY, product_id TEXT, url TEXT, alt TEXT, sort INTEGER, type TEXT, mime_type TEXT, role TEXT, created_at TEXT, updated_at TEXT)');
        return $pdo;
    }

    private function writeImage(string $slug): void
    {
        file_put_contents(
            $this->publicRoot . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'b2c' . DIRECTORY_SEPARATOR . $slug . '-alt.webp',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 900 1100"></svg>'
        );
    }

    private function removeDirectory(string $directory): void
    {
        if ($directory === '' || !is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}

/** PDO whose rollBack() always fails, to prove attach() surfaces the original error. */
final class RollbackThrowingPDO extends PDO
{
    public function rollBack(): bool
    {
        throw new \PDOException('rollback boom');
    }
}
