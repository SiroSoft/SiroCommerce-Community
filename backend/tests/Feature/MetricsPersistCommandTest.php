<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\MetricsPersistCommand;
use Tests\TestCase;

/** MetricsPersistCommand — flush the metrics cache file. */
final class MetricsPersistCommandTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/siro-metrics-persist-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/storage/framework', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /** @return array{0: int, 1: string} exit code + captured output */
    private function runCommand(string $basePath): array
    {
        ob_start();
        try {
            $code = (new MetricsPersistCommand($basePath))->run([]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$code, $output];
    }

    public function testPersistWritesMetricsFile(): void
    {
        [$code, $output] = $this->runCommand($this->tmpDir);
        self::assertSame(0, $code);
        self::assertStringContainsString('metrics persisted to', $output);
        $file = $this->tmpDir . '/storage/framework/metrics.json';
        self::assertFileExists($file);
        $decoded = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('counters', $decoded);
        self::assertArrayHasKey('histograms', $decoded);
        self::assertArrayHasKey('gauges', $decoded);
    }

    public function testBadBasePathReturnsOne(): void
    {
        [$code, $output] = $this->runCommand($this->tmpDir . '/does-not-exist');
        self::assertSame(1, $code);
        self::assertStringContainsString('cannot enter', $output);
    }

    public function testMetricsPathIsDirectoryReturnsOne(): void
    {
        // persistNow() cannot write the cache when metrics.json itself is a
        // directory, so the post-write existence check fails.
        mkdir($this->tmpDir . '/storage/framework/metrics.json');
        [$code, $output] = $this->runCommand($this->tmpDir);
        self::assertSame(1, $code);
        self::assertStringContainsString('was not written', $output);
    }
}
