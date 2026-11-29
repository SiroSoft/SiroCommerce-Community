<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-pre-order §4 / §8: per-scope plugin settings. Manifest `config`
 * does not seed into `configuration_values` (batch-1 D1), so the runtime
 * truth lives here; a missing row reads as the defaults (all on).
 *
 * Rollback guard (SPEC §8 / T17): this migration rolls back FIRST
 * (reverse file order), so the open-preorder guard lives here as well as
 * in the queue migration — refusing before any preorder table is dropped.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_preorder_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->integer('enabled')->default(1);
            $t->integer('allow_mixed_cart')->default(1);
            $t->integer('notify_on_date_change')->default(1);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('ext_preorder_queue')) {
            $open = \Siro\Core\Database::select(
                "SELECT COUNT(*) AS n FROM ext_preorder_queue WHERE state IN ('queued', 'allocated')"
            );
            $first = $open[0] ?? null;
            $count = is_array($first) && isset($first['n']) && is_numeric($first['n']) ? (int) $first['n'] : 0;
            if ($count > 0) {
                throw new \InvalidArgumentException(
                    'Cannot remove preorder data: ' . $count . ' paid preorder(s) are still open (queued or allocated). Cancel and refund them from the preorder queue first.'
                );
            }
        }
        Schema::drop('ext_preorder_settings');
    }
};
