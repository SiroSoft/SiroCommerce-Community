<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Extension\Application\ExtensionPackageInstaller;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Lane-A round 21: coverage for ExtensionPackageInstaller verify() error arms.
 * Packages are hand-built zips so each validation branch is hit directly.
 */
final class ExtensionPackageInstallerCoverageTest extends TestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = (string) sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ext-pkg-cov-' . uniqid();
        mkdir($this->base, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->base);
        parent::tearDown();
    }

    public function testVerifyRejectsOversizeArchive(): void
    {
        $path = $this->base . DIRECTORY_SEPARATOR . 'big.zip';
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        // Sparse file: 21 MB on paper, ~0 bytes on disk.
        self::assertTrue(ftruncate($handle, 21 * 1024 * 1024));
        fclose($handle);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('Package archive exceeds the 20 MB limit', $report['errors']);
    }

    public function testVerifyRejectsTooManyFiles(): void
    {
        $path = $this->base . DIRECTORY_SEPARATOR . 'many.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('manifest.json', '{"schema":"siro.extension/2"}');
        for ($i = 0; $i < 5001; $i++) {
            $zip->addFromString('f' . $i . '.txt', 'x');
        }
        $zip->close();
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('Package contains too many files', $report['errors']);
    }

    public function testVerifyRejectsOversizeUncompressedContents(): void
    {
        $path = $this->base . DIRECTORY_SEPARATOR . 'uncompressed.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('manifest.json', '{"schema":"siro.extension/2"}');
        // 21 MB of zeros compresses to almost nothing on disk.
        $zip->addFromString('big.bin', str_repeat("\0", 21 * 1024 * 1024));
        $zip->close();
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('Uncompressed package exceeds the 20 MB limit', $report['errors']);
    }

    public function testVerifyRejectsNonObjectManifest(): void
    {
        $path = $this->zipWith([
            'manifest.json' => '"just-a-string"',
            'checksums.json' => '{}',
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('manifest.json must contain an object', $report['errors']);
    }

    public function testVerifyRejectsInvalidJsonManifest(): void
    {
        $path = $this->zipWith([
            'manifest.json' => '{bad json',
            'checksums.json' => '{}',
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('manifest.json is not valid JSON', $report['errors']);
    }

    public function testVerifyRejectsNonObjectSlots(): void
    {
        $manifest = $this->manifest(['slots' => 'nope']);
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => '{}',
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('manifest.slots must be an object', $report['errors']);
    }

    public function testVerifyRejectsNonArrayStorefrontSlots(): void
    {
        $manifest = $this->manifest(['slots' => ['storefront' => 'nope']]);
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => '{}',
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('manifest.slots.storefront must be an array', $report['errors']);
    }

    public function testVerifyRejectsNonArrayRequiresExtensions(): void
    {
        $manifest = $this->manifest(['requires_extensions' => 'siro/other']);
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => '{}',
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('manifest.requires_extensions must be an array', $report['errors']);
    }

    public function testVerifyRejectsProviderNamespaceMismatch(): void
    {
        $manifest = $this->manifest(['provider' => 'App\\Other\\Extension']);
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => '{}',
            'Extension.php' => "<?php\n",
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains(
            'manifest.provider must match the package namespace App\\Extensions\\Siro\\Widget\\',
            $report['errors']
        );
    }

    public function testVerifyRejectsUnmappableExtensionId(): void
    {
        $manifest = $this->manifest(['id' => '9lives/widget']);
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => '{}',
            'Extension.php' => "<?php\n",
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('Extension id cannot map to a PHP namespace', $report['errors']);
    }

    public function testVerifyRejectsInvalidChecksumEntry(): void
    {
        $files = ['Extension.php' => "<?php\n// widget\n"];
        $manifest = $this->manifest();
        $checksums = ['Extension.php' => 'not-a-sha256'];
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => (string) json_encode($checksums, JSON_THROW_ON_ERROR),
            'Extension.php' => $files['Extension.php'],
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('checksums.json contains an invalid entry', $report['errors']);
    }

    public function testVerifyRejectsInvalidSignatureDocument(): void
    {
        $files = ['Extension.php' => "<?php\n// widget\n"];
        $manifest = $this->manifest();
        $checksums = ['Extension.php' => hash('sha256', $files['Extension.php'])];
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => (string) json_encode($checksums, JSON_THROW_ON_ERROR),
            'Extension.php' => $files['Extension.php'],
            'signature.json' => '{"algorithm":"rsa"}',
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('signature.json is invalid', $report['errors']);
    }

    public function testVerifyAcceptsUnsignedPackageWithWarning(): void
    {
        $files = ['Extension.php' => "<?php\n// widget\n"];
        $manifest = $this->manifest();
        $checksums = ['Extension.php' => hash('sha256', $files['Extension.php'])];
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => (string) json_encode($checksums, JSON_THROW_ON_ERROR),
            'Extension.php' => $files['Extension.php'],
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertTrue($report['ok'], implode('; ', $report['errors']));
        self::assertFalse($report['signed']);
        self::assertContains('Package is unsigned', $report['warnings']);
    }

    public function testVerifyRequiresSignatureWhenRequested(): void
    {
        $files = ['Extension.php' => "<?php\n// widget\n"];
        $manifest = $this->manifest();
        $checksums = ['Extension.php' => hash('sha256', $files['Extension.php'])];
        $path = $this->zipWith([
            'manifest.json' => (string) json_encode($manifest, JSON_THROW_ON_ERROR),
            'checksums.json' => (string) json_encode($checksums, JSON_THROW_ON_ERROR),
            'Extension.php' => $files['Extension.php'],
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path, true);
        self::assertFalse($report['ok']);
        self::assertContains('signature.json is required for this package', $report['errors']);
    }

    public function testVerifyRejectsUnsafeEntryPath(): void
    {
        $path = $this->zipWith([
            'manifest.json' => '{"schema":"siro.extension/2"}',
            '../evil.php' => "<?php\n",
        ]);
        $report = (new ExtensionPackageInstaller($this->base))->verify($path);
        self::assertFalse($report['ok']);
        self::assertContains('Package contains an unsafe path: ../evil.php', $report['errors']);
    }

    // ---- helpers ----

    /** @param array<string, mixed> $overrides */
    private function manifest(array $overrides = []): array
    {
        $manifest = [
            'schema' => 'siro.extension/2',
            'id' => 'siro/widget',
            'type' => 'module',
            'name' => 'Widget',
            'version' => '1.0.0',
            'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
            'provider' => 'App\\Extensions\\Siro\\Widget\\Extension',
            'capabilities' => [],
            'permissions' => [],
            'migrations' => [],
            'routes' => [],
        ];
        foreach ($overrides as $key => $value) {
            $manifest[$key] = $value;
        }

        return $manifest;
    }

    /** @param array<string, string> $entries */
    private function zipWith(array $entries): string
    {
        $path = $this->base . DIRECTORY_SEPARATOR . 'pkg-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($item->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
