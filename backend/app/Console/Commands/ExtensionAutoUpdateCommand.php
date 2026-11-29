<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Extension\Application\EcosystemCatalogService;
use Siro\Core\Audit;
use Siro\Core\Commands\CommandInterface;
use Siro\Core\Commands\CommandSupport;
use Siro\Core\Database;

/**
 * Opt-in auto-update for installed bundled/free plugins. It only touches rows
 * where auto_update=1 and state is enabled/disabled, and only free published
 * plugins that the catalog marks compatible and updatable. Pro/licensed items
 * are skipped without any license bypass. Per-item failures never abort the
 * batch and the lifecycle state is preserved by updateBundled().
 */
final class ExtensionAutoUpdateCommand implements CommandInterface
{
    use CommandSupport;

    public string $signature = 'extension:auto-update';
    public string $description = 'Apply opt-in updates to installed free bundled plugins';

    public function __construct(
        private readonly string $basePath = '',
        private readonly ?string $catalogPath = null,
    ) {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $base = $this->basePath !== ''
            ? $this->basePath
            : ((defined('BASE_PATH') && is_string(BASE_PATH) ? BASE_PATH : (string) getcwd()));
        $dryRun = in_array('--dry-run', $args, true);
        $checked = 0;
        $candidates = 0;
        /** @var list<array{id: string, from: string|null, to: string, state: string}> $updated */
        $updated = [];
        /** @var list<string> $wouldUpdate */
        $wouldUpdate = [];
        /** @var array<string, string> $skipped */
        $skipped = [];
        /** @var array<string, string> $failed */
        $failed = [];
        $error = null;

        try {
            if (!in_array('default', Database::connections(), true)) {
                $configFile = $base . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
                if (is_file($configFile)) {
                    $loaded = require $configFile;
                    if (is_array($loaded)) {
                        $config = [];
                        foreach ($loaded as $name => $value) {
                            if (is_string($name)) $config[$name] = $value;
                        }
                        Database::configure($config);
                    }
                }
            }
            Database::connection();
            $catalog = new EcosystemCatalogService($base, $this->catalogPath);
            /** @var array<string, array<string, mixed>> $updates */
            $updates = [];
            foreach ($catalog->updates()['items'] as $item) {
                $updates[$item['id']] = $item;
            }

            $rows = Database::table('extensions')
                ->where('auto_update', 1)
                ->whereIn('state', ['enabled', 'disabled'])
                ->get();
            foreach ($rows as $data) {
                $id = is_string($data['id'] ?? null) ? $data['id'] : '';
                if ($id === '') {
                    continue;
                }
                $checked++;
                $item = $updates[$id] ?? null;
                if ($item === null) {
                    $skipped[$id] = 'no_update';
                    continue;
                }
                if (($item['type'] ?? null) !== 'plugin') {
                    $skipped[$id] = 'not_plugin';
                    continue;
                }
                if (($item['edition'] ?? null) !== 'free' || ($item['license_required'] ?? false) === true) {
                    $skipped[$id] = 'pro_or_licensed';
                    continue;
                }
                if (($item['status'] ?? null) !== 'published') {
                    $skipped[$id] = 'not_published';
                    continue;
                }
                if (($item['compatible'] ?? false) !== true) {
                    $skipped[$id] = 'incompatible';
                    continue;
                }
                if (($item['can_update'] ?? false) !== true) {
                    $skipped[$id] = 'not_updatable';
                    continue;
                }

                $candidates++;
                if ($dryRun) {
                    $wouldUpdate[] = $id;
                    continue;
                }

                try {
                    $result = $catalog->updateBundled($id);
                    $updated[] = [
                        'id' => $id,
                        'from' => $result['from'],
                        'to' => $result['to'],
                        'state' => $result['state'],
                    ];
                } catch (\Throwable $e) {
                    $failed[$id] = $this->safeError($e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            $error = $this->safeError($e->getMessage());
        }

        $summary = [
            'dry_run' => $dryRun,
            'checked' => $checked,
            'candidates' => $candidates,
            'updated' => $updated,
            'would_update' => $wouldUpdate,
            'skipped' => $skipped,
            'failed' => $failed,
            'error' => $error,
        ];

        if ($error !== null) {
            $this->audit($base, 'extension.auto_update.failed', ['dry_run' => $dryRun, 'error' => $error]);
            $this->write((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return 1;
        }

        $this->audit($base, 'extension.auto_update', ['dry_run' => $dryRun, 'result' => $summary]);
        $this->write((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return 0;
    }

    /** @param array<string, mixed> $context */
    private function audit(string $base, string $action, array $context): void
    {
        Audit::setBasePath($base);
        Audit::log($action, ['actor' => 'scheduler'] + $context);
    }

    private function safeError(string $message): string
    {
        return substr(preg_replace('/\s+/', ' ', $message) ?: 'Auto-update failed', 0, 255);
    }
}
