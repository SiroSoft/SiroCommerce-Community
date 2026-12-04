<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ExtensionAdminController;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\UploadedFile;
use Tests\TestCase;

/**
 * ExtensionAdminController: license import/remove failure paths, the
 * package-upload guards (CLI can never satisfy UploadedFile::isValid(),
 * so the .zip/install paths stay 422 here), and the lifecycle success
 * paths (install / upgrade / uninstall) for a real discovered extension.
 */
final class ExtensionAdminControllerTest extends TestCase
{
    private ExtensionAdminController $controller;

    private string $basePath;

    /** @var array<string, string|null> */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_LICENSE_STORE_FILE',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ExtensionAdminController();
        $this->basePath = dirname(__DIR__, 2);
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
        }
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
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    private function req(array $body = [], array $headers = []): Request
    {
        return new Request('POST', '/admin/extensions', [], $headers, $body);
    }

    private function reqWithKey(array $body = []): Request
    {
        return $this->req($body, ['Idempotency-Key' => 'test-key-' . Ids::new()]);
    }

    private function injectFile(Request $request, string $tmpPath, string $name = 'package.zip'): void
    {
        $ref = new \ReflectionProperty(Request::class, 'uploadedFiles');
        $ref->setAccessible(true);
        $ref->setValue($request, ['package' => new UploadedFile([
            'name' => $name, 'tmp_name' => $tmpPath, 'type' => 'application/zip',
            'size' => is_file($tmpPath) ? (int) filesize($tmpPath) : 0, 'error' => UPLOAD_ERR_OK,
        ])]);
    }

    /** Builds an RSA-signed Pro license doc and publishes its public key. */
    private function signedLicenseDoc(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $payload = [
            'edition' => 'pro',
            'license_id' => 'LIC-TEST-1',
            'extensions' => ['*'],
            'features' => [],
            'not_before' => time() - 3600,
            'expires_at' => time() + 86400,
            'grace_days' => 30,
        ];
        $canonical = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        openssl_sign($canonical, $signature, $key, OPENSSL_ALGO_SHA256);
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', (string) $details['key']);
        return (string) json_encode([
            'payload' => $payload,
            'signature' => base64_encode($signature),
        ], JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------ license

    public function testImportLicenseRejectsOversizedDocument(): void
    {
        $response = $this->controller->importLicense($this->reqWithKey(['license' => str_repeat('x', 70000)]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('too large', (string) json_encode($response->payload()));
    }

    public function testImportLicenseRejectsUnencodableArrayDocument(): void
    {
        $response = $this->controller->importLicense($this->reqWithKey(['license' => ['x' => NAN]]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('required', (string) json_encode($response->payload()));
    }

    public function testImportLicenseRejectsBadKey(): void
    {
        $response = $this->controller->importLicense($this->req(['license' => '{}']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Idempotency-Key', (string) json_encode($response->payload()));
    }

    public function testImportLicenseStoreWriteFailureReturns500(): void
    {
        $doc = $this->signedLicenseDoc();
        $blocker = tempnam(sys_get_temp_dir(), 'siro-license-blocker-');
        self::assertNotFalse($blocker);
        try {
            $this->setEnv('EXTENSION_LICENSE_STORE_FILE', $blocker . '/active.json');
            $response = $this->controller->importLicense($this->reqWithKey(['license' => $doc]));
        } finally {
            @unlink($blocker);
        }
        self::assertSame(500, $response->statusCode());
        self::assertStringContainsString('could not be stored', (string) json_encode($response->payload()));
    }

    public function testRemoveLicenseRejectsBadKey(): void
    {
        $response = $this->controller->removeLicense($this->req());
        self::assertSame(422, $response->statusCode());
    }

    public function testRemoveLicenseStoreFailureReturns500(): void
    {
        // /proc/version is a real file on a read-only mount: is_file() is
        // true, unlink() fails even as root, so remove() throws.
        $this->setEnv('EXTENSION_LICENSE_STORE_FILE', '/proc/version');
        $response = $this->controller->removeLicense($this->reqWithKey());
        self::assertSame(500, $response->statusCode());
        self::assertStringContainsString('could not be removed', (string) json_encode($response->payload()));
    }

    // ------------------------------------------------------------ packages

    public function testVerifyPackageRejectsBadKey(): void
    {
        $response = $this->controller->verifyPackage($this->req());
        self::assertSame(422, $response->statusCode());
    }

    public function testVerifyPackageRequiresRealUpload(): void
    {
        // No file at all.
        $response = $this->controller->verifyPackage($this->reqWithKey());
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('package zip is required', (string) json_encode($response->payload()));

        // A fabricated file is never a real HTTP upload in CLI, so
        // UploadedFile::isValid() is false and the guard still fires.
        $zip = tempnam(sys_get_temp_dir(), 'siro-pkg-') . '.zip';
        file_put_contents($zip, 'PK');
        try {
            $request = $this->reqWithKey();
            $this->injectFile($request, $zip);
            $response = $this->controller->verifyPackage($request);
        } finally {
            @unlink($zip);
        }
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('package zip is required', (string) json_encode($response->payload()));
    }

    public function testQitPackageRejectsBadKeyAndRequiresRealUpload(): void
    {
        $badKey = $this->controller->qitPackage($this->req());
        self::assertSame(422, $badKey->statusCode());
        $noFile = $this->controller->qitPackage($this->reqWithKey());
        self::assertSame(422, $noFile->statusCode());
        self::assertStringContainsString('package zip is required', (string) json_encode($noFile->payload()));
    }

    public function testInstallPackageRejectsBadKeyAndRequiresRealUpload(): void
    {
        $badKey = $this->controller->installPackage($this->req());
        self::assertSame(422, $badKey->statusCode());
        $noFile = $this->controller->installPackage($this->reqWithKey());
        self::assertSame(422, $noFile->statusCode());
        self::assertStringContainsString('package zip is required', (string) json_encode($noFile->payload()));
    }

    // ----------------------------------------------------------- lifecycle

    public function testInstallUnknownExtensionReturns404(): void
    {
        $response = $this->controller->install($this->reqWithKey(['id' => 'nope/missing']));
        self::assertSame(404, $response->statusCode());
        self::assertStringContainsString('not discovered', (string) json_encode($response->payload()));
    }

    public function testInstallUpgradeAndUninstallFlatRate(): void
    {
        $id = 'siro/flat-rate-shipping';
        $installed = $this->controller->install($this->reqWithKey(['id' => $id]));
        self::assertSame(200, $installed->statusCode(), (string) json_encode($installed->payload()));
        self::assertSame('installed', $installed->payload()['data']['state']);
        $row = Database::select('SELECT state, version FROM extensions WHERE id = ?', [$id]);
        self::assertCount(1, $row);
        self::assertSame('installed', $row[0]['state']);

        $upgraded = $this->controller->upgrade($this->reqWithKey(['id' => $id]));
        self::assertSame(200, $upgraded->statusCode(), (string) json_encode($upgraded->payload()));
        self::assertSame('enabled', $upgraded->payload()['data']['state']);

        // NOTE (production quirk, not fixed — tests-only lane):
        // uninstall() line 317 reads $data['remove_data'] without ?? on
        // its 2nd/3rd operands, so omitting remove_data emits an
        // "Undefined array key" warning. Pass it explicitly here.
        $uninstalled = $this->controller->uninstall($this->reqWithKey(['id' => $id, 'remove_data' => false]));
        self::assertSame(200, $uninstalled->statusCode(), (string) json_encode($uninstalled->payload()));
        self::assertSame('disabled', $uninstalled->payload()['data']['state']);
        $row = Database::select('SELECT state FROM extensions WHERE id = ?', [$id]);
        self::assertSame('disabled', $row[0]['state']);
    }

    public function testUpgradeUnknownExtensionReturns404(): void
    {
        $response = $this->controller->upgrade($this->reqWithKey(['id' => 'nope/missing']));
        self::assertSame(404, $response->statusCode());
    }

    public function testHealthMissingIdReturns404(): void
    {
        // validate() throws ValidationException (a RuntimeException) for a
        // missing id, so the RuntimeException catch answers 404 — the
        // InvalidArgumentException catch above it is unreachable here
        // because validate() always throws first.
        $response = $this->controller->health($this->req([]));
        self::assertSame(404, $response->statusCode());
        self::assertStringContainsString('Validation failed', (string) json_encode($response->payload()));
    }

    public function testIndexThrowsWhenExtensionsTableMissing(): void
    {
        // describe()'s try/catch cannot save index(): discover() queries
        // the extensions table first (refresh()) and throws before any
        // describe() call happens.
        Database::connection()->exec('DROP TABLE extensions');
        $this->expectException(\PDOException::class);
        $this->controller->index($this->req([]));
    }
}
