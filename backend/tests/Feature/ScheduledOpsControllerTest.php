<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ScheduledOpsController;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * ScheduledOpsController — HTTP wrapper over commerce:scheduled.
 *
 * FINDING (production bug, pinned here): the controller passes
 * dirname(__DIR__, 3) — the repo root — as the command base, while every
 * other caller uses dirname(__DIR__, 2), the backend dir where config/,
 * storage/ and app/Jobs live. App::boot() at the repo root therefore finds
 * no .env and no config/database.php, Database::configure([]) falls back to
 * the MySQL defaults (127.0.0.1:3306, empty user), and the scan throws, so
 * the endpoint always exits 1 in this monorepo layout. These tests pin that
 * observed behaviour (exit 1 + non-JSON error output) rather than the
 * intended happy path; the fix belongs in production code (base should be
 * dirname(__DIR__, 2)).
 */
final class ScheduledOpsControllerTest extends TestCase
{
    private ScheduledOpsController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ScheduledOpsController();
    }

    protected function tearDown(): void
    {
        // The wrong-base boot litters the repo root with storage/ (lock,
        // logs, cache). Remove it so the worktree stays clean; it only
        // exists because of this controller path.
        $rootStorage = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'storage';
        if (is_file($rootStorage . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'commerce-scheduled.lock')) {
            $this->removeDir($rootStorage);
        }
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
    }

    public function testRunDryRunFailsWithWrongBase(): void
    {
        $response = $this->controller->run(new Request('GET', '/admin/scheduled-ops', [], [], []));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertIsArray($data);
        self::assertSame(1, $data['exit']);
        self::assertTrue($data['dry_run']);
        self::assertIsArray($data['result']);
        self::assertArrayHasKey('output', $data['result']);
        self::assertIsString($data['result']['output']);
        self::assertNotSame('', $data['result']['output']);
    }

    public function testRunApplyFailsWithWrongBase(): void
    {
        $response = $this->controller->run(new Request('GET', '/admin/scheduled-ops', ['apply' => 'true'], [], []));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertIsArray($data);
        self::assertSame(1, $data['exit']);
        self::assertFalse($data['dry_run']);
        self::assertArrayHasKey('output', $data['result']);
    }

    public function testRunApplyAcceptsOneAsTrue(): void
    {
        $response = $this->controller->run(new Request('GET', '/admin/scheduled-ops', ['apply' => '1'], [], []));
        self::assertSame(200, $response->statusCode());
        self::assertFalse($response->payload()['data']['dry_run']);
        self::assertSame(1, $response->payload()['data']['exit']);
    }
}
