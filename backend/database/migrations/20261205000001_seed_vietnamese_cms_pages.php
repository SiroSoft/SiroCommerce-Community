<?php

declare(strict_types=1);

use App\Modules\Launch\Application\DemoSeedService;

/**
 * CMS pages existed only in English while the storefront fetches them by
 * UI locale, so every policy page 404'd for Vietnamese shoppers (footer
 * links included). Seed the Vietnamese page set (idempotent,
 * insert-if-missing per scope) so a normal deploy heals production
 * without a manual demo:seed-pages run. Other locales are covered by
 * the English fallback in CmsStoreAdapter::published().
 */
return new class {
    public function up(): void
    {
        // Only heal installs that already carry seeded CMS pages (the
        // production case). A fresh install has an empty cms_pages table
        // and receives the full en+vi set from the demo seed itself;
        // seeding here would also pollute test databases.
        $pdo = \Siro\Core\Database::connection();
        $statement = $pdo->query('SELECT COUNT(*) FROM cms_pages');
        if ($statement === false) {
            throw new \RuntimeException('Could not inspect existing CMS pages before locale seeding.');
        }
        $existing = (int) $statement->fetchColumn();
        if ($existing === 0) {
            return;
        }
        (new DemoSeedService())->seedPagesOnly();
    }

    public function down(): void
    {
        // Seeded content rows are left in place; removing merchant-visible
        // pages on rollback would 404 the footer links again.
    }
};
