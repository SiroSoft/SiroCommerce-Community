<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ProArtifactService;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * ProArtifactService gap coverage for the lines the main
 * ProArtifactServiceTest does not reach: download() failure paths,
 * install() version-mismatch / symlink-escape / corrupt-zip /
 * missing-manifest paths, tokenKey() fallbacks, and verifyToken()
 * malformed-token branches.
 *
 * Deliberately NOT covered here (see report):
 * - line 162 (install targetVersion invalid): normalizeVersion() throws
 *   for a bad explicit version and the catalog-validated latest_version
 *   is always a valid semver, so targetVersion can never be invalid.
 * - lines 216-217 (defaultBasePath BASE_PATH branch): defining BASE_PATH
 *   would pollute the shared phpunit process for every later test.
 * - line 260 (assertInstallableItem update + null latest_version):
 *   catalog validation requires latest_version.
 * - line 373 (artifactPath invalid id/version): verifyToken() enforces
 *   the patterns before claims reach artifactPath, and metadata/install
 *   use catalog-validated values.
 * - line 406 (hasSignature statIndex non-array): the loop bounds
 *   guarantee a valid index.
 * - line 448 (syncRegistry installed-row return): install() throws at
 *   the already-installed guard before syncRegistry whenever the row
 *   is in an installed state.
 * - lines 595/596/599/600 (tokenKey write/rename failures): failure
 *   branches of the key-file generation; not forceable without
 *   breaking the filesystem for the whole process. (The mkdir
 *   failure, line 591, IS covered: a file in place of the key dir.)
 */
final class ProArtifactServiceGapTest extends TestCase
{
    private string $tmp = '';

    private string $artifactDir = '';

    private string $catalogPath = '';

    /** @var array<string, string|null> */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'PRO_ARTIFACT_DIR',
        'PRO_ARTIFACT_TOKEN_KEY',
        'APP_KEY',
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_SIGNING_PRIVATE_KEY',
        'EXTENSION_SIGNING_PUBLIC_KEY',
        'EXTENSION_SIGNING_PUBLIC_KEYS',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/siro-pro-gap-' . bin2hex(random_bytes(6));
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

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function unsetEnv(string $key): void
    {
        unset($_ENV[$key]);
        putenv($key);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    private function service(): ProArtifactService
    {
        return new ProArtifactService($this->tmp, $this->catalogPath, null, []);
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

    /** @param array<int, string> $extensions */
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

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        self::assertIsString($decoded);
        return $decoded;
    }

    private function tokenKeyForOverride(): string
    {
        return hash('sha256', 'test-token-key-1234567890', true);
    }

    // -------------------------------------------------------------- download

    public function testDownloadReturns404WhenArtifactDeleted(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        $token = $this->service()->issueToken('siro/pro-ext', '1.2.3', $sha);
        unlink($zip);
        try {
            $this->service()->resolveDownload($token);
            self::fail('Expected 404 for a deleted artifact');
        } catch (\RuntimeException $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('Pro artifact is not available', $e->getMessage());
        }
    }

    public function testDownloadRejectsCatalogChecksumMismatch(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        $sha = (string) hash_file('sha256', $zip);
        // Token sha matches the file; the catalog pins a different hash.
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', str_repeat('b', 64))]);
        $this->writeLicense(['*']);
        $token = $this->service()->issueToken('siro/pro-ext', '1.2.3', $sha);
        try {
            $this->service()->resolveDownload($token);
            self::fail('Expected 409 for a catalog checksum mismatch');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('Pro artifact checksum does not match', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- install

    public function testInstallRejectsVersionMismatch(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        // Rename the 1.2.3 artifact so it answers for 1.2.4: the zip
        // manifest still says 1.2.3.
        $renamed = $this->artifactDir . '/siro-pro-ext-1.2.4.zip';
        rename($zip, $renamed);
        $sha = (string) hash_file('sha256', $renamed);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.4', $sha)]);
        $this->writeLicense(['*']);
        try {
            $this->service()->install('siro/pro-ext', '1.2.4');
            self::fail('Expected 409 for a version mismatch');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('Pro artifact version does not match the catalog', $e->getMessage());
        }
    }

    public function testDefaultBasePathFallsBackToBackendDir(): void
    {
        $service = new ProArtifactService();
        $meta = $service->metadata(['id' => 'BAD ID', 'latest_version' => '1.2']);
        self::assertFalse($meta['available']);
        self::assertSame('Artifact metadata is invalid', $meta['reason']);
    }

    public function testInstallRejectsSymlinkedArtifactOutsideDir(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        $outside = $this->tmp . '/outside-copy.zip';
        copy($zip, $outside);
        unlink($zip);
        symlink($outside, $zip);
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 404 for a symlinked-out artifact');
        } catch (\RuntimeException $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('Signed Pro artifact is not available', $e->getMessage());
        }
    }

    public function testInstallRejectsCorruptUnsignedArtifact(): void
    {
        $garbage = $this->artifactDir . '/siro-pro-ext-1.2.3.zip';
        file_put_contents($garbage, 'this is not a zip file');
        $sha = (string) hash_file('sha256', $garbage);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 422 for an unsigned artifact');
        } catch (\RuntimeException $e) {
            self::assertSame(422, $e->getCode());
            self::assertSame('Pro artifact is not signed', $e->getMessage());
        }
    }

    public function testInstallWithoutManifestOrRowReturns500(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        // extensionClasses=[] discovers nothing and no extensions row is
        // seeded, so syncRegistry has neither a manifest nor a row.
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 500 with no manifest and no row');
        } catch (\RuntimeException $e) {
            self::assertSame(500, $e->getCode());
            self::assertSame('Extension manifest could not be loaded after install', $e->getMessage());
        }
    }

    public function testUpdateRejectsNonSemverInstalledVersion(): void
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.4');
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.4', $sha)]);
        $this->writeLicense(['*']);
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/pro-ext', 'dev-build', 'installed', '{}')");
        try {
            $this->service()->install('siro/pro-ext', '1.2.4', true);
            self::fail('Expected 409 with a non-semver installed version');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('No newer Pro artifact is available', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ verifyToken

    public function testVerifyTokenRejectsUndecodablePayload(): void
    {
        $key = $this->tokenKeyForOverride();
        $signature = $this->base64UrlEncode(hash_hmac('sha256', '!!!', $key, true));
        try {
            $this->service()->resolveDownload('!!!.' . $signature);
            self::fail('Expected 403 for an undecodable token payload');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame('Artifact download token is invalid', $e->getMessage());
        }
    }

    public function testVerifyTokenRejectsMalformedJsonPayload(): void
    {
        $key = $this->tokenKeyForOverride();
        $payload = $this->base64UrlEncode('not json');
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
        try {
            $this->service()->resolveDownload($payload . '.' . $signature);
            self::fail('Expected 403 for a malformed JSON token payload');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame('Artifact download token is invalid', $e->getMessage());
        }
    }

    public function testVerifyTokenRejectsWrongShapeClaims(): void
    {
        $key = $this->tokenKeyForOverride();
        $claims = ['v' => 2, 'id' => 'siro/pro-ext', 'version' => '1.2.3', 'sha256' => str_repeat('a', 64), 'exp' => time() + 300];
        $payload = $this->base64UrlEncode((string) json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
        try {
            $this->service()->resolveDownload($payload . '.' . $signature);
            self::fail('Expected 403 for wrong-shape token claims');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame('Artifact download token is invalid', $e->getMessage());
        }
    }

    public function testVerifyTokenRejectsPatternMismatchClaims(): void
    {
        $key = $this->tokenKeyForOverride();
        $claims = ['v' => 1, 'id' => 'bad id!', 'version' => '1.2.3', 'sha256' => str_repeat('a', 64), 'exp' => time() + 300];
        $payload = $this->base64UrlEncode((string) json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
        try {
            $this->service()->resolveDownload($payload . '.' . $signature);
            self::fail('Expected 403 for pattern-mismatched token claims');
        } catch (\RuntimeException $e) {
            self::assertSame(403, $e->getCode());
            self::assertSame('Artifact download token is invalid', $e->getMessage());
        }
    }

    // --------------------------------------------------------------- tokenKey

    public function testTokenKeyFallsBackToAppKey(): void
    {
        $this->unsetEnv('PRO_ARTIFACT_TOKEN_KEY');
        $this->setEnv('APP_KEY', 'test-app-key-1234567890abcd');
        $token = $this->service()->issueToken('siro/pro-ext', '1.2.3', str_repeat('a', 64));
        [$payload, $signature] = explode('.', $token, 2);
        $expectedKey = hash('sha256', 'test-app-key-1234567890abcd|pro-artifact', true);
        $expectedSignature = hash_hmac('sha256', $payload, $expectedKey, true);
        self::assertSame($expectedSignature, $this->base64UrlDecode($signature));
    }

    public function testTokenKeyReadsStoredKeyFile(): void
    {
        $this->unsetEnv('PRO_ARTIFACT_TOKEN_KEY');
        $this->unsetEnv('APP_KEY');
        $keyDir = $this->tmp . '/storage/framework';
        mkdir($keyDir, 0777, true);
        $rawKey = random_bytes(32);
        file_put_contents($keyDir . '/pro-artifact.token.key', bin2hex($rawKey));
        $token = $this->service()->issueToken('siro/pro-ext', '1.2.3', str_repeat('a', 64));
        [$payload, $signature] = explode('.', $token, 2);
        $expectedSignature = hash_hmac('sha256', $payload, $rawKey, true);
        self::assertSame($expectedSignature, $this->base64UrlDecode($signature));
    }

    public function testTokenKeyGeneratesAndPersistsKeyFile(): void
    {
        $this->unsetEnv('PRO_ARTIFACT_TOKEN_KEY');
        $this->unsetEnv('APP_KEY');
        $keyFile = $this->tmp . '/storage/framework/pro-artifact.token.key';
        self::assertFileDoesNotExist($keyFile);
        $token = $this->service()->issueToken('siro/pro-ext', '1.2.3', str_repeat('a', 64));
        self::assertFileExists($keyFile);
        $stored = trim((string) file_get_contents($keyFile));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $stored);
        self::assertSame(0600, fileperms($keyFile) & 0777);
        $rawKey = (string) hex2bin($stored);
        [$payload, $signature] = explode('.', $token, 2);
        self::assertSame(hash_hmac('sha256', $payload, $rawKey, true), $this->base64UrlDecode($signature));
        // A second issue reuses the stored file instead of regenerating it.
        $second = $this->service()->issueToken('siro/pro-ext', '1.2.3', str_repeat('a', 64));
        [$payload2, $signature2] = explode('.', $second, 2);
        self::assertSame(hash_hmac('sha256', $payload2, $rawKey, true), $this->base64UrlDecode($signature2));
    }

    public function testTokenKeyFailsWhenKeyDirIsAFile(): void
    {
        $this->unsetEnv('PRO_ARTIFACT_TOKEN_KEY');
        $this->unsetEnv('APP_KEY');
        mkdir($this->tmp . '/storage', 0777, true);
        file_put_contents($this->tmp . '/storage/framework', 'not a directory');
        try {
            $this->service()->issueToken('siro/pro-ext', '1.2.3', str_repeat('a', 64));
            self::fail('Expected 500 when the key directory cannot be created');
        } catch (\RuntimeException $e) {
            self::assertSame(500, $e->getCode());
            self::assertSame('Artifact download token is not configured', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ artifactDir

    public function testArtifactDirUsesDefaultWhenEnvUnset(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', str_repeat('a', 64))]);
        $this->writeLicense(['*']);
        $this->unsetEnv('PRO_ARTIFACT_DIR');
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 404 when the default artifact dir holds no artifact');
        } catch (\RuntimeException $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('Signed Pro artifact is not available', $e->getMessage());
        }
    }

    public function testArtifactDirJoinsRelativeConfiguredPath(): void
    {
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', str_repeat('a', 64))]);
        $this->writeLicense(['*']);
        $this->setEnv('PRO_ARTIFACT_DIR', 'rel-artifacts');
        try {
            $this->service()->install('siro/pro-ext');
            self::fail('Expected 404 when the relative artifact dir holds no artifact');
        } catch (\RuntimeException $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('Signed Pro artifact is not available', $e->getMessage());
        }
    }
}
