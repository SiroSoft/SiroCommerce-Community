<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-pre-order §4 / D4: audit trail for every expected-date change.
 * A date change with no history row is a bug (§6.3).
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_preorder_date_history', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('window_id', 64);
            $t->string('variant_id', 64);
            $t->date('old_date')->nullable();
            $t->date('new_date')->nullable();
            $t->string('actor', 255);
            $t->integer('notified_count')->default(0);
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'window_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_preorder_date_history');
    }
};
