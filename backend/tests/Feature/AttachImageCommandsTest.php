<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\AttachAltProductImagesCommand;
use App\Console\Commands\AttachWebpProductImagesCommand;
use PDO;
use Tests\TestCase;

/**
 * The attach commands boot a real App from their basePath, so each test
 * builds a minimal fake app root: a config/database.php pointing at a
 * throwaway sqlite file, plus the storefront public tree the attachers
 * read. App::boot reconfigures the shared Database connection; TestCase
 * purges + reconfigures it again in tearDown/setUp.
 */
final class AttachImageCommandsTest extends TestCase
{
    private string $root = '';

    private string $basePath = '';

    private string $dbFile = '';

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeDirectory($this->root);
        }
        parent::tearDown();
    }

    public function testAttachAltInsertsAlternateFrame(): void
    {
        $this->buildRoot(withAltFile: true, withWebp: false, seedAltRow: false);
        [$code, $output] = $this->runCommand(new AttachAltProductImagesCommand($this->basePath), []);

        self::assertSame(0, $code);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('PASS', $decoded['status'] ?? null);
        self::assertSame(1, $decoded['inserted'] ?? null);
        self::assertSame(1, $this->countAltRows());
    }

    public function testAttachAltDryRunReportsWithoutWriting(): void
    {
        $this->buildRoot(withAltFile: true, withWebp: false, seedAltRow: false);
        [$code, $output] = $this->runCommand(new AttachAltProductImagesCommand($this->basePath), ['--dry-run']);

        self::assertSame(0, $code);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['dry_run'] ?? false);
        self::assertSame(1, $decoded['would_insert'] ?? null);
        self::assertSame(0, $decoded['inserted'] ?? null);
        self::assertSame(0, $this->countAltRows());
    }

    public function testAttachAltForceWorksWithoutPublicDir(): void
    {
        $this->buildRoot(withAltFile: false, withWebp: false, withPublicDir: false, seedAltRow: false);
        [$code, $output] = $this->runCommand(new AttachAltProductImagesCommand($this->basePath), ['--force']);

        self::assertSame(0, $code);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame(1, $decoded['inserted'] ?? null);
    }

    public function testAttachAltMissingPublicDirReturnsOne(): void
    {
        $this->buildRoot(withAltFile: false, withWebp: false, withPublicDir: false);
        [$code, $output] = $this->runCommand(new AttachAltProductImagesCommand($this->basePath), []);

        self::assertSame(1, $code);
        self::assertStringContainsString('Storefront public directory not found', $output);
    }

    public function testAttachWebpRepointsSvgUrls(): void
    {
        $this->buildRoot(withAltFile: false, withWebp: true);
        [$code, $output] = $this->runCommand(new AttachWebpProductImagesCommand($this->basePath), []);

        self::assertSame(0, $code);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('PASS', $decoded['status'] ?? null);
        self::assertSame(2, $decoded['updated'] ?? null);
        self::assertSame('/catalog/b2c/jasmine-oolong-tea-front.webp', $this->urlFor('img-front'));
        self::assertSame('/catalog/b2c/jasmine-oolong-tea-alt.webp', $this->urlFor('img-alt'));
    }

    public function testAttachWebpHealsBareSlugRowsToFrontPhoto(): void
    {
        $this->buildRoot(withAltFile: false, withWebp: true);
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Legacy bare-slug rows: the .svg is the flat illustration, the
        // .webp an earlier heal produced does not ship. Both must land on
        // the real -front photo; angle webp rows stay put.
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('img-bare-svg', 'b2c-prod-22', '/catalog/b2c/jasmine-oolong-tea.svg', 'Bare', 2, 'image', 'image/svg+xml', 'gallery')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('img-bare-webp', 'b2c-prod-22', '/catalog/b2c/jasmine-oolong-tea.webp', 'Bare webp', 3, 'image', 'image/webp', 'gallery')");
        [$code, $output] = $this->runCommand(new AttachWebpProductImagesCommand($this->basePath), []);
        self::assertSame(0, $code);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('/catalog/b2c/jasmine-oolong-tea-front.webp', $this->urlFor('img-bare-svg'));
        self::assertSame('/catalog/b2c/jasmine-oolong-tea-front.webp', $this->urlFor('img-bare-webp'));
        self::assertSame('/catalog/b2c/jasmine-oolong-tea-alt.webp', $this->urlFor('img-alt'));
    }

    public function testAttachWebpDryRunReportsWithoutWriting(): void
    {
        $this->buildRoot(withAltFile: false, withWebp: true);
        [$code, $output] = $this->runCommand(new AttachWebpProductImagesCommand($this->basePath), ['--dry-run']);

        self::assertSame(0, $code);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['dry_run'] ?? false);
        self::assertSame(2, $decoded['would_update'] ?? null);
        self::assertSame(0, $decoded['updated'] ?? null);
        self::assertSame('/catalog/b2c/jasmine-oolong-tea-front.svg', $this->urlFor('img-front'));
    }

    public function testAttachWebpMissingPublicDirReturnsOne(): void
    {
        $this->buildRoot(withAltFile: false, withWebp: false, withPublicDir: false);
        [$code, $output] = $this->runCommand(new AttachWebpProductImagesCommand($this->basePath), []);

        self::assertSame(1, $code);
        self::assertStringContainsString('Storefront public directory not found', $output);
    }

    /** @return array{0: int, 1: string} exit code + captured stdout */
    private function runCommand(object $command, array $args): array
    {
        ob_start();
        try {
            $code = $command->run($args);
        } finally {
            $output = (string) ob_get_clean();
        }
        return [$code, $output];
    }

    private function buildRoot(bool $withAltFile, bool $withWebp, bool $withPublicDir = true, bool $seedAltRow = true): void
    {
        // The command treats basePath as the backend dir and derives the
        // storefront public root from its parent: <root>/apps/... .
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-attach-cmd-' . bin2hex(random_bytes(6));
        $this->basePath = $this->root . DIRECTORY_SEPARATOR . 'backend';
        $this->dbFile = $this->root . DIRECTORY_SEPARATOR . 'test.sqlite';
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'config', 0775, true);
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php',
            "<?php\nreturn ['driver' => 'sqlite', 'database' => " . var_export($this->dbFile, true) . ", 'host' => '127.0.0.1', 'port' => 0, 'username' => '', 'password' => '', 'charset' => 'utf8mb4'];\n",
        );

        $pdo = new PDO('sqlite:' . $this->dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE products (id TEXT PRIMARY KEY, name TEXT, status TEXT)');
        $pdo->exec('CREATE TABLE product_images (id TEXT PRIMARY KEY, product_id TEXT, url TEXT, alt TEXT, sort INTEGER, type TEXT, mime_type TEXT, role TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec("INSERT INTO products (id, name, status) VALUES ('b2c-prod-22', 'Jasmine Oolong Tea', 'active')");
        $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('img-front', 'b2c-prod-22', '/catalog/b2c/jasmine-oolong-tea-front.svg', 'Front view', 0, 'image', 'image/svg+xml', 'gallery')");
        if ($seedAltRow) {
            $pdo->exec("INSERT INTO product_images (id, product_id, url, alt, sort, type, mime_type, role) VALUES ('img-alt', 'b2c-prod-22', '/catalog/b2c/jasmine-oolong-tea-alt.svg', 'Alternate view', 1, 'image', 'image/svg+xml', 'gallery')");
        }

        if ($withPublicDir) {
            $dir = $this->root . DIRECTORY_SEPARATOR . 'apps' . DIRECTORY_SEPARATOR . 'storefront' . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'b2c';
            mkdir($dir, 0775, true);
            if ($withAltFile) {
                file_put_contents($dir . DIRECTORY_SEPARATOR . 'jasmine-oolong-tea-alt.webp', 'fake-webp');
            }
            if ($withWebp) {
                file_put_contents($dir . DIRECTORY_SEPARATOR . 'jasmine-oolong-tea-front.webp', 'fake-webp');
                file_put_contents($dir . DIRECTORY_SEPARATOR . 'jasmine-oolong-tea-alt.webp', 'fake-webp');
            }
        }
    }

    private function countAltRows(): int
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        return (int) $pdo->query("SELECT COUNT(*) FROM product_images WHERE url = '/catalog/b2c/jasmine-oolong-tea-alt.webp'")->fetchColumn();
    }

    private function urlFor(string $id): string
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $value = $pdo->query("SELECT url FROM product_images WHERE id = '" . $id . "'")->fetchColumn();
        return is_string($value) ? $value : '';
    }

    private function removeDirectory(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($directory);
    }
}
