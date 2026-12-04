<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EcosystemCatalogController;
use App\Modules\Extension\Application\EcosystemCatalogService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ProArtifactService;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * EcosystemCatalogController: catalog/updates over the real shipped
 * catalog, install over real discovery, and the Pro download/mutation
 * paths via an injected artifact service built on a temp base path.
 *
 * Deliberately NOT covered here (see report):
 * - lines 53-54, 66-67 (catalog/updates Throwable catch): only reachable
 *   if the shipped resources/ecosystem/catalog.json is corrupt.
 * - line 64-65 (updates IAE catch): updates() cannot throw
 *   InvalidArgumentException.
 * - line 84, 145-146, 181-182 (generic Throwable catches): need a
 *   non-RuntimeException Error out of the services; no reachable path.
 * - line 114 (update() success): no bundled item has catalog latest
 *   newer than its manifest version, and discover() refresh() syncs
 *   installed rows to the manifest version, so can_update is never
 *   true through the real catalog.
 * - line 142 (proArtifactDownload IAE catch): validate() throws
 *   ValidationException (a RuntimeException) for a missing token
 *   before Arr::requiredStr() can throw InvalidArgumentException.
 * - line 223 (mutationFailure 500 arm): no reachable installBundled /
 *   updateBundled failure carries a code outside 404/409/422.
 */
final class EcosystemCatalogControllerTest extends TestCase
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
        // Temp base INSIDE the backend tree: Response::download() refuses
        // files outside the project directory (getcwd()), so a
        // sys_get_temp_dir() artifact could never return 200 here.
        $this->tmp = dirname(__DIR__, 2) . '/storage/tests/siro-eco-ctl-' . bin2hex(random_bytes(6));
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

    /** @param array<string, mixed> $query @param array<string, mixed> $body @param array<string, string> $headers */
    private function req(array $query = [], array $body = [], array $headers = []): Request
    {
        return new Request('POST', '/ecosystem', $query, $headers, $body);
    }

    private function reqWithKey(array $body = []): Request
    {
        return $this->req([], $body, ['Idempotency-Key' => 'test-key-' . bin2hex(random_bytes(4))]);
    }

    private function artifactService(): ProArtifactService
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
    private function catalogItem(string $id, string $version, ?string $sha): array
    {
        return [
            'id' => $id, 'type' => 'plugin', 'edition' => 'pro', 'status' => 'published',
            'name' => 'Pro Ext', 'vendor' => 'Siro', 'latest_version' => $version,
            'license_required' => true, 'sha256' => $sha,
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
            'schema' => 'siro.extension/2', 'id' => $id, 'type' => 'module', 'version' => $version,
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
            'edition' => 'pro', 'license_id' => 'LIC-TEST-1', 'extensions' => $extensions,
            'features' => [], 'not_before' => time() - 3600,
            'expires_at' => time() + 86400, 'grace_days' => 30,
        ];
        $canonical = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        openssl_sign($canonical, $signature, $key, OPENSSL_ALGO_SHA256);
        $licensePath = $this->tmp . '/license.json';
        file_put_contents($licensePath, (string) json_encode([
            'payload' => $payload, 'signature' => base64_encode($signature),
        ], JSON_THROW_ON_ERROR));
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', (string) $details['key']);
        $this->setEnv('EXTENSION_LICENSE_FILE', $licensePath);
    }

    private function seedProFixture(): ProArtifactService
    {
        $zip = $this->buildArtifact('siro/pro-ext', '1.2.3');
        $sha = (string) hash_file('sha256', $zip);
        $this->writeCatalog([$this->catalogItem('siro/pro-ext', '1.2.3', $sha)]);
        $this->writeLicense(['*']);
        return $this->artifactService();
    }

    // -------------------------------------------------------------- catalog

    public function testWithArtifactServiceReturnsSameInstance(): void
    {
        $controller = new EcosystemCatalogController();
        $service = $this->artifactService();
        self::assertSame($controller, $controller->withArtifactService($service));
    }

    public function testCatalogReturnsRealCatalog(): void
    {
        $response = (new EcosystemCatalogController())->catalog($this->req());
        self::assertSame(200, $response->statusCode());
        $payload = $response->payload();
        self::assertSame('siro.ecosystem-catalog/1', $payload['data']['schema']);
        self::assertNotSame([], $payload['data']['items']);
    }

    public function testCatalogFilterNullFallsBackToDefault(): void
    {
        $response = (new EcosystemCatalogController())->catalog($this->req(['type' => null]));
        self::assertSame(200, $response->statusCode());
    }

    public function testCatalogFilterNonStringReturns422(): void
    {
        $response = (new EcosystemCatalogController())->catalog($this->req(['type' => ['x']]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid filter value', (string) json_encode($response->payload()));
    }

    public function testUpdatesReturnsEmptyWhenNothingOutdated(): void
    {
        $response = (new EcosystemCatalogController())->updates($this->req());
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']['items']);
    }

    // --------------------------------------------------------------- install

    public function testInstallBundledFlatRate(): void
    {
        $response = (new EcosystemCatalogController())->install($this->reqWithKey(['id' => 'siro/flat-rate-shipping']));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('installed', $response->payload()['data']['state']);
        $row = Database::select('SELECT state, version FROM extensions WHERE id = ?', ['siro/flat-rate-shipping']);
        self::assertCount(1, $row);
        self::assertSame('installed', $row[0]['state']);
        self::assertSame('1.0.0', $row[0]['version']);
    }

    // -------------------------------------------------------------- proFeed

    public function testProFeedWithBrokenCatalogReturns500(): void
    {
        $this->writeLicense(['*']);
        $broken = new EcosystemCatalogService($this->tmp, $this->tmp . '/nope.json');
        $response = (new EcosystemCatalogController($broken))->proFeed($this->req());
        self::assertSame(500, $response->statusCode());
        self::assertStringContainsString('unavailable', (string) json_encode($response->payload()));
    }

    // ------------------------------------------------------- artifact download

    public function testProArtifactDownloadReturnsFile(): void
    {
        $service = $this->seedProFixture();
        $sha = (string) hash_file('sha256', $this->artifactDir . '/siro-pro-ext-1.2.3.zip');
        $token = $service->issueToken('siro/pro-ext', '1.2.3', $sha);
        $controller = (new EcosystemCatalogController())->withArtifactService($service);
        $response = $controller->proArtifactDownload($this->req([], ['token' => $token]));
        self::assertSame(200, $response->statusCode());
    }

    public function testProArtifactDownloadWithDefaultServiceRejectsBadToken(): void
    {
        $response = (new EcosystemCatalogController())->proArtifactDownload($this->req([], ['token' => 'garbage']));
        self::assertSame(403, $response->statusCode());
    }

    // ---------------------------------------------------------- pro mutations

    public function testProInstallSucceedsWithSeededRow(): void
    {
        $service = $this->seedProFixture();
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/pro-ext', '1.2.3', 'discovered', '{}')");
        $controller = (new EcosystemCatalogController())->withArtifactService($service);
        $response = $controller->proInstall($this->reqWithKey(['id' => 'siro/pro-ext']));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('1.2.3', $response->payload()['data']['version']);
    }

    public function testProInstallAcceptsBlankVersionAsLatest(): void
    {
        $service = $this->seedProFixture();
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/pro-ext', '1.2.3', 'discovered', '{}')");
        $controller = (new EcosystemCatalogController())->withArtifactService($service);
        $response = $controller->proInstall($this->reqWithKey(['id' => 'siro/pro-ext', 'version' => '   ']));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('1.2.3', $response->payload()['data']['version']);
    }

    public function testProInstallRejectsAlreadyInstalled(): void
    {
        $service = $this->seedProFixture();
        Database::connection()->exec("INSERT INTO extensions (id, version, state, manifest_json) VALUES ('siro/pro-ext', '1.2.3', 'installed', '{}')");
        $controller = (new EcosystemCatalogController())->withArtifactService($service);
        $response = $controller->proInstall($this->reqWithKey(['id' => 'siro/pro-ext']));
        self::assertSame(409, $response->statusCode());
        self::assertStringContainsString('already installed', (string) json_encode($response->payload()));
    }

    public function testProInstallWithoutManifestOrRowReturns500(): void
    {
        $service = $this->seedProFixture();
        $controller = (new EcosystemCatalogController())->withArtifactService($service);
        $response = $controller->proInstall($this->reqWithKey(['id' => 'siro/pro-ext']));
        self::assertSame(500, $response->statusCode());
        self::assertStringContainsString('unavailable', (string) json_encode($response->payload()));
    }
}
