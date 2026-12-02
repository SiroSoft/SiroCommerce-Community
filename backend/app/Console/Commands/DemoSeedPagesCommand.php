<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Launch\Application\DemoSeedService;
use Siro\Core\Commands\CommandInterface;
use Siro\Core\Commands\CommandSupport;
use Siro\Core\Database;

/**
 * Seed only the demo CMS pages (idempotent). Unlike demo:seed this creates
 * no demo categories, products or menu rows, so it is safe to run against a
 * live store that already has a real catalog.
 */
final class DemoSeedPagesCommand implements CommandInterface
{
    use CommandSupport;

    public string $signature = 'demo:seed-pages';
    public string $description = 'Seed demo CMS pages for every storefront scope (idempotent)';

    public function __construct(private readonly string $basePath = '')
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $base = $this->basePath !== '' ? $this->basePath : (string) getcwd();
        try {
            $configFile = $base . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
            /** @var array<string, mixed> $config */
            $config = require $configFile;
            Database::configure($config);
        } catch (\Throwable $error) {
            $this->write('demo:seed-pages failed to configure the database: ' . $error->getMessage());
            return 1;
        }

        try {
            $result = (new DemoSeedService())->seedPagesOnly();
        } catch (\Throwable $error) {
            $this->write('demo:seed-pages failed: ' . $error->getMessage());
            return 1;
        }

        $this->write((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $created = (int) ($result['created']['pages'] ?? 0);
        $this->write($created === 0 ? 'Demo CMS pages already present; nothing created.' : 'Demo CMS pages seeded: ' . $created . ' pages created.');
        return 0;
    }
}
