<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-pre-order §4 / D3: audit trail for every allocation decision.
 * Manual actions require actor + reason; `run_id` groups one scan run.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_preorder_allocation_log', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('queue_id', 64);
            $t->string('order_id', 64);
            $t->string('variant_id', 64);
            $t->integer('qty');
            $t->string('action', 32);
            $t->string('run_id', 64);
            $t->integer('stock_before');
            $t->integer('stock_after');
            $t->string('actor', 255)->nullable();
            $t->text('reason')->nullable();
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'variant_id', 'created_at'], 'idx_preorder_alloc_scope_variant');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_preorder_allocation_log');
    }
};
