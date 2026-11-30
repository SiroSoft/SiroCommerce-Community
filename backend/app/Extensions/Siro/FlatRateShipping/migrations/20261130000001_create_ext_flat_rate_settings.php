<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_flat_rate_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->integer('flat_minor')->default(30000);
            $t->integer('free_over_minor')->default(500000);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_flat_rate_settings_scope');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_flat_rate_settings');
    }
};
