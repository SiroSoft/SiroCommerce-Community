<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_recently_viewed_settings', function (Blueprint $t) {
            // Deviation from SPEC §4.2: `id` is string(26) (repo ULID, Ids::new()),
            // not bigint — every batch-1 extension uses string ids and the
            // service inserts Ids::new(). `max_items` is smallint (Blueprint
            // has no tinyint column type); the 1–8 range is enforced in the
            // service + controller validation.
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('active')->default(false);
            $t->smallint('max_items')->default(8);
            $t->string('placement_scope', 16)->default('non_product');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_recently_viewed_settings');
    }
};
