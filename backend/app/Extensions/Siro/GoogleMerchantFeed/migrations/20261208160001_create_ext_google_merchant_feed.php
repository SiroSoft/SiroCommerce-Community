<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Google Merchant Feed settings (one row per store/channel scope) plus the
 * shared product-feed mapping/run tables. The shared tables are
 * create-if-not-exists in BOTH feed plugins and are not dropped on
 * uninstall-remove-data, so removing one channel keeps the merchant's
 * GTIN/category mappings for the other.
 */
return new class {
    public function up(): void
    {
        if (!Schema::hasTable('ext_google_merchant_feed_settings')) {
            Schema::create('ext_google_merchant_feed_settings', function (Blueprint $t) {
                $t->string('id', 26);
                $t->string('store_id', 64);
                $t->string('channel_id', 64);
                $t->boolean('enabled')->default(false);
                $t->string('storefront_base_url', 512)->default('');
                $t->string('external_account_id', 64)->default('');
                $t->string('target_country', 2)->default('');
                $t->text('additional_targets')->nullable();
                $t->string('default_brand', 120)->default('');
                $t->string('default_channel_category', 512)->default('');
                $t->string('condition', 20)->default('new');
                $t->boolean('include_out_of_stock')->default(true);
                $t->boolean('include_variants')->default(true);
                $t->integer('max_items')->default(10000);
                $t->integer('shipping_price_minor')->nullable();
                $t->string('shipping_country', 2)->default('');
                $t->datetime('created_at')->nullable();
                $t->datetime('updated_at')->nullable();
                $t->primary('id');
                $t->unique(['store_id', 'channel_id'], 'uq_ext_gmf_settings_scope');
            });
        }
        if (!Schema::hasTable('ext_product_feed_identifiers')) {
            Schema::create('ext_product_feed_identifiers', function (Blueprint $t) {
                $t->string('id', 26);
                $t->string('store_id', 64);
                $t->string('channel_id', 64);
                $t->string('variant_id', 26);
                $t->string('gtin', 14)->default('');
                $t->string('mpn', 70)->default('');
                $t->string('condition', 20)->default('');
                $t->datetime('created_at')->nullable();
                $t->datetime('updated_at')->nullable();
                $t->primary('id');
                $t->unique(['store_id', 'channel_id', 'variant_id'], 'uq_ext_pf_identifiers_scope_variant');
                $t->index(['store_id', 'channel_id'], 'idx_ext_pf_identifiers_scope');
            });
        }
        if (!Schema::hasTable('ext_product_feed_category_map')) {
            Schema::create('ext_product_feed_category_map', function (Blueprint $t) {
                $t->string('id', 26);
                $t->string('store_id', 64);
                $t->string('channel_id', 64);
                $t->string('feed_channel', 20);
                $t->string('category_id', 26);
                $t->string('channel_category', 512)->default('');
                $t->datetime('created_at')->nullable();
                $t->datetime('updated_at')->nullable();
                $t->primary('id');
                $t->unique(['store_id', 'channel_id', 'feed_channel', 'category_id'], 'uq_ext_pf_catmap_scope_channel_cat');
                $t->index(['store_id', 'channel_id', 'feed_channel'], 'idx_ext_pf_catmap_scope_channel');
            });
        }
        if (!Schema::hasTable('ext_product_feed_runs')) {
            Schema::create('ext_product_feed_runs', function (Blueprint $t) {
                $t->string('id', 26);
                $t->string('store_id', 64);
                $t->string('channel_id', 64);
                $t->string('feed_channel', 20);
                $t->string('locale', 10)->default('');
                $t->string('currency', 3)->default('');
                $t->integer('item_count')->default(0);
                $t->integer('error_count')->default(0);
                $t->integer('warning_count')->default(0);
                $t->datetime('created_at')->nullable();
                $t->primary('id');
                $t->index(['store_id', 'channel_id', 'feed_channel', 'created_at'], 'idx_ext_pf_runs_scope_channel_time');
            });
        }
    }

    public function down(): void
    {
        // Shared ext_product_feed_* tables intentionally survive: the
        // other feed channel still uses the merchant's mappings.
        Schema::drop('ext_google_merchant_feed_settings');
    }
};
