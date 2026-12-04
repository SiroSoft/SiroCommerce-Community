<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\StorefrontConfig\Application\ThemePackageArchiveInstaller;
use PHPUnit\Framework\TestCase;
use Siro\Core\Storage;
use ZipArchive;

final class ThemePackageArchiveInstallerTest extends TestCase
{
    private const ENV_KEYS = ['EXTENSION_SIGNING_PUBLIC_KEY', 'EXTENSION_SIGNING_PUBLIC_KEYS', 'EXTENSION_REQUIRE_SIGNATURE'];

    private string $root;

    /** @var array<string, string> */
    private array $originalEnv = [];

    private string $publicKey;

    private string $secretKey;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-theme-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0775, true);
        Storage::fake();
        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $_ENV)) $this->originalEnv[$key] = is_scalar($_ENV[$key]) ? (string) $_ENV[$key] : '';
            $this->setEnv($key, null);
        }
        if (function_exists('sodium_crypto_sign_keypair')) {
            $pair = sodium_crypto_sign_keypair();
            $this->publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
            $this->secretKey = base64_encode(sodium_crypto_sign_secretkey($pair));
        } else {
            $this->publicKey = '';
            $this->secretKey = '';
        }
    }

    protected function tearDown(): void
    {
        Storage::reset();
        foreach (self::ENV_KEYS as $key) {
            $this->setEnv($key, $this->originalEnv[$key] ?? null);
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) continue;
            if ($item->isDir()) @rmdir($item->getPathname());
            else @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testImportsThemeJsonAndRewritesLocalAssets(): void
    {
        $png = $this->png();
        $package = $this->package(['brand' => ['name' => 'Northfield', 'logo_url' => 'assets/logo.png'], 'homepage' => ['sections' => [['id' => 'hero', 'type' => 'campaign_hero', 'enabled' => true, 'order' => 10, 'props' => ['image' => 'assets/hero.png']]]]]);
        $zip = $this->zip([
            'theme.json' => $this->json($package),
            'assets/logo.png' => $png,
            'assets/hero.png' => $png,
        ]);
        $result = (new ThemePackageArchiveInstaller())->install($zip);
        self::assertSame('pharmacy', $result['theme_id']);
        self::assertFalse($result['signed']);
        self::assertStringStartsWith('/storage/themes/pharmacy/', (string) $result['package']['brand']['logo_url']);
        self::assertStringStartsWith('/storage/themes/pharmacy/', (string) $result['package']['homepage']['sections'][0]['props']['image']);
        self::assertCount(1, $result['assets']);
        $path = 'themes/pharmacy/' . hash('sha256', $png) . '.png';
        Storage::assertExists($path);
    }

    public function testResolveLocalAssetsRewritesJsonPackageReferences(): void
    {
        // N1: a theme.json uploaded as JSON (no archive bytes) must get the
        // same servable-path mapping the zip installer applies, or its hero /
        // banner / logo images never render — the storefront drops raw
        // `assets/...` references.
        $png = $this->png();
        $dir = $this->root . DIRECTORY_SEPARATOR . 'theme-dir';
        mkdir($dir . DIRECTORY_SEPARATOR . 'assets', 0775, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'logo.png', $png);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'hero.jpg', $png);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'banner-1.jpg', $png);

        $package = [
            'brand' => ['name' => 'Northfield', 'logo_url' => 'assets/logo.png'],
            'homepage' => ['sections' => [
                ['id' => 'hero', 'type' => 'campaign_hero', 'enabled' => true, 'order' => 10, 'props' => ['title' => 'Hello', 'image' => 'assets/hero.jpg']],
                ['id' => 'banners', 'type' => 'banner_grid', 'enabled' => true, 'order' => 20, 'props' => ['banners' => [['title' => 'One', 'image' => 'assets/banner-1.jpg']]]],
            ]],
            'description' => 'A plain description that must stay untouched',
        ];

        $result = (new ThemePackageArchiveInstaller())->resolveLocalAssets($package, 'pharmacy', $dir);

        $expectedPng = '/storage/themes/pharmacy/' . hash('sha256', $png) . '.png';
        $expectedJpg = '/storage/themes/pharmacy/' . hash('sha256', $png) . '.jpg';
        self::assertSame($expectedPng, $result['brand']['logo_url']);
        self::assertSame($expectedJpg, $result['homepage']['sections'][0]['props']['image']);
        self::assertSame($expectedJpg, $result['homepage']['sections'][1]['props']['banners'][0]['image']);
        self::assertSame('A plain description that must stay untouched', $result['description']);
        Storage::assertExists('themes/pharmacy/' . hash('sha256', $png) . '.png');
        Storage::assertExists('themes/pharmacy/' . hash('sha256', $png) . '.jpg');
    }

    public function testResolveLocalAssetsFailsLoudWhenAssetIsMissing(): void
    {
        $dir = $this->root . DIRECTORY_SEPARATOR . 'empty-theme';
        mkdir($dir, 0775, true);
        $package = ['brand' => ['logo_url' => 'assets/logo.png']];

        try {
            (new ThemePackageArchiveInstaller())->resolveLocalAssets($package, 'pharmacy', $dir);
            self::fail('A missing local asset must fail loud instead of storing an unservable reference');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('.zip', $exception->getMessage());
        }
        Storage::assertMissing('themes/pharmacy/' . hash('sha256', '') . '.png');
    }

    public function testResolveLocalAssetsIsNoopWithoutAssetReferences(): void
    {
        $package = ['brand' => ['name' => 'Plain'], 'homepage' => ['sections' => []]];
        $result = (new ThemePackageArchiveInstaller())->resolveLocalAssets($package, 'pharmacy', '/nonexistent/theme/dir');
        self::assertSame($package, $result);
    }

    public function testResolveLocalAssetsRejectsUnsafeAssetPaths(): void
    {
        $dir = $this->root . DIRECTORY_SEPARATOR . 'theme-dir';
        mkdir($dir, 0775, true);
        $package = ['brand' => ['logo_url' => 'assets/../secret.png']];

        $this->expectException(\InvalidArgumentException::class);
        (new ThemePackageArchiveInstaller())->resolveLocalAssets($package, 'pharmacy', $dir);
    }

    public function testFreeThemeWithExplicitLicenseBlockIsUnaffected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package(['license' => ['required' => false, 'sku' => null]])),
        ]);

        $report = (new ThemePackageArchiveInstaller())->verify($zip);

        self::assertSame(['required' => false, 'sku' => null], $report['license']);
    }

    public function testUnsignedLicensedArchiveIsRejectedWhenSignatureIsRequired(): void
    {
        $this->setEnv('EXTENSION_REQUIRE_SIGNATURE', '1');
        $zip = $this->zip([
            'theme.json' => $this->json($this->package(['license' => ['required' => true, 'sku' => 'siro-theme-atelier-noir']])),
        ]);

        try {
            (new ThemePackageArchiveInstaller())->install($zip);
            self::fail('An unsigned licensed archive must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('signature', strtolower($exception->getMessage()));
        }
    }

    public function testSignedArchiveWithValidChecksumsIsAccepted(): void
    {
        $this->setEnv('EXTENSION_REQUIRE_SIGNATURE', '1');
        $this->setEnv('EXTENSION_SIGNING_PUBLIC_KEY', $this->publicKey);
        $png = $this->png();
        $theme = $this->json($this->package([
            'license' => ['required' => true, 'sku' => 'siro-theme-atelier-noir'],
            'brand' => ['name' => 'Noir', 'logo_url' => 'assets/logo.png'],
        ]));
        $checksums = $this->json(['assets/logo.png' => hash('sha256', $png)]);
        $signature = $this->signature($theme, $checksums);
        $zip = $this->zip([
            'theme.json' => $theme,
            'checksums.json' => $checksums,
            'signature.json' => $this->json($signature),
            'assets/logo.png' => $png,
        ]);

        $result = (new ThemePackageArchiveInstaller())->install($zip);

        self::assertTrue($result['signed']);
        Storage::assertExists('themes/pharmacy/' . hash('sha256', $png) . '.png');
    }

    public function testInvalidSignatureIsRejectedBeforeAssetsAreWritten(): void
    {
        $this->setEnv('EXTENSION_REQUIRE_SIGNATURE', '1');
        $this->setEnv('EXTENSION_SIGNING_PUBLIC_KEY', $this->publicKey);
        $png = $this->png();
        $theme = $this->json($this->package(['license' => ['required' => true, 'sku' => 'siro-theme-atelier-noir']]));
        $checksums = $this->json(['assets/logo.png' => hash('sha256', $png)]);
        $signature = $this->signature(str_replace('pharmacy', 'pharmacx', $theme), $checksums);
        $zip = $this->zip([
            'theme.json' => $theme,
            'checksums.json' => $checksums,
            'signature.json' => $this->json($signature),
            'assets/logo.png' => $png,
        ]);

        try {
            (new ThemePackageArchiveInstaller())->install($zip);
            self::fail('An invalid signature must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('signature', strtolower($exception->getMessage()));
        }
        Storage::assertMissing('themes/pharmacy/' . hash('sha256', $png) . '.png');
    }

    public function testChecksumMismatchIsRejectedBeforeAssetsAreWritten(): void
    {
        $png = $this->png();
        $theme = $this->json($this->package());
        $checksums = $this->json(['assets/logo.png' => str_repeat('0', 64)]);
        $zip = $this->zip([
            'theme.json' => $theme,
            'checksums.json' => $checksums,
            'assets/logo.png' => $png,
        ]);

        try {
            (new ThemePackageArchiveInstaller())->install($zip);
            self::fail('A checksum mismatch must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('checksum', strtolower($exception->getMessage()));
        }
        Storage::assertMissing('themes/pharmacy/' . hash('sha256', $png) . '.png');
    }

    public function testSignatureWithoutChecksumsIsRejected(): void
    {
        $theme = $this->json($this->package());
        $signature = ['algorithm' => 'ed25519', 'key_id' => 'default', 'signature' => base64_encode('x')];
        $zip = $this->zip([
            'theme.json' => $theme,
            'signature.json' => $this->json($signature),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('checksums.json');
        (new ThemePackageArchiveInstaller())->install($zip);
    }

    public function testRejectsExecutableAndUnsafeAssets(): void
    {
        foreach (['assets/shell.php', 'assets/icon.svg', 'assets/app.js', 'assets/page.html'] as $asset) {
            $zip = $this->zip([
                'theme.json' => $this->json($this->package(['id' => 'acme/bad', 'key' => 'bad'])),
                $asset => '<?php echo 1;',
            ]);
            try {
                (new ThemePackageArchiveInstaller())->install($zip);
                self::fail('Asset should have been rejected: ' . $asset);
            } catch (\InvalidArgumentException) {
                $extension = strtolower(pathinfo($asset, PATHINFO_EXTENSION));
                Storage::assertMissing('themes/bad/' . hash('sha256', '<?php echo 1;') . '.' . $extension);
            }
        }
    }

    public function testMissingArchiveIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing or exceeds');
        (new ThemePackageArchiveInstaller())->verify($this->root . '/no-such.zip');
    }

    public function testUnopenableArchiveIsRejected(): void
    {
        $path = $this->root . '/not-a-zip.zip';
        file_put_contents($path, 'this is not a zip');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be opened');
        (new ThemePackageArchiveInstaller())->verify($path);
    }

    public function testTooManyFilesAreRejected(): void
    {
        $files = ['theme.json' => $this->json($this->package())];
        for ($i = 0; $i < 501; $i++) {
            $files['assets/f' . $i . '.woff'] = 'x';
        }
        $zip = $this->zip($files);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('too many files');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testMissingThemeJsonIsRejected(): void
    {
        $zip = $this->zip(['assets/logo.png' => $this->png()]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('theme.json is required');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testSubdirectoryPrefixIsDetected(): void
    {
        $zip = $this->zip([
            'mytheme/theme.json' => $this->json($this->package()),
            'mytheme/assets/logo.png' => $this->png(),
        ]);
        $report = (new ThemePackageArchiveInstaller())->verify($zip);
        self::assertSame('mytheme/', $report['prefix']);
    }

    public function testInvalidThemeJsonIsRejected(): void
    {
        $zip = $this->zip(['theme.json' => '{not json']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('theme.json is not valid JSON');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testNonObjectThemeJsonIsRejected(): void
    {
        $zip = $this->zip(['theme.json' => '"just a string"']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('theme.json must contain an object');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testSignatureRequiredRejectsUnsignedArchive(): void
    {
        $zip = $this->zip(['theme.json' => $this->json($this->package())]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('signature is required');
        (new ThemePackageArchiveInstaller())->verify($zip, true);
    }

    public function testNonAssetFilesAreRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'README.md' => 'hello',
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('may only contain');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testUnsafeAssetPathIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'assets/../evil.png' => $this->png(),
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsafe theme asset path');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testImageContentMismatchIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'assets/logo.png' => 'this is plain text, not a png',
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not match its extension');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testInvalidChecksumsJsonIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'checksums.json' => '{bad',
            'assets/logo.png' => $this->png(),
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('checksums.json is not valid JSON');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testInvalidChecksumEntryIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'checksums.json' => $this->json(['assets/logo.png' => 'not-a-sha256']),
            'assets/logo.png' => $this->png(),
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid entry');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testAssetMissingFromChecksumsIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'checksums.json' => $this->json([]),
            'assets/logo.png' => $this->png(),
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing from checksums.json');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testInvalidSignatureJsonIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'checksums.json' => $this->json([]),
            'signature.json' => '{bad',
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('signature.json is not valid JSON');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testInvalidSignatureShapeIsRejected(): void
    {
        $zip = $this->zip([
            'theme.json' => $this->json($this->package()),
            'checksums.json' => $this->json([]),
            'signature.json' => $this->json(['algorithm' => 'rsa', 'key_id' => 'default', 'signature' => base64_encode('x')]),
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('signature.json is invalid');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testInvalidSigningKeyConfigFailsClosed(): void
    {
        $this->setEnv('EXTENSION_SIGNING_PUBLIC_KEYS', '{invalid json');
        $png = $this->png();
        $theme = $this->json($this->package());
        $checksums = $this->json(['assets/logo.png' => hash('sha256', $png)]);
        $zip = $this->zip([
            'theme.json' => $theme,
            'checksums.json' => $checksums,
            'signature.json' => $this->json($this->signature($theme, $checksums)),
            'assets/logo.png' => $png,
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('signing key is not configured');
        (new ThemePackageArchiveInstaller())->verify($zip);
    }

    public function testStorageFailureDuringInstallIsReported(): void
    {
        // Point real (un-faked) storage at a directory under a regular
        // file, so mkdir + file_put_contents both fail and Storage::put
        // returns false.
        $previousStoragePath = $_ENV['STORAGE_PATH'] ?? null;
        Storage::reset();
        $backendBlocker = dirname(__DIR__, 2) . '/siro-theme-blocker';
        file_put_contents($backendBlocker, 'blocker');
        $_ENV['STORAGE_PATH'] = 'siro-theme-blocker/sub';
        Storage::boot();
        try {
            $zip = $this->zip([
                'theme.json' => $this->json($this->package()),
                'assets/logo.png' => $this->png(),
            ]);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unable to store theme asset');
            (new ThemePackageArchiveInstaller())->install($zip);
        } finally {
            if ($previousStoragePath === null) {
                unset($_ENV['STORAGE_PATH']);
            } else {
                $_ENV['STORAGE_PATH'] = $previousStoragePath;
            }
            Storage::boot();
            Storage::fake();
            @unlink($backendBlocker);
        }
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function package(array $overrides = []): array
    {
        return array_replace([
            'schema' => 'siro.theme/1',
            'id' => 'acme/pharmacy',
            'name' => 'Pharmacy',
            'version' => '1.0.0',
            'homepage' => ['sections' => [['id' => 'hero', 'type' => 'campaign_hero', 'enabled' => true, 'order' => 10, 'props' => []]]],
        ], $overrides);
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{algorithm: string, key_id: string, signature: string} */
    private function signature(string $themeRaw, string $checksumsRaw): array
    {
        if ($this->secretKey === '' || !function_exists('sodium_crypto_sign_detached')) {
            self::markTestSkipped('ext-sodium is required for signature tests');
        }
        $payload = hash('sha256', $themeRaw) . "\n" . hash('sha256', $checksumsRaw);
        $secret = base64_decode($this->secretKey, true);
        self::assertIsString($secret);

        return [
            'algorithm' => 'ed25519',
            'key_id' => 'default',
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $secret)),
        ];
    }

    private function png(): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=', true);
        self::assertIsString($png);

        return $png;
    }

    /** @param array<string, string> $files */
    private function zip(array $files): string
    {
        $path = $this->root . DIRECTORY_SEPARATOR . 'theme-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($files as $name => $content) $zip->addFromString($name, $content);
        $zip->close();

        return $path;
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key]);
            putenv($key);
            return;
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
}
