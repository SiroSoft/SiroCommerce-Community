<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Extension\Application\ExtensionLicenseIssuer;
use App\Modules\Extension\Application\ExtensionLicenseService;
use App\Modules\Extension\Application\ExtensionLicenseStore;
use PHPUnit\Framework\TestCase;

/**
 * Lane-A round 21: coverage for ExtensionLicenseService evaluate/claims arms,
 * ExtensionLicenseIssuer validation arms, and ExtensionLicenseStore failure arms.
 *
 * Service malformed-payload cases are signed manually (the issuer rejects
 * them before signing), mirroring the service's own canonical JSON + RSA-SHA256.
 */
final class ExtensionLicenseCoverageTest extends TestCase
{
    private const ENV_KEYS = [
        'EXTENSION_LICENSE_PRIVATE_KEY',
        'EXTENSION_LICENSE_PRIVATE_KEY_FILE',
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_LICENSE_PUBLIC_KEY_FILE',
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_STORE_FILE',
    ];

    /** @var array<string, string> */
    private array $originalEnv = [];

    /** @var array<string, string> */
    private array $originalPutenv = [];

    private string $tempDir;

    private string $privateKeyPem = '';

    private string $publicKeyPem = '';

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $_ENV)) {
                $env = $_ENV[$key];
                $this->originalEnv[$key] = is_scalar($env) ? (string) $env : '';
            }
            $putenv = getenv($key);
            if ($putenv !== false) {
                $this->originalPutenv[$key] = $putenv;
            }
            $this->setEnv($key, null);
        }

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-lic-cov-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);

        [$this->privateKeyPem, $this->publicKeyPem] = $this->generateKeyPair();
        $this->setEnv('EXTENSION_LICENSE_PRIVATE_KEY', $this->privateKeyPem);
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $this->publicKeyPem);
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $this->originalEnv)) {
                $this->setEnv($key, $this->originalEnv[$key]);
            } elseif (array_key_exists($key, $this->originalPutenv)) {
                $this->setEnv($key, $this->originalPutenv[$key]);
            } else {
                $this->setEnv($key, null);
            }
        }

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_dir($file)) {
                    foreach (glob($file . DIRECTORY_SEPARATOR . '*') ?: [] as $inner) {
                        @unlink($inner);
                    }
                    @rmdir($file);
                } else {
                    @unlink($file);
                }
            }
            @rmdir($this->tempDir);
        }
    }

    // ---- ExtensionLicenseService::evaluate() / claims() arms ----

    public function testServiceRejectsNonArrayDocument(): void
    {
        // A raw JSON string is treated as a file path by load(); the
        // non-array-document arm is reachable through a file whose contents
        // decode to a non-array (evaluate() line: !is_array($document)).
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'not-a-doc.json';
        self::assertNotFalse(file_put_contents($path, '"just-a-string"'));
        $status = (new ExtensionLicenseService())->load($path);
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceRejectsDocumentWithoutPayloadOrSignature(): void
    {
        $status = (new ExtensionLicenseService())->load((string) json_encode(['payload' => 'nope'], JSON_THROW_ON_ERROR));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);

        $status = (new ExtensionLicenseService())->load((string) json_encode(['payload' => ['edition' => 'pro'], 'signature' => ''], JSON_THROW_ON_ERROR));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceRejectsInvalidPublicKey(): void
    {
        $json = $this->signDocument($this->payload());
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', 'not-a-public-key');
        $status = (new ExtensionLicenseService())->load($json);
        self::assertFalse($status['ok']);
        self::assertSame('public_key_invalid', $status['reason']);
    }

    public function testServiceRejectsMissingLicenseId(): void
    {
        $payload = $this->payload();
        unset($payload['license_id']);
        $status = (new ExtensionLicenseService())->load($this->signDocument($payload));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceRejectsNonListExtensionsAndFeatures(): void
    {
        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['extensions' => 'siro/alpha'])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);

        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['features' => 42])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceRejectsEmptyStringListItem(): void
    {
        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['extensions' => ['siro/alpha', '']])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceRejectsEmptyTimestamp(): void
    {
        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['not_before' => ''])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceAcceptsNumericStringTimestamps(): void
    {
        $now = time();
        $payload = $this->payload([
            'not_before' => (string) ($now - 60),
            'expires_at' => (string) ($now + 3600),
        ]);
        $status = (new ExtensionLicenseService())->load($this->signDocument($payload));
        self::assertTrue($status['ok'], $status['reason']);
        self::assertSame('valid', $status['reason']);
    }

    public function testServiceRejectsUnparseableTimestamp(): void
    {
        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['expires_at' => 'not-a-date'])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceAcceptsNumericStringGraceDays(): void
    {
        $payload = $this->payload(['grace_days' => '7']);
        $status = (new ExtensionLicenseService())->load($this->signDocument($payload));
        self::assertTrue($status['ok'], $status['reason']);
        $expires = strtotime((string) $status['expires_at']);
        self::assertNotFalse($expires);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $expires + 7 * 86400), $status['grace_until']);
    }

    public function testServiceRejectsNegativeAndNonNumericGraceDays(): void
    {
        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['grace_days' => '-3'])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);

        $status = (new ExtensionLicenseService())->load($this->signDocument($this->payload(['grace_days' => ['x']])));
        self::assertFalse($status['ok']);
        self::assertSame('malformed_license', $status['reason']);
    }

    public function testServiceAcceptsEscapedNewlinePublicKey(): void
    {
        $json = $this->signDocument($this->payload());
        $escaped = str_replace("\n", '\\n', $this->publicKeyPem);
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $escaped);
        $status = (new ExtensionLicenseService())->load($json);
        self::assertTrue($status['ok'], $status['reason']);
    }

    // ---- ExtensionLicenseIssuer validation arms ----

    public function testIssuerRejectsIssuedAfterExpiry(): void
    {
        $now = time();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('issued_at must not be later than expires_at');
        (new ExtensionLicenseIssuer())->issue($this->payload([
            'issued_at' => $now + 7200,
            'expires_at' => $now + 3600,
        ]));
    }

    public function testIssuerRejectsNotBeforeAtOrAfterExpiry(): void
    {
        $now = time();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not_before must be earlier than expires_at');
        (new ExtensionLicenseIssuer())->issue($this->payload([
            'not_before' => $now + 3600,
            'expires_at' => $now + 3600,
        ]));
    }

    public function testIssuerRejectsNonArrayLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('limits must be an object/array when supplied');
        (new ExtensionLicenseIssuer())->issue($this->payload(['limits' => 'not-an-array']));
    }

    public function testIssuerKeepsKidAndRejectsEmptyKid(): void
    {
        $document = (new ExtensionLicenseIssuer())->issueDocument($this->payload(['kid' => 'key-1']));
        self::assertSame('key-1', $document['payload']['kid']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kid must be a non-empty string');
        (new ExtensionLicenseIssuer())->issue($this->payload(['kid' => '  ']));
    }

    public function testIssuerRejectsNonListExtensionsAndEmptyItems(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('extensions must be a list of strings or "*"');
        (new ExtensionLicenseIssuer())->issue($this->payload(['extensions' => 'siro/alpha']));
    }

    public function testIssuerRejectsEmptyStringListItem(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('extensions must contain only non-empty strings');
        (new ExtensionLicenseIssuer())->issue($this->payload(['extensions' => ['siro/alpha', '']]));
    }

    public function testIssuerCollapsesWildcardListItem(): void
    {
        $document = (new ExtensionLicenseIssuer())->issueDocument($this->payload(['extensions' => ['siro/alpha', '*']]));
        self::assertSame(['*'], $document['payload']['extensions']);
    }

    public function testIssuerRejectsEmptyAndInvalidTimestamps(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('issued_at must be a timestamp');
        (new ExtensionLicenseIssuer())->issue($this->payload(['issued_at' => '']));
    }

    public function testIssuerRejectsInvalidIsoTimestamp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('issued_at must be a valid ISO8601 timestamp');
        (new ExtensionLicenseIssuer())->issue($this->payload(['issued_at' => 'not-a-date']));
    }

    public function testIssuerRejectsNegativeGraceDays(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('grace_days must be a non-negative integer');
        (new ExtensionLicenseIssuer())->issue($this->payload(['grace_days' => -1]));
    }

    public function testIssuerAcceptsEscapedNewlinePrivateKey(): void
    {
        $escaped = str_replace("\n", '\\n', $this->privateKeyPem);
        $this->setEnv('EXTENSION_LICENSE_PRIVATE_KEY', $escaped);
        $json = (new ExtensionLicenseIssuer())->issue($this->payload());
        self::assertTrue((new ExtensionLicenseService())->load($json)['ok']);
    }

    public function testIssuerRejectsMissingPrivateKeyFile(): void
    {
        $this->setEnv('EXTENSION_LICENSE_PRIVATE_KEY', null);
        $this->setEnv('EXTENSION_LICENSE_PRIVATE_KEY_FILE', $this->tempDir . DIRECTORY_SEPARATOR . 'missing.pem');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not configured');
        (new ExtensionLicenseIssuer())->issue($this->payload());
    }

    // NOTE: issuer line 59 (openssl_sign failure) is unforceable in this
    // build: OPENSSL_KEYTYPE_ED25519 is not defined, and RSA/EC keys sign
    // successfully — there is no available key type that makes openssl_sign
    // return false for a key that passed privateKey() validation.

    // ---- ExtensionLicenseStore arms ----

    public function testStorePathAndMissingRead(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'active.json';
        $store = new ExtensionLicenseStore(null, $path);
        self::assertSame($path, $store->path());
        self::assertFalse($store->exists());
        self::assertNull($store->read());
        self::assertFalse($store->remove());
    }

    public function testStoreWriteReadRemoveRoundTrip(): void
    {
        $store = new ExtensionLicenseStore(null, $this->tempDir . DIRECTORY_SEPARATOR . 'active.json');
        $json = $this->signDocument($this->payload());
        $store->write($json);
        self::assertTrue($store->exists());
        self::assertSame($json, $store->read());
        self::assertTrue($store->remove());
        self::assertFalse($store->exists());
    }

    public function testStoreRejectsEmptyDocument(): void
    {
        $store = new ExtensionLicenseStore(null, $this->tempDir . DIRECTORY_SEPARATOR . 'active.json');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('License document is empty.');
        $store->write('   ');
    }

    public function testStoreReadReturnsNullForInvalidStoredJson(): void
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'active.json';
        self::assertNotFalse(file_put_contents($path, 'not json at all'));
        $store = new ExtensionLicenseStore(null, $path);
        self::assertNull($store->read());
    }

    public function testStoreFailsWhenDirectoryCannotBePrepared(): void
    {
        $blocker = $this->tempDir . DIRECTORY_SEPARATOR . 'blocker';
        self::assertNotFalse(file_put_contents($blocker, 'x'));
        $store = new ExtensionLicenseStore(null, $blocker . DIRECTORY_SEPARATOR . 'licenses' . DIRECTORY_SEPARATOR . 'active.json');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to prepare the license storage directory.');
        $store->write($this->signDocument($this->payload()));
    }

    public function testStoreFailsToCommitWhenTargetIsDirectory(): void
    {
        $targetDir = $this->tempDir . DIRECTORY_SEPARATOR . 'active.json';
        mkdir($targetDir, 0775, true);
        $store = new ExtensionLicenseStore(null, $targetDir);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to commit the license storage file.');
        $store->write($this->signDocument($this->payload()));
    }

    public function testStoreUsesExplicitBasePath(): void
    {
        $store = new ExtensionLicenseStore($this->tempDir);
        self::assertSame(
            $this->tempDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'licenses' . DIRECTORY_SEPARATOR . 'active.json',
            $store->path()
        );
    }

    // ---- helpers ----

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        $now = time();
        $payload = [
            'license_id' => 'lic_cov',
            'customer_id' => 'cust_1',
            'edition' => 'pro',
            'extensions' => ['siro/alpha'],
            'features' => ['reports'],
            'issued_at' => gmdate('Y-m-d\TH:i:s\Z', $now - 60),
            'not_before' => gmdate('Y-m-d\TH:i:s\Z', $now - 60),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 3600),
            'grace_days' => 30,
        ];
        foreach ($overrides as $key => $value) {
            $payload[$key] = $value;
        }

        return $payload;
    }

    /** Sign a payload manually (bypasses issuer validation). */
    private function signDocument(array $payload): string
    {
        $canonical = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        self::assertTrue(
            (bool) @openssl_sign($canonical, $signature, $this->privateKeyPem, OPENSSL_ALGO_SHA256),
            'manual signing failed'
        );

        return (string) json_encode([
            'payload' => $payload,
            'signature' => base64_encode($signature),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{0: string, 1: string} */
    private function generateKeyPair(): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($key, 'Unable to generate RSA key pair for license tests');
        $privatePem = '';
        self::assertTrue(openssl_pkey_export($key, $privatePem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);

        return [$privatePem, $details['key']];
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
