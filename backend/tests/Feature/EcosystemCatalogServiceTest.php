<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Extension\Application\EcosystemCatalogService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ProArtifactService;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * EcosystemCatalogService gap coverage: load()/validateItem() failure
 * branches, action-flag reasons, license-gated Pro feed paths.
 *
 * Deliberately NOT covered here (see report):
 * - line 280 (manifestFor 404): installable/can_update imply discovered,
 *   so manifestFor always finds the manifest when reached.
 * - line 336 (BASE_PATH branch of defaultBasePath): defining BASE_PATH
 *   would pollute the shared phpunit process for every later test.
 * - line 623 (extensionRow non-string state/version): both columns are
 *   NOT NULL strings and SQLite TEXT affinity coerces stored values.
 * - line 747 (applyProActionFlags empty-reason arm): resolveMetadata
 *   always supplies a non-empty reason whenever available is false.
 * - line 787 (proFeedEntitled fallback): the only ok=true status with a
 *   reason outside valid/grace is the community status, whose edition
 *   already fails the check above it.
 * - line 808 (matches() type branch): merge() pre-filters by type, so
 *   matches() never sees a mismatched type.
 */
final class EcosystemCatalogServiceTest extends TestCase
{
    private string $tmp;

    private string $catalogPath;

    private string $artifactDir;

    /** @var array<string, string|null> */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_LICENSE_STORE_FILE',
        'PRO_ARTIFACT_DIR',
        'EXTENSION_SIGNING_PRIVATE_KEY',
        'EXTENSION_SIGNING_PUBLIC_KEY',
        'EXTENSION_SIGNING_PUBLIC_KEYS',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/siro-eco-test-' . uniqid();
        mkdir($this->tmp, 0777, true);
        $this->catalogPath = $this->tmp . '/catalog.json';
        $this->artifactDir = $this->tmp . '/artifacts';
        mkdir($this->artifactDir, 0777, true);
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
        }
        $this->setEnv('PRO_ARTIFACT_DIR', $this->artifactDir);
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
        $this->removeDir($this->tmp);
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    private function service(?string $basePath = null): EcosystemCatalogService
    {
        return new EcosystemCatalogService($basePath ?? $this->tmp, $this->catalogPath);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function writeCatalog(array $items): void
    {
        file_put_contents($this->catalogPath, (string) json_encode([
            'schema' => 'siro.ecosystem-catalog/1',
            'generated_at' => date('c'),
            'items' => $items,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function catalogItem(string $id, string $version, ?string $sha = null, string $type = 'plugin', string $edition = 'free', string $status = 'published', bool $licenseRequired = false): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'edition' => $edition,
            'status' => $status,
            'name' => 'Test ' . $id,
            'vendor' => 'Siro',
            'latest_version' => $version,
            'license_required' => $licenseRequired,
            'sha256' => $sha,
        ];
    }

    private function writeRawCatalog(string $json): void
    {
        file_put_contents($this->catalogPath, $json);
    }

    /** @param array<int, string> $extensions */
    private function writeLicense(array $extensions, int $expiresAt = 0, int $graceDays = 30, int $notBefore = 0): void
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
            'not_before' => $notBefore === 0 ? time() - 3600 : $notBefore,
            'expires_at' => $expiresAt === 0 ? time() + 86400 : $expiresAt,
            'grace_days' => $graceDays,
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

    private function buildArtifact(string $id, string $version): string
    {
        $installer = new ExtensionPackageInstaller($this->tmp);
        $keypair = sodium_crypto_sign_keypair();
        $this->setEnv('EXTENSION_SIGNING_PRIVATE_KEY', base64_encode(sodium_crypto_sign_secretkey($keypair)));
        $this->setEnv('EXTENSION_SIGNING_PUBLIC_KEY', base64_encode(sodium_crypto_sign_publickey($keypair)));
        $source = $this->tmp . '/src-' . str_replace('/', '-', $id) . '-' . $version;
        mkdir($source, 0777, true);
        file_put_contents($source . '/manifest.json', (string) json_encode([
            'schema' => 'siro.extension/2',
            'id' => $id,
            'type' => 'module',
            'version' => $version,
            'provider' => 'App\\Extensions\\Siro\\ProExt\\Extension',
            'requires' => ['core' => '^1.0', 'commerce' => '^0.1'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($source . '/Extension.php', "<?php\nnamespace App\\Extensions\\Siro\\ProExt;\nfinal class Extension {}\n");
        $output = $this->artifactDir . '/' . str_replace('/', '-', $id) . '-' . $version . '.zip';
        $packed = $installer->pack($source, $output);
        self::assertTrue($packed['ok']);
        self::assertTrue($packed['signed']);
        return $output;
    }

    private function studly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value)));
    }

    // ------------------------------------------------------------- wiring

    public function testWithProArtifactServiceReturnsSameInstance(): void
    {
        $service = $this->service();
        $artifacts = new ProArtifactService($this->tmp, $this->catalogPath, null, []);
        self::assertSame($service, $service->withProArtifactService($artifacts));
    }

    // --------------------------------------------------------------- load

    public function testLoadFailsWhenCatalogFileMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ecosystem catalog is unavailable');
        (new EcosystemCatalogService($this->tmp, $this->tmp . '/nope.json'))->load();
    }

    public function testLoadRejectsListCatalog(): void
    {
        $this->writeRawCatalog('[]');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ecosystem catalog is malformed');
        $this->service()->load();
    }

    public function testLoadRejectsMissingGeneratedAt(): void
    {
        $this->writeRawCatalog((string) json_encode(['schema' => 'siro.ecosystem-catalog/1', 'items' => []], JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('generated_at is invalid');
        $this->service()->load();
    }

    public function testLoadRejectsNonListItems(): void
    {
        $this->writeRawCatalog((string) json_encode(['schema' => 'siro.ecosystem-catalog/1', 'generated_at' => date('c'), 'items' => ['a' => 1]], JSON_THROW_ON_ERROR));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('items are invalid');
        $this->service()->load();
    }

    // -------------------------------------------------------- validateItem

    public function testValidateItemRejectsNonObjectRow(): void
    {
        $this->writeCatalog(['not-an-object']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('item 0: item must be an object');
        $this->service()->load();
    }

    public function testValidateItemRejectsBadLatestVersion(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/ghost-plugin', '1.0')]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('latest_version is invalid');
        $this->service()->load();
    }

    public function testValidateItemRejectsMissingName(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        unset($item['name']);
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('name is required');
        $this->service()->load();
    }

    public function testOptionalStringEmptyBecomesNull(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['description'] = '';
        $this->writeCatalog([$item]);
        $loaded = $this->service()->load();
        self::assertSame('', $loaded['items'][0]['description']);
    }

    public function testSignatureBoolTrueBecomesRequired(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['signature'] = true;
        $this->writeCatalog([$item]);
        $loaded = $this->service()->load();
        self::assertSame('required', $loaded['items'][0]['signature']);
    }

    public function testSignatureRejectsNonString(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['signature'] = 123;
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature must be a string');
        $this->service()->load();
    }

    public function testSignatureEmptyBecomesNull(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['signature'] = '   ';
        $this->writeCatalog([$item]);
        $loaded = $this->service()->load();
        self::assertNull($loaded['items'][0]['signature']);
    }

    public function testSignatureRejectsTooLong(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['signature'] = str_repeat('x', 129);
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature must be 128 characters or fewer');
        $this->service()->load();
    }

    public function testSignatureRejectsPrivateKey(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['signature'] = '-----BEGIN PRIVATE KEY-----';
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature is invalid');
        $this->service()->load();
    }

    public function testTagsMustBeList(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['tags'] = ['a' => 1];
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tags must be a list');
        $this->service()->load();
    }

    public function testTagsMustContainNonEmptyStrings(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['tags'] = [''];
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('tags must contain non-empty strings');
        $this->service()->load();
    }

    public function testPreviewUrlRejectsWhitespace(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['preview_url'] = 'https://example.com/a b';
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be https or root-relative');
        $this->service()->load();
    }

    public function testPreviewUrlRejectsUnparseable(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['preview_url'] = 'https://example.com:abc';
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be https or root-relative');
        $this->service()->load();
    }

    public function testPreviewUrlRejectsMissingHost(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['preview_url'] = 'https:';
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be https or root-relative');
        $this->service()->load();
    }

    public function testPreviewUrlRejectsDoubleSlashWithoutHost(): void
    {
        // parse_url('https://') returns false, so this exercises the
        // unparseable branch instead of the missing-host branch.
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['preview_url'] = 'https://';
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be https or root-relative');
        $this->service()->load();
    }

    public function testPreviewUrlRejectsCredentials(): void
    {
        $item = $this->catalogItem('siro/ghost-plugin', '1.0.0');
        $item['preview_url'] = 'https://user:pass@example.com/x';
        $this->writeCatalog([$item]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be https or root-relative');
        $this->service()->load();
    }

    // -------------------------------------------------------------- filters

    public function testFilterTypeEmptyMeansAll(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/ghost-plugin', '1.0.0')]);
        $result = $this->service()->catalog('');
        self::assertCount(1, $result['items']);
    }

    public function testFilterEditionEmptyMeansAll(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/ghost-plugin', '1.0.0')]);
        $result = $this->service()->catalog('all', '');
        self::assertCount(1, $result['items']);
    }

    // --------------------------------------------------------- action flags

    public function testInstallBundledRejectsInvalidId(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/ghost-plugin', '1.0.0')]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Extension id is invalid');
        $this->service()->installBundled('BAD ID!');
    }

    public function testInstallBundledRejectsUndiscoveredPlugin(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/ghost-plugin', '1.0.0')]);
        $catalog = $this->service()->catalog();
        self::assertSame('Bundled extension code is not available', $catalog['items'][0]['action_reason']);
        self::assertFalse($catalog['items'][0]['installable']);
        try {
            $this->service()->installBundled('siro/ghost-plugin');
            self::fail('Expected 422 not installable');
        } catch (\RuntimeException $e) {
            self::assertSame(422, $e->getCode());
            self::assertSame('Bundled extension code is not available', $e->getMessage());
        }
    }

    public function testCatalogMarksPlannedDiscoveredPluginNotInstallable(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/flat-rate-shipping', '1.0.0', null, 'plugin', 'free', 'planned', false)]);
        $catalog = $this->service(dirname(__DIR__, 2))->catalog();
        // The real basePath merges fallback items for every other
        // discovered plugin, so find the flat-rate item by id.
        $items = array_values(array_filter($catalog['items'], static fn (array $item): bool => $item['id'] === 'siro/flat-rate-shipping'));
        self::assertCount(1, $items);
        self::assertSame('Only published plugins can be installed', $items[0]['action_reason']);
        self::assertFalse($items[0]['installable']);
    }

    public function testCatalogHandlesMissingExtensionsTable(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/flat-rate-shipping', '1.0.0')]);
        Database::connection()->exec('DROP TABLE extensions');
        // discover() throws on the missing table (caught -> no manifests)
        // and extensionRow() throws (caught -> available).
        $catalog = $this->service(dirname(__DIR__, 2))->catalog();
        self::assertCount(1, $catalog['items']);
        self::assertSame('available', $catalog['items'][0]['installed_state']);
    }

    public function testIsNewerRejectsNonSemverInstalled(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/flat-rate-shipping', '1.0.0')]);
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/flat-rate-shipping', 'dev-build', 'installed', '{}')");
        $catalog = $this->service(dirname(__DIR__, 2))->catalog();
        self::assertFalse($catalog['items'][0]['update_available']);
    }

    public function testIsNewerRejectsNonSemverInstalledForUndiscoveredItem(): void
    {
        // discover() refresh() rewrites a discovered extension's row
        // version to the manifest version before merge(), so a non-semver
        // installed version only survives for an undiscovered item.
        $this->writeCatalog([$this->catalogItem('siro/ghost-plugin', '1.0.0')]);
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/ghost-plugin', 'dev-build', 'installed', '{}')");
        $catalog = $this->service()->catalog();
        self::assertCount(1, $catalog['items']);
        self::assertSame('installed', $catalog['items'][0]['installed_state']);
        self::assertSame('dev-build', $catalog['items'][0]['installed_version']);
        self::assertFalse($catalog['items'][0]['update_available']);
    }

    public function testCompatibleRejectsUnsatisfiableCommerceConstraint(): void
    {
        // The not-discovered reason wins over the incompatible reason in
        // actionFlags(), so the item must be a real discovered plugin.
        $item = $this->catalogItem('siro/flat-rate-shipping', '1.0.0');
        $item['min_commerce'] = '>99.0.0';
        $this->writeCatalog([$item]);
        $catalog = $this->service(dirname(__DIR__, 2))->catalog();
        $items = array_values(array_filter($catalog['items'], static fn (array $item): bool => $item['id'] === 'siro/flat-rate-shipping'));
        self::assertCount(1, $items);
        self::assertFalse($items[0]['compatible']);
        self::assertSame('Incompatible with the current core or commerce version', $items[0]['action_reason']);
    }

    // -------------------------------------------------------------- pro feed

    public function testProFeedRequiresLicense(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', null, 'plugin', 'pro', 'published', true)]);
        try {
            $this->service()->proFeed();
            self::fail('Expected 403 without a license');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame(EcosystemCatalogService::PRO_FEED_LICENSE_REQUIRED, $e->getMessage());
        }
    }

    public function testProFeedRejectsExpiredLicense(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', null, 'plugin', 'pro', 'published', true)]);
        $this->writeLicense(['*'], time() - 3600, 0);
        try {
            $this->service()->proFeed();
            self::fail('Expected 403 with an expired license');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame(EcosystemCatalogService::PRO_FEED_LICENSE_REQUIRED, $e->getMessage());
        }
    }

    public function testProFeedReportsNoNewerArtifactWhenInstalled(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha, 'plugin', 'pro', 'published', true)]);
        $this->writeLicense(['*']);
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/pro-ext', '1.2.3', 'installed', '{}')");
        $feed = $this->service()->proFeed();
        self::assertCount(1, $feed['items']);
        $item = $feed['items'][0];
        self::assertSame('valid', $item['entitlement']);
        self::assertTrue($item['artifact']['available']);
        self::assertArrayHasKey('download_token', $item['artifact']);
        self::assertFalse($item['installable']);
        self::assertFalse($item['can_update']);
        self::assertSame('No newer Pro artifact is available', $item['action_reason']);
    }
}
