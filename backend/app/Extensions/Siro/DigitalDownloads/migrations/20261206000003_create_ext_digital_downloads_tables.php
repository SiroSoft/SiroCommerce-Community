<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_digital_download_assets', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('name', 191);
            // Exactly one source is set (enforced in the service):
            // an external https file_url, or a storage_path relative to
            // the private digital-downloads storage directory.
            $t->string('file_url', 1024)->nullable();
            $t->string('storage_path', 1024)->nullable();
            $t->string('product_sku', 64)->nullable();
            $t->string('product_slug', 191)->nullable();
            // 0 = unlimited downloads / never expires.
            $t->integer('download_limit')->default(5);
            $t->integer('expiry_days')->default(30);
            $t->boolean('enabled')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'enabled'], 'idx_ext_dd_assets_scope');
            $t->index(['store_id', 'channel_id', 'product_sku'], 'idx_ext_dd_assets_sku');
            $t->index(['store_id', 'channel_id', 'product_slug'], 'idx_ext_dd_assets_slug');
        });
        Schema::create('ext_digital_download_entitlements', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('asset_id', 26);
            $t->string('order_id', 32)->nullable();
            $t->string('order_number', 64);
            $t->string('email', 254);
            // Snapshotted from the asset at grant time so later asset
            // edits never silently change what a buyer already holds.
            $t->integer('download_limit')->default(5);
            $t->integer('download_count')->default(0);
            $t->datetime('expires_at')->nullable();
            $t->datetime('revoked_at')->nullable();
            $t->string('granted_via', 32)->default('admin');
            $t->string('idempotency_key', 128)->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'idempotency_key'], 'uq_ext_dd_ent_scope_idempotency');
            $t->index(['store_id', 'channel_id', 'order_number', 'email'], 'idx_ext_dd_ent_lookup');
            $t->index(['store_id', 'channel_id', 'asset_id'], 'idx_ext_dd_ent_asset');
            $t->index(['store_id', 'channel_id', 'created_at'], 'idx_ext_dd_ent_scope_created');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_digital_download_entitlements');
        Schema::drop('ext_digital_download_assets');
    }
};
