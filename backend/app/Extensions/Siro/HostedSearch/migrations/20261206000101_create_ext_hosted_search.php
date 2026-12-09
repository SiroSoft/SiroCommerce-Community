<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_hosted_search', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('provider', 16)->default('algolia');
            $t->string('algolia_app_id', 32)->default('');
            $t->string('algolia_admin_key_enc', 1024)->default('');
            $t->string('algolia_search_key_enc', 1024)->default('');
            $t->string('algolia_index_name', 128)->default('');
            $t->string('typesense_host', 255)->default('');
            $t->string('typesense_api_key_enc', 1024)->default('');
            $t->string('typesense_collection_name', 128)->default('');
            $t->string('last_sync_status', 16)->default('never');
            $t->integer('last_sync_count')->default(0);
            $t->string('last_error', 512)->default('');
            $t->datetime('last_sync_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_hosted_search');
    }
};
