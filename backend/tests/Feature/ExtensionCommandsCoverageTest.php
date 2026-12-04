<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ExtensionCommand;
use App\Console\Commands\ExtensionCompatCommand;
use App\Console\Commands\ExtensionInstallCommand;
use App\Console\Commands\ExtensionMigrateCommand;
use App\Console\Commands\ExtensionPackCommand;
use App\Console\Commands\ExtensionQitCommand;
use App\Console\Commands\ExtensionVerifyCommand;
use App\Models\Extension;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * Lane-A round 21: CLI coverage for the extension commands.
 * Commands are plain CommandInterface::run() classes, exercised directly
 * against temp base dirs (no production code touched).
 */
final class ExtensionCommandsCoverageTest extends TestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = (string) sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ext-cmd-cov-' . uniqid();
        mkdir($this->base, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->base);
        parent::tearDown();
    }

    // ---- extension:check (ExtensionCommand) ----

    public function testCheckWithNoExtensionsReturnsOk(): void
    {
        $exit = (new ExtensionCommand($this->base))->run([]);
        self::assertSame(0, $exit);
    }

    public function testCheckValidatesManifestArray(): void
    {
        $this->writeExtension('Covcheck', 'Validone', 'cov/valid-one', <<<'PHP'
            public function manifest(): array
            {
                return [
                    'id' => 'cov/valid-one',
                    'version' => '1.2.3',
                    'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
                    'capabilities' => [],
                    'permissions' => [],
                ];
            }
            PHP);
        $exit = (new ExtensionCommand($this->base))->run([]);
        self::assertSame(0, $exit);
    }

    public function testCheckFailsOnInvalidManifest(): void
    {
        $this->writeExtension('Covcheck', 'Badone', 'cov/bad-one', <<<'PHP'
            public function manifest(): array
            {
                return [
                    'id' => 'Bad ID!',
                    'version' => 'not-a-version',
                    'requires' => [],
                    'capabilities' => [],
                    'permissions' => [],
                ];
            }
            PHP);
        $exit = (new ExtensionCommand($this->base))->run([]);
        self::assertSame(1, $exit);
    }

    public function testCheckReportsExtensionThatThrows(): void
    {
        $this->writeExtension('Covcheck', 'Throwone', 'cov/throw-one', <<<'PHP'
            public function manifest(): array
            {
                throw new \RuntimeException('boom in manifest');
            }
            PHP);
        $exit = (new ExtensionCommand($this->base))->run([]);
        self::assertSame(1, $exit);
    }

    public function testCheckFallsBackWhenNoManifestMethod(): void
    {
        $this->writeExtension('Covcheck', 'Nomanifest', 'cov/no-manifest');
        $exit = (new ExtensionCommand($this->base))->run([]);
        self::assertSame(0, $exit);
    }

    public function testCheckIgnoresNonStringManifestKeys(): void
    {
        $this->writeExtension('Covcheck', 'Mixedkeys', 'cov/mixed-keys', <<<'PHP'
            public function manifest(): array
            {
                return [
                    'id' => 'cov/mixed-keys',
                    'version' => '1.0.0',
                    'requires' => ['core' => '^1.0'],
                    'capabilities' => [],
                    'permissions' => [],
                    7 => 'dropped',
                ];
            }
            PHP);
        $exit = (new ExtensionCommand($this->base))->run([]);
        self::assertSame(0, $exit);
    }

    // ---- extension:migrate (ExtensionMigrateCommand) ----

    public function testMigrateWithNoEnabledExtensionsReportsNothing(): void
    {
        $exit = (new ExtensionMigrateCommand($this->base))->run([]);
        self::assertSame(0, $exit);
    }

    public function testMigrateRunsPendingMigration(): void
    {
        $this->writeExtension('Covmig', 'Runner', 'cov/mig-runner');
        $this->writeMigration('Covmig', 'Runner', '2026_01_01_000001_create_cov_table.php', <<<'PHP'
            return new class {
                public function up(): void
                {
                }
            };
            PHP);
        Extension::create([
            'id' => 'cov/mig-runner',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $exit = (new ExtensionMigrateCommand($this->base))->run([]);
        self::assertSame(0, $exit);
        $count = (int) Database::connection()
            ->query("SELECT COUNT(*) FROM migrations WHERE migration LIKE 'ext::cov/mig-runner::%'")
            ->fetchColumn();
        self::assertSame(1, $count);
    }

    public function testMigrateSkipsAlreadyRecordedAndDisabledExtensions(): void
    {
        $this->writeExtension('Covmig', 'Skipper', 'cov/mig-skipper');
        $this->writeMigration('Covmig', 'Skipper', '2026_01_01_000001_create_cov_table.php', <<<'PHP'
            return new class {
                public function up(): void
                {
                }
            };
            PHP);
        Extension::create([
            'id' => 'cov/mig-skipper',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        self::assertSame(0, (new ExtensionMigrateCommand($this->base))->run([]));
        // Second run: recorded migration is skipped, nothing left to do.
        self::assertSame(0, (new ExtensionMigrateCommand($this->base))->run([]));

        // A discovered (not enabled) extension is skipped entirely.
        $this->writeExtension('Covmig', 'Disabled', 'cov/mig-disabled');
        Extension::create([
            'id' => 'cov/mig-disabled',
            'version' => '1.0.0',
            'state' => 'discovered',
            'manifest_json' => '{}',
        ]);
        self::assertSame(0, (new ExtensionMigrateCommand($this->base))->run([]));
    }

    public function testMigrateFailsWhenMigrationThrows(): void
    {
        $this->writeExtension('Covmig', 'Boomer', 'cov/mig-boomer');
        $this->writeMigration('Covmig', 'Boomer', '2026_01_01_000001_bad_migration.php', <<<'PHP'
            return new class {
                public function up(): void
                {
                    throw new \RuntimeException('migration exploded');
                }
            };
            PHP);
        Extension::create([
            'id' => 'cov/mig-boomer',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $exit = (new ExtensionMigrateCommand($this->base))->run([]);
        self::assertSame(1, $exit);
    }

    public function testMigrateFailsOnInvalidMigrationFile(): void
    {
        $this->writeExtension('Covmig', 'Invalid', 'cov/mig-invalid');
        $this->writeMigration('Covmig', 'Invalid', '2026_01_01_000001_no_up.php', <<<'PHP'
            return new class {
            };
            PHP);
        Extension::create([
            'id' => 'cov/mig-invalid',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $exit = (new ExtensionMigrateCommand($this->base))->run([]);
        self::assertSame(1, $exit);
    }

    // ---- extension:install / extension:pack / extension:verify ----

    public function testInstallRequiresZipArgument(): void
    {
        self::assertSame(1, (new ExtensionInstallCommand($this->base))->run([]));
    }

    public function testInstallRejectsMissingArchive(): void
    {
        $exit = (new ExtensionInstallCommand($this->base))->run([$this->base . '/nope.zip']);
        self::assertSame(1, $exit);
    }

    public function testInstallAndPackRoundTrip(): void
    {
        $source = $this->writePackSource('siro/cov-pack', '1.0.0');
        $out = $this->base . DIRECTORY_SEPARATOR . 'cov-pack-1.0.0.zip';
        $exit = (new ExtensionPackCommand($this->base))->run([$source, '--out=' . $out]);
        self::assertSame(0, $exit);
        self::assertFileExists($out);

        // Install the packed archive into the temp base.
        $exit = (new ExtensionInstallCommand($this->base))->run([$out]);
        self::assertSame(0, $exit);
        self::assertDirectoryExists($this->base . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Extensions' . DIRECTORY_SEPARATOR . 'Siro' . DIRECTORY_SEPARATOR . 'CovPack');

        // Re-install without --force refuses (already installed).
        $exit = (new ExtensionInstallCommand($this->base))->run([$out]);
        self::assertSame(1, $exit);

        // Re-install with --force succeeds and backs the previous version up.
        $exit = (new ExtensionInstallCommand($this->base))->run([$out, '--force']);
        self::assertSame(0, $exit);
    }

    public function testPackRequiresSourceArgument(): void
    {
        self::assertSame(1, (new ExtensionPackCommand($this->base))->run([]));
    }

    public function testPackFailsOnMissingSource(): void
    {
        $exit = (new ExtensionPackCommand($this->base))->run([$this->base . '/missing-dir']);
        self::assertSame(1, $exit);
    }

    public function testPackFailsOnMissingManifest(): void
    {
        $dir = $this->base . DIRECTORY_SEPARATOR . 'empty-src';
        mkdir($dir, 0775, true);
        $exit = (new ExtensionPackCommand($this->base))->run([$dir]);
        self::assertSame(1, $exit);
    }

    public function testVerifyRequiresZipArgument(): void
    {
        self::assertSame(1, (new ExtensionVerifyCommand($this->base))->run([]));
    }

    public function testVerifyReportsValidAndInvalidPackages(): void
    {
        $source = $this->writePackSource('siro/cov-verify', '1.0.0');
        $out = $this->base . DIRECTORY_SEPARATOR . 'cov-verify-1.0.0.zip';
        self::assertSame(0, (new ExtensionPackCommand($this->base))->run([$source, '--out=' . $out]));
        self::assertSame(0, (new ExtensionVerifyCommand($this->base))->run([$out]));

        // Missing archive fails closed.
        self::assertSame(1, (new ExtensionVerifyCommand($this->base))->run([$this->base . '/nope.zip']));

        // A zip without a manifest fails verification.
        $bad = $this->base . DIRECTORY_SEPARATOR . 'bad.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($bad, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('README.md', '# nope');
        $zip->close();
        self::assertSame(1, (new ExtensionVerifyCommand($this->base))->run([$bad]));
    }

    // ---- extension:compat (ExtensionCompatCommand) ----

    public function testCompatRequiresPathArgument(): void
    {
        self::assertSame(1, (new ExtensionCompatCommand())->run([]));
    }

    public function testCompatFailsOnMissingDirectory(): void
    {
        $exit = (new ExtensionCompatCommand())->run([$this->base . '/missing-dir']);
        self::assertSame(1, $exit);
    }

    public function testCompatAnalyzesBagistoPackage(): void
    {
        $dir = $this->base . DIRECTORY_SEPARATOR . 'bagisto-pkg';
        mkdir($dir . DIRECTORY_SEPARATOR . 'Config', 0775, true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'Providers', 0775, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'composer.json', (string) json_encode([
            'name' => 'acme/bagisto-widget',
            'type' => 'bagisto-package',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'Config' . DIRECTORY_SEPARATOR . 'menu.php', "<?php\nreturn [];\n");
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'Providers' . DIRECTORY_SEPARATOR . 'WidgetServiceProvider.php', "<?php\n");
        $exit = (new ExtensionCompatCommand())->run([$dir]);
        self::assertSame(0, $exit);
    }

    public function testCompatReportsUnsupportedWithoutPort(): void
    {
        $dir = $this->base . DIRECTORY_SEPARATOR . 'bagisto-plain';
        mkdir($dir, 0775, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'composer.json', (string) json_encode([
            'name' => 'acme/plain',
        ], JSON_THROW_ON_ERROR));
        $exit = (new ExtensionCompatCommand())->run([$dir, '--json']);
        self::assertSame(0, $exit);
    }

    // ---- extension:qit (ExtensionQitCommand) ----

    public function testQitRequiresZipArgument(): void
    {
        self::assertSame(1, (new ExtensionQitCommand($this->base))->run([]));
    }

    public function testQitRunsGateOnValidPackage(): void
    {
        $source = $this->writePackSource('siro/cov-qit', '1.0.0');
        $out = $this->base . DIRECTORY_SEPARATOR . 'cov-qit-1.0.0.zip';
        self::assertSame(0, (new ExtensionPackCommand($this->base))->run([$source, '--out=' . $out]));
        $exit = (new ExtensionQitCommand($this->base))->run([$out]);
        self::assertSame(0, $exit);
    }

    public function testQitFailsOnMissingArchive(): void
    {
        $exit = (new ExtensionQitCommand($this->base))->run([$this->base . '/nope.zip']);
        self::assertSame(1, $exit);
    }

    // ---- helpers ----

    /**
     * Write a discoverable fake extension class under the temp base and
     * require it so ExtensionDiscovery::classes() can see it.
     */
    private function writeExtension(string $vendor, string $name, string $id, string $extraMethods = ''): void
    {
        $dir = $this->base . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Extensions' . DIRECTORY_SEPARATOR . $vendor . DIRECTORY_SEPARATOR . $name;
        mkdir($dir, 0775, true);
        $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Extensions\\{$vendor}\\{$name};\n\nuse App\\Contracts\\ExtensionInterface;\n\nfinal class Extension implements ExtensionInterface\n{\n"
            . "    public static function id(): string { return '{$id}'; }\n"
            . "    public static function compatibleCore(): string { return '^1.0'; }\n"
            . "    public static function compatibleCommerce(): string { return '^0.3'; }\n"
            . "    public function config(): array { return []; }\n"
            . "    public function boot(): void {}\n"
            . "    public function shutdown(): void {}\n"
            . "    public function paymentGateways(): array { return []; }\n"
            . "    public function shippingProviders(): array { return []; }\n"
            . ($extraMethods !== '' ? $extraMethods . "\n" : '')
            . "}\n";
        $file = $dir . DIRECTORY_SEPARATOR . 'Extension.php';
        file_put_contents($file, $code);
        require_once $file;
    }

    private function writeMigration(string $vendor, string $name, string $file, string $body): void
    {
        $dir = $this->base . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Extensions' . DIRECTORY_SEPARATOR . $vendor . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'migrations';
        mkdir($dir, 0775, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . $file, "<?php\n\ndeclare(strict_types=1);\n\n" . $body . "\n");
    }

    /**
     * Write a minimal packable extension source dir (manifest + class file).
     */
    private function writePackSource(string $id, string $version): string
    {
        [$vendor, $name] = explode('/', $id, 2);
        $vendorStudly = str_replace('-', '', ucwords($vendor, '-'));
        $nameStudly = str_replace('-', '', ucwords($name, '-'));
        $dir = $this->base . DIRECTORY_SEPARATOR . 'src-' . $nameStudly;
        mkdir($dir, 0775, true);
        $manifest = [
            'schema' => 'siro.extension/2',
            'id' => $id,
            'type' => 'module',
            'name' => 'Cov Pack Fixture',
            'description' => 'Coverage fixture.',
            'version' => $version,
            'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
            'runtime' => ['php' => '>=8.2'],
            'provider' => 'App\\Extensions\\' . $vendorStudly . '\\' . $nameStudly . '\\Extension',
            'capabilities' => [],
            'permissions' => [],
            'migrations' => [],
            'routes' => [],
            'license' => ['required' => false],
        ];
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'Extension.php', "<?php\nnamespace App\\Extensions\\{$vendorStudly}\\{$nameStudly};\nfinal class Extension\n{\n}\n");
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'README.md', '# Cov Pack Fixture');

        return $dir;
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
