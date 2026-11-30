<?php

declare(strict_types=1);

use Siro\Core\Database;
use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('store_id', 64)->nullable();
            $table->string('channel_id', 64)->nullable();
            $table->index(['store_id', 'channel_id'], 'idx_customers_scope');
        });

        $pdo = Database::connection();
        $customerQuery = $pdo->query('SELECT id FROM customers');
        if ($customerQuery === false) {
            throw new RuntimeException('Could not read customers for scope backfill');
        }
        $customers = $customerQuery->fetchAll(PDO::FETCH_COLUMN);
        $findScope = $pdo->prepare(
            'SELECT DISTINCT store_id, channel_id FROM orders'
            . ' WHERE customer_id = ? AND store_id IS NOT NULL AND channel_id IS NOT NULL'
            . ' LIMIT 2'
        );
        $update = $pdo->prepare('UPDATE customers SET store_id = ?, channel_id = ? WHERE id = ?');
        foreach ($customers as $customerId) {
            if (!is_string($customerId) || $customerId === '') {
                continue;
            }
            $findScope->execute([$customerId]);
            $scopes = $findScope->fetchAll(PDO::FETCH_ASSOC);
            if (count($scopes) !== 1 || !is_array($scopes[0])) {
                continue;
            }
            $storeId = $scopes[0]['store_id'] ?? null;
            $channelId = $scopes[0]['channel_id'] ?? null;
            if (is_string($storeId) && is_string($channelId)) {
                $update->execute([$storeId, $channelId, $customerId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropIndex('idx_customers_scope');
            $table->dropColumn('store_id');
            $table->dropColumn('channel_id');
        });
    }
};
