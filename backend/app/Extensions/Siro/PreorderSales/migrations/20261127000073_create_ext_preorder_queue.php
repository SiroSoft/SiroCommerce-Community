<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-pre-order §4 / §4.1: the durable preorder claim (D1). One row per
 * paid order line. `queue_seq` is a plain bigint with NO auto-increment
 * spelling — it is always assigned in code via
 * `PreorderQueueSequence::next()` (MAX(queue_seq)+1 under a window-row
 * lock); the unique key is the backstop against a residual race.
 *
 * Rollback guard (SPEC §8 / T17): removing this table while paid
 * preorders are open would destroy evidence of a debt, so `down()`
 * refuses while any row is `queued` or `allocated`.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_preorder_queue', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 64);
            $t->string('order_line_id', 64);
            $t->string('product_id', 64)->nullable();
            $t->string('variant_id', 64);
            $t->string('customer_id', 64)->nullable();
            $t->string('guest_email', 255)->nullable();
            $t->integer('qty');
            $t->integer('qty_allocated')->default(0);
            $t->bigint('queue_seq');
            $t->date('expected_date_at_order')->nullable();
            $t->date('expected_date_current')->nullable();
            $t->string('state', 32)->default('queued');
            $t->datetime('allocated_at')->nullable();
            $t->datetime('fulfilled_at')->nullable();
            $t->datetime('cancelled_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'order_id', 'order_line_id']);
            $t->unique(['store_id', 'channel_id', 'variant_id', 'queue_seq']);
            $t->index(['store_id', 'channel_id', 'variant_id', 'state', 'queue_seq'], 'idx_preorder_queue_scope_variant_state');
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
        Schema::drop('ext_preorder_queue');
    }
};
