<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\ExtensionLicenseIssueCommand;
use PHPUnit\Framework\TestCase;

/**
 * Lane-A round 21: ExtensionLicenseIssueCommand argument forms, output
 * failures, payload-file failures, and the wildcard text report.
 * The happy paths are covered by ExtensionLicenseIssuerTest.
 *
 * VERIFIED UNTESTABLE (see PROGRESS-21.md):
 * - stringValues() '*' arm (159) and non-array arm (162), join() empty
 *   arm (180): DEAD — report() receives the NORMALIZED payload, whose
 *   extensions/features are always non-empty arrays (stringList() rejects
 *   anything else), so those branches can never fire.
 */
final class ExtensionLicenseIssueCommandCoverageTest extends TestCase
{
    private string $tempDir = '';

    /** @var array<string, string|null> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup['EXTENSION_LICENSE_PRIVATE_KEY'] = getenv('EXTENSION_LICENSE_PRIVATE_KEY') ?: null;
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $pem = '';
        self::assertTrue(openssl_pkey_export($key, $pem));
        putenv('EXTENSION_LICENSE_PRIVATE_KEY=' . $pem);
        $_ENV['EXTENSION_LICENSE_PRIVATE_KEY'] = $pem;

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-issue-cov-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $value = $this->envBackup['EXTENSION_LICENSE_PRIVATE_KEY'];
        if ($value === null) {
            putenv('EXTENSION_LICENSE_PRIVATE_KEY');
            unset($_ENV['EXTENSION_LICENSE_PRIVATE_KEY']);
        } else {
            putenv('EXTENSION_LICENSE_PRIVATE_KEY=' . $value);
            $_ENV['EXTENSION_LICENSE_PRIVATE_KEY'] = $value;
        }
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function testSeparatePayloadAndOutArgs(): void
    {
        $payloadFile = $this->writePayload($this->payload());
        $out = $this->tempDir . DIRECTORY_SEPARATOR . 'license.json';

        $code = $this->runCommand(['--payload', $payloadFile, '--out', $out]);

        self::assertSame(0, $code);
        self::assertFileExists($out);
    }

    public function testRejectsMissingOutputDirectory(): void
    {
        $payloadFile = $this->writePayload($this->payload());
        $out = $this->tempDir . DIRECTORY_SEPARATOR . 'no-such-dir' . DIRECTORY_SEPARATOR . 'license.json';

        $code = $this->runCommand(['--payload=' . $payloadFile, '--out=' . $out]);

        self::assertSame(1, $code);
        self::assertFileDoesNotExist($out);
    }

    public function testFailsWhenOutputIsDirectoryWithForce(): void
    {
        $payloadFile = $this->writePayload($this->payload());
        $dir = $this->tempDir . DIRECTORY_SEPARATOR . 'adir';
        mkdir($dir);

        $code = $this->runCommand(['--payload=' . $payloadFile, '--out=' . $dir, '--force']);

        self::assertSame(1, $code);
        self::assertDirectoryExists($dir);
    }

    public function testRejectsMissingPayloadFile(): void
    {
        $code = $this->runCommand(['--payload=' . $this->tempDir . DIRECTORY_SEPARATOR . 'nope.json']);

        self::assertSame(1, $code);
    }

    public function testRejectsEmptyPayloadFile(): void
    {
        $payloadFile = $this->tempDir . DIRECTORY_SEPARATOR . 'empty.json';
        self::assertNotFalse(file_put_contents($payloadFile, "  \n"));

        self::assertSame(1, $this->runCommand(['--payload=' . $payloadFile]));
    }

    public function testRejectsInvalidJsonPayload(): void
    {
        $payloadFile = $this->tempDir . DIRECTORY_SEPARATOR . 'bad.json';
        self::assertNotFalse(file_put_contents($payloadFile, '{not json'));

        self::assertSame(1, $this->runCommand(['--payload=' . $payloadFile]));
    }

    public function testRejectsNonObjectPayload(): void
    {
        $payloadFile = $this->writePayload('"just-a-string"');

        self::assertSame(1, $this->runCommand(['--payload=' . $payloadFile]));
    }

    public function testTextReportShowsAllForWildcardExtensions(): void
    {
        $payloadFile = $this->writePayload($this->payload(['extensions' => '*']));
        $out = $this->tempDir . DIRECTORY_SEPARATOR . 'license.json';

        ob_start();
        $code = (new ExtensionLicenseIssueCommand())->run(['--payload=' . $payloadFile, '--out=' . $out]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $code);
        self::assertStringContainsString('* (all)', $output);
    }

    /** @param list<string> $args */
    private function runCommand(array $args): int
    {
        ob_start();
        $code = (new ExtensionLicenseIssueCommand())->run($args);
        ob_end_clean();

        return $code;
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        $now = time();
        $payload = [
            'license_id' => 'lic_cov',
            'customer_id' => 'cust_1',
            'edition' => 'pro',
            'extensions' => ['siro/alpha'],
            'features' => ['reports'],
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 60),
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now + 3600),
            'grace_days' => 30,
        ];

        return array_merge($payload, $overrides);
    }

    /** @param array<string, mixed>|string $payload */
    private function writePayload(array|string $payload): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'payload-' . bin2hex(random_bytes(4)) . '.json';
        $raw = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR);
        self::assertNotFalse(file_put_contents($path, $raw));

        return $path;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
