<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ExtensionAutoUpdateCommand;
use App\Models\Extension;
use Tests\TestCase;

/**
 * Lane-A round 21: ExtensionAutoUpdateCommand skip arms and the outer
 * error path. Fixture catalogs follow the existing ExtensionAutoUpdateTest
 * pattern (base catalog.json + temp file override).
 *
 * VERIFIED UNTESTABLE (see PROGRESS-21.md):
 * - config-file loading (54-62): only runs when no 'default' DB connection
 *   is configured; the suite always configures one and Database has no
 *   unconfigure/reset seam — CLI-only path.
 * - not_plugin skip (90-91): DEAD — updates() only contains items with
 *   update_available=true, and mergeCatalogItem() forces themes to
 *   installed version null, so a theme can never be in updates().
 * - per-item failure catch (124-125): updateBundled() can only throw after
 *   the command's updates() snapshot if the row/manifest changes
 *   mid-request; load() rejects duplicate catalog ids, so no fixture can
 *   make the snapshot and the re-read disagree.
 */
final class ExtensionAutoUpdateCoverageTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testCommandSkipsRowWithEmptyId(): void
    {
        Extension::create(['id' => '', 'version' => '1.0.0', 'state' => 'enabled', 'manifest_json' => '{}', 'auto_update' => true]);
        $result = $this->runCommand($this->tempCatalog($this->baseCatalog()), []);

        self::assertSame(0, $result['exit']);
        self::assertSame(0, $result['summary']['checked']);
        self::assertSame([], $result['summary']['skipped']);
    }

    public function testCommandSkipsUnknownIdAsNoUpdate(): void
    {
        $this->insertRow('siro/ghost-plugin', '1.0.0', 'enabled');
        $result = $this->runCommand($this->tempCatalog($this->baseCatalog()), []);

        self::assertSame(0, $result['exit']);
        self::assertSame(1, $result['summary']['checked']);
        self::assertSame('no_update', $result['summary']['skipped']['siro/ghost-plugin'] ?? null);
    }

    public function testCommandSkipsUnpublishedItemAsNotPublished(): void
    {
        $this->insertRow('siro/product-qa', '1.0.0', 'disabled');
        $payload = $this->baseCatalog();
        foreach ($payload['items'] as &$item) {
            if (is_array($item) && ($item['id'] ?? null) === 'siro/product-qa') {
                $item['status'] = 'planned';
                $item['latest_version'] = '1.1.0';
            }
        }
        unset($item);
        $result = $this->runCommand($this->tempCatalog($payload), []);

        self::assertSame(0, $result['exit']);
        self::assertSame('not_published', $result['summary']['skipped']['siro/product-qa'] ?? null);
    }

    public function testCommandSkipsUndiscoveredPluginAsNotUpdatable(): void
    {
        $this->insertRow('siro/ghost-plugin', '1.0.0', 'enabled');
        $payload = $this->baseCatalog();
        $ghost = $payload['items'][0];
        $ghost['id'] = 'siro/ghost-plugin';
        $ghost['latest_version'] = '2.0.0';
        $payload['items'][] = $ghost;
        $result = $this->runCommand($this->tempCatalog($payload), []);

        self::assertSame(0, $result['exit']);
        self::assertSame('not_updatable', $result['summary']['skipped']['siro/ghost-plugin'] ?? null);
    }

    public function testCommandReturnsOneWhenCatalogIsMalformed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'siro-auto-update-bad-');
        self::assertIsString($path);
        file_put_contents($path, '{not json');
        $this->tempFiles[] = $path;

        $result = $this->runCommand($path, []);

        self::assertSame(1, $result['exit']);
        self::assertIsString($result['summary']['error']);
        self::assertNotSame('', $result['summary']['error']);
    }

    public function testCommandUsesDefaultBasePathWhenEmpty(): void
    {
        $this->insertRow('siro/ghost-plugin', '1.0.0', 'enabled');
        ob_start();
        $exit = (new ExtensionAutoUpdateCommand(''))->run([]);
        $output = (string) ob_get_clean();
        $summary = json_decode($output, true);

        self::assertSame(0, $exit);
        self::assertIsArray($summary);
        self::assertSame('no_update', $summary['skipped']['siro/ghost-plugin'] ?? null);
    }

    private function insertRow(string $id, string $version, string $state): void
    {
        Extension::create([
            'id' => $id,
            'version' => $version,
            'state' => $state,
            'manifest_json' => '{}',
            'auto_update' => true,
        ]);
    }

    /** @return array{exit: int, summary: array<string, mixed>} */
    private function runCommand(string $catalogPath, array $args): array
    {
        ob_start();
        $exit = (new ExtensionAutoUpdateCommand($this->base(), $catalogPath))->run($args);
        $output = (string) ob_get_clean();
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);

        return ['exit' => $exit, 'summary' => $decoded];
    }

    private function base(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<string, mixed> */
    private function baseCatalog(): array
    {
        $raw = file_get_contents($this->base() . '/resources/ecosystem/catalog.json');
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param array<string, mixed> $payload */
    private function tempCatalog(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'siro-auto-update-');
        self::assertIsString($path);
        file_put_contents($path, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->tempFiles[] = $path;

        return $path;
    }
}
