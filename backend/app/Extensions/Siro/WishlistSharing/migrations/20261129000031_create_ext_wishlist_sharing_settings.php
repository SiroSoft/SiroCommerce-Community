<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_wishlist_sharing_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(true);
            $t->integer('default_expiry_days')->nullable();
            $t->integer('message_max_length')->default(280);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_wl_settings_scope');
            $t->index(['store_id', 'channel_id'], 'idx_wl_settings_scope');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_wishlist_sharing_settings');
    }
};
