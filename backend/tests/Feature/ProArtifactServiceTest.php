<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Extension;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ProArtifactService;
use Tests\TestCase;

/**
 * Pro artifact metadata, download tokens and install/update flows against a
 * temp base path: fabricated catalog, signed zip artifacts and an RSA-signed
 * Pro license. install() runs with extensionClasses=[] so no real extension
 * class is discovered; the registry row is seeded directly.
 */
final class ProArtifactServiceTest extends TestCase
{
    private string $tmp = '';

    private string $artifactDir = '';

    private string $catalogPath = '';

    /** @var array<string, string|null> */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'PRO_ARTIFACT_DIR',
        'PRO_ARTIFACT_TOKEN_KEY',
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_SIGNING_PRIVATE_KEY',
        'EXTENSION_SIGNING_PUBLIC_KEY',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/siro-pro-' . bin2hex(random_bytes(6));
        $this->artifactDir = $this->tmp . '/artifacts';
        mkdir($this->artifactDir, 0777, true);
        $this->catalogPath = $this->tmp . '/catalog.json';
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
        }
        $this->setEnv('PRO_ARTIFACT_DIR', $this->artifactDir);
        $this->setEnv('PRO_ARTIFACT_TOKEN_KEY', 'test-token-key-1234567890');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        $this->removeTree($this->tmp);
        parent::tearDown();
    }

    public function testMetadataRejectsInvalidItem(): void
    {
        $service = $this->service();
        $meta = $service->metadata(['id' => 'BAD ID', 'latest_version' => '1.2']);
        self::assertFalse($meta['available']);
        self::assertSame('Artifact metadata is invalid', $meta['reason']);
        self::assertSame('', $meta['id']);
    }

    public function testMetadataUnavailableWithoutArtifactFile(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', null)]);
        $meta = $this->service()->metadata($this->catalogItem('siro/pro-ext', '1.2.3', null));
        self::assertFalse($meta['available']);
        self::assertSame('Signed Pro artifact is not available', $meta['reason']);
    }

    public function testMetadataUnsignedWhenChecksumMatchesButNoSignature(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', false);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', hash_file('sha256', $zip))]);
        $meta = $this->service()->metadata($this->catalogItem('siro/pro-ext', '1.2.3', hash_file('sha256', $zip)));
        self::assertFalse($meta['available']);
        self::assertSame('Pro artifact is not signed', $meta['reason']);
        self::assertSame('siro-pro-ext-1.2.3.zip', $meta['filename']);
    }

    public function testMetadataAvailableWhenSignedAndChecksumMatches(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $meta = $this->service()->metadata($this->catalogItem('siro/pro-ext', '1.2.3', $sha));
        self::assertTrue($meta['available']);
        self::assertTrue($meta['signed']);
        self::assertSame($sha, $meta['sha256']);
        self::assertNull($meta['reason']);
        self::assertGreaterThan(0, (int) $meta['size']);
    }

    public function testMetadataChecksumMismatch(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', str_repeat('0', 64))]);
        $meta = $this->service()->metadata($this->catalogItem('siro/pro-ext', '1.2.3', str_repeat('0', 64)));
        self::assertFalse($meta['available']);
        self::assertSame('Artifact checksum is missing or does not match the catalog', $meta['reason']);
        // The artifact file hash is still reported.
        self::assertSame(hash_file('sha256', $zip), $meta['sha256']);
    }

    public function testIssueTokenRejectsInvalidClaims(): void
    {
        $service = $this->service();
        try {
            $service->issueToken('siro/pro-ext', 'bad-version', str_repeat('a', 64));
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Artifact version is invalid', $e->getMessage());
        }
        try {
            $service->issueToken('siro/pro-ext', '', str_repeat('a', 64));
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Artifact token claim is invalid', $e->getMessage());
        }
        try {
            $service->issueToken('siro/pro-ext', '1.2.3', 'not-a-sha');
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Artifact token claim is invalid', $e->getMessage());
        }
        try {
            $service->issueToken('BAD ID', '1.2.3', str_repeat('a', 64));
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Extension id is invalid', $e->getMessage());
        }
    }

    public function testResolveDownloadRejectsInvalidAndExpiredTokens(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        $service = $this->service();

        foreach (['', 'not-a-token', 'a.b.c', str_repeat('x', 3000)] as $bad) {
            try {
                $service->resolveDownload($bad);
                self::fail('Expected RuntimeException for token: ' . $bad);
            } catch (\RuntimeException $e) {
                self::assertSame('Artifact download token is invalid', $e->getMessage());
            }
        }

        // Tampered signature.
        $token = $service->issueToken('siro/pro-ext', '1.2.3', $sha);
        [$payload] = explode('.', $token);
        try {
            $service->resolveDownload($payload . '.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA');
            self::fail('Expected RuntimeException for tampered token');
        } catch (\RuntimeException $e) {
            self::assertSame('Artifact download token is invalid', $e->getMessage());
        }

        // Expired token, signed with the same key.
        $expired = $this->craftToken('siro/pro-ext', '1.2.3', $sha, time() - 60);
        try {
            $service->resolveDownload($expired);
            self::fail('Expected RuntimeException for expired token');
        } catch (\RuntimeException $e) {
            self::assertSame('Artifact download token has expired', $e->getMessage());
        }
    }

    public function testResolveDownloadRequiresEntitledLicense(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $service = $this->service();
        $token = $service->issueToken('siro/pro-ext', '1.2.3', $sha);

        // No license at all (community edition).
        try {
            $service->resolveDownload($token);
            self::fail('Expected 403 without license');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro license is required', $e->getMessage());
            self::assertSame(403, $e->getCode());
        }

        // License that does not list this extension.
        $this->writeLicense(['siro/other-ext']);
        try {
            $service->resolveDownload($token);
            self::fail('Expected 403 for unlisted extension');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro license does not entitle this item', $e->getMessage());
        }
    }

    public function testResolveDownloadReturnsPathForEntitledLicense(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        $service = $this->service();
        $token = $service->issueToken('siro/pro-ext', '1.2.3', $sha);
        $resolved = $service->resolveDownload($token);
        self::assertSame($zip, $resolved['path']);
        self::assertSame('siro-pro-ext-1.2.3.zip', $resolved['filename']);
    }

    public function testResolveDownloadChecksumMismatch(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        $service = $this->service();
        // Token claims a different checksum than the file on disk.
        $token = $service->issueToken('siro/pro-ext', '1.2.3', str_repeat('b', 64));
        try {
            $service->resolveDownload($token);
            self::fail('Expected 409 checksum mismatch');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro artifact checksum does not match', $e->getMessage());
            self::assertSame(409, $e->getCode());
        }
    }

    public function testResolveDownloadUnknownCatalogItem(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', null)]);
        $this->writeLicense(['*']);
        $service = $this->service();
        $token = $service->issueToken('siro/other-ext', '1.2.3', str_repeat('a', 64));
        try {
            $service->resolveDownload($token);
            self::fail('Expected 404');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro artifact not found', $e->getMessage());
            self::assertSame(404, $e->getCode());
        }
    }

    public function testInstallRejectsUnknownAndNonInstallableItems(): void
    {
        $this->writeCatalog([
            $this->catalogItem('siro/theme-x', '1.0.0', null, 'theme', 'pro', 'published', true),
            $this->catalogItem('siro/free-x', '1.0.0', null, 'plugin', 'free', 'published', false),
            $this->catalogItem('siro/draft-x', '1.0.0', null, 'plugin', 'pro', 'planned', true),
        ]);
        $this->writeLicense(['*']);
        $service = $this->service();

        try {
            $service->install('siro/missing');
            self::fail('Expected 404');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro artifact not found', $e->getMessage());
        }
        try {
            $service->install('siro/theme-x');
            self::fail('Expected 422 for theme');
        } catch (\RuntimeException $e) {
            self::assertSame('Only plugin artifacts can be installed', $e->getMessage());
        }
        try {
            $service->install('siro/free-x');
            self::fail('Expected 422 for free item');
        } catch (\RuntimeException $e) {
            self::assertSame('This item is not a Pro artifact', $e->getMessage());
        }
        try {
            $service->install('siro/draft-x');
            self::fail('Expected 409 for draft');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro artifact is not published', $e->getMessage());
        }
    }

    public function testInstallRequiresLicense(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        // No license written: community edition.
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 403');
        } catch (\RuntimeException $e) {
            self::assertSame('Pro license is required', $e->getMessage());
        }
    }

    public function testInstallSuccessAndAlreadyInstalled(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        // Pre-existing discovered row so syncRegistry can update it.
        Extension::create(['id' => 'siro/pro-ext', 'version' => '0.0.0', 'state' => 'discovered', 'manifest_json' => '{}']);

        $result = $this->service()->install('siro/pro-ext');
        self::assertSame('siro/pro-ext', $result['id']);
        self::assertSame('1.2.3', $result['version']);
        self::assertSame('0.0.0', $result['previous_version']);
        self::assertSame('discovered', $result['state']);
        self::assertFalse($result['updated']);
        self::assertFalse($result['backup']);
        self::assertSame($sha, $result['sha256']);
        self::assertFileExists($this->tmp . '/app/Extensions/Siro/ProExt/Extension.php');

        // Second plain install is refused once the row is in an installed state.
        Extension::query()->where('id', 'siro/pro-ext')->update(['state' => 'installed']);
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 409 already installed');
        } catch (\RuntimeException $e) {
            self::assertSame('Extension is already installed', $e->getMessage());
        }
    }

    public function testInstallUpdateFlow(): void
    {
        $zip123 = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha123 = (string) hash_file('sha256', $zip123);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha123)]);
        $this->writeLicense(['*']);
        Extension::create(['id' => 'siro/pro-ext', 'version' => '1.2.3', 'state' => 'installed', 'manifest_json' => '{}']);
        $service = $this->service();

        // No newer version available.
        try {
            $service->install('siro/pro-ext', null, true);
            self::fail('Expected 409 no newer version');
        } catch (\RuntimeException $e) {
            self::assertSame('No newer Pro artifact is available', $e->getMessage());
        }

        // Publish 1.2.4 and update.
        $zip124 = $this->buildArtifact('siro/pro-ext', '1.2.4', true);
        $sha124 = (string) hash_file('sha256', $zip124);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.4', $sha124)]);
        $result = $service->install('siro/pro-ext', null, true);
        self::assertSame('1.2.4', $result['version']);
        self::assertSame('1.2.3', $result['previous_version']);
        self::assertTrue($result['updated']);
        // The 1.2.3 files were never installed on disk (the first update
        // attempt threw before the installer ran), so there is nothing to
        // back up even though this is an update.
        self::assertFalse($result['backup']);
        self::assertSame('1.2.4', (string) Extension::query()->where('id', 'siro/pro-ext')->first()->getAttribute('version'));
    }

    public function testInstallUpdateRequiresInstalledRow(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3', true);
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        try {
            $this->service()->install('siro/pro-ext', null, true);
            self::fail('Expected 409 not installed');
        } catch (\RuntimeException $e) {
            self::assertSame('Extension is not installed', $e->getMessage());
        }
    }

    private function service(): ProArtifactService
    {
        return new ProArtifactService($this->tmp, $this->catalogPath, null, []);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function writeCatalog(array $items): void
    {
        file_put_contents($this->catalogPath, (string) json_encode([
            'schema' => 'siro.ecosystem-catalog/1',
            'generated_at' => date('c'),
            'items' => $items,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogItem(string $id, string $version, ?string $sha, string $type = 'plugin', string $edition = 'pro', string $status = 'published', bool $licenseRequired = true): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'edition' => $edition,
            'status' => $status,
            'name' => 'Pro Ext',
            'vendor' => 'Siro',
            'latest_version' => $version,
            'license_required' => $licenseRequired,
            'sha256' => $sha,
        ];
    }

    /**
     * Build a signed (or unsigned) artifact zip into the artifact dir.
     * Returns the artifact file path.
     */
    private function buildArtifact(string $id, string $version, bool $signed): string
    {
        $installer = new ExtensionPackageInstaller($this->tmp);
        if ($signed) {
            $keypair = sodium_crypto_sign_keypair();
            $this->setEnv('EXTENSION_SIGNING_PRIVATE_KEY', base64_encode(sodium_crypto_sign_secretkey($keypair)));
            $this->setEnv('EXTENSION_SIGNING_PUBLIC_KEY', base64_encode(sodium_crypto_sign_publickey($keypair)));
        }
        $source = $this->tmp . '/src-' . str_replace('/', '-', $id) . '-' . $version;
        mkdir($source, 0777, true);
        [$vendor, $name] = explode('/', $id, 2);
        $namespace = 'App\\Extensions\\' . $this->studly($vendor) . '\\' . $this->studly($name) . '\\Extension';
        file_put_contents($source . '/manifest.json', (string) json_encode([
            'schema' => 'siro.extension/2',
            'id' => $id,
            'type' => 'module',
            'version' => $version,
            'provider' => $namespace,
            'requires' => ['core' => '^1.0', 'commerce' => '^0.1'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($source . '/Extension.php', "<?php\nnamespace App\\Extensions\\Siro\\ProExt;\nfinal class Extension {}\n");
        $output = $this->artifactDir . '/' . str_replace('/', '-', $id) . '-' . $version . '.zip';
        $packed = $installer->pack($source, $output);
        self::assertTrue($packed['ok']);
        self::assertSame($signed, $packed['signed']);
        return $output;
    }

    /**
     * Write an RSA-signed Pro license listing the given extensions.
     *
     * @param array<int, string> $extensions
     */
    private function writeLicense(array $extensions): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $payload = [
            'edition' => 'pro',
            'license_id' => 'LIC-TEST-1',
            'extensions' => $extensions,
            'features' => [],
            'not_before' => time() - 3600,
            'expires_at' => time() + 86400,
            'grace_days' => 30,
        ];
        $canonical = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        openssl_sign($canonical, $signature, $key, OPENSSL_ALGO_SHA256);
        $licensePath = $this->tmp . '/license.json';
        file_put_contents($licensePath, (string) json_encode([
            'payload' => $payload,
            'signature' => base64_encode($signature),
        ], JSON_THROW_ON_ERROR));
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', (string) $details['key']);
        $this->setEnv('EXTENSION_LICENSE_FILE', $licensePath);
    }

    private function craftToken(string $id, string $version, string $sha, int $exp): string
    {
        $claims = ['v' => 1, 'id' => $id, 'version' => $version, 'sha256' => strtolower($sha), 'exp' => $exp];
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $key = hash('sha256', 'test-token-key-1234567890', true);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $key, true)), '+/', '-_'), '=');
        return $payload . '.' . $signature;
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function studly(string $part): string
    {
        $clean = preg_replace('/[^a-z0-9]+/', ' ', strtolower($part)) ?? '';
        return str_replace(' ', '', ucwords($clean));
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}
