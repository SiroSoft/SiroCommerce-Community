<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\SmartAggregateCommand;
use Siro\Core\Database;
use Tests\TestCase;

final class SmartAggregateCommandTest extends TestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeDirectory($this->root);
        }
        parent::tearDown();
    }

    public function testRunAggregatesAll(): void
    {
        $this->buildConfig($this->testDbFile());
        [$code, $output] = $this->runCommand([]);
        self::assertSame(0, $code, $output);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame(['affinities', 'terms', 'rollups', 'replenishment', 'anomalies'], array_keys($decoded));
    }

    public function testRunWithoutConfigReturnsOne(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-smart-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
        [$code, $output] = $this->runCommand([]);
        self::assertSame(1, $code);
        self::assertStringContainsString('smart:aggregate failed:', $output);
    }

    public function testRunWithInvalidConfigReturnsOne(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-smart-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->root . DIRECTORY_SEPARATOR . 'config', 0775, true);
        file_put_contents($this->root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php', "<?php\nreturn 'not-an-array';\n");
        [$code, $output] = $this->runCommand([]);
        self::assertSame(1, $code);
        self::assertStringContainsString('smart:aggregate failed:', $output);
    }

    /** @return array{0: int, 1: string} exit code + captured stdout */
    private function runCommand(array $args): array
    {
        ob_start();
        try {
            $code = (new SmartAggregateCommand($this->root))->run($args);
        } finally {
            $output = (string) ob_get_clean();
        }
        return [$code, $output];
    }

    private function buildConfig(string $dbFile): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-smart-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->root . DIRECTORY_SEPARATOR . 'config', 0775, true);
        file_put_contents(
            $this->root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php',
            "<?php\nreturn ['driver' => 'sqlite', 'database' => " . var_export($dbFile, true) . ", 'host' => '127.0.0.1', 'port' => 0, 'username' => '', 'password' => '', 'charset' => 'utf8'];\n",
        );
    }

    private function testDbFile(): string
    {
        $rows = Database::connection()->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (($row['name'] ?? null) === 'main' && is_string($row['file'] ?? null) && $row['file'] !== '') {
                return $row['file'];
            }
        }
        self::fail('Could not locate the test database file.');
    }

    private function removeDirectory(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($directory);
    }
}
