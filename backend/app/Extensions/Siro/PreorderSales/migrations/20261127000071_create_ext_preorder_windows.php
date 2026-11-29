<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-pre-order §4: one preorder window per variant per store/channel.
 * `expected_date` NULL = TBC; `max_qty` NULL = uncapped; `version` bumps
 * on every date change (§6.3).
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_preorder_windows', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('product_id', 64);
            $t->string('variant_id', 64);
            $t->date('expected_date')->nullable();
            $t->text('expected_note')->nullable();
            $t->integer('max_qty')->nullable();
            $t->string('status', 32)->default('open');
            $t->integer('version')->default(1);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'variant_id']);
            $t->index(['store_id', 'channel_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_preorder_windows');
    }
};
