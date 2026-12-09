<?php

declare(strict_types=1);

use Siro\Core\Database;
use Siro\Core\Schema;

/**
 * Widen ext_product_auction_notifications.params_json from
 * varchar(1000) to TEXT. A long Unicode auction title JSON-escaped
 * past 1000 characters overflowed the column on MySQL, so the bid/win
 * committed but the notification insert failed (HTTP 500, lost
 * notification). Fresh installs already get TEXT from the create
 * migration; this upgrade is idempotent and safe to re-run.
 */
return new class {
    public function up(): void
    {
        if (!Schema::hasTable('ext_product_auction_notifications')
            || !Schema::hasColumn('ext_product_auction_notifications', 'params_json')) {
            return;
        }
        $pdo = Database::connection();
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql' || $driver === 'mariadb') {
            $pdo->exec('ALTER TABLE `ext_product_auction_notifications` MODIFY `params_json` TEXT NULL');
        } elseif ($driver === 'pgsql' || $driver === 'postgres' || $driver === 'postgresql') {
            $pdo->exec('ALTER TABLE "ext_product_auction_notifications" ALTER COLUMN "params_json" TYPE TEXT');
        }
        // SQLite: varchar(1000) has TEXT affinity and never truncates.
    }

    public function down(): void
    {
        // Narrowing back could truncate stored params; keep TEXT.
    }
};
