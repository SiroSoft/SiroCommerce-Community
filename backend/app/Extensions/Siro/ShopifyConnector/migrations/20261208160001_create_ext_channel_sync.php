<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Channel-sync core tables (shared engine for multichannel connectors,
 * first shipped inside siro/shopify-connector). Every table is keyed by
 * channel + account; accounts carry the store_id/channel_id scope so one
 * merchant can connect N accounts per channel (e.g. two Shopify stores)
 * without cross-scope leakage. Index/unique names are explicit and
 * <= 64 chars for MySQL 8.0.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_channel_accounts', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('channel', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('name', 128)->default('');
            $t->string('provider', 16)->default('fake');
            $t->string('shop_domain', 128)->default('');
            $t->string('access_token_enc', 1024)->default('');
            $t->string('webhook_secret_enc', 1024)->default('');
            $t->string('api_version', 16)->default('2025-10');
            $t->string('currency', 3)->default('USD');
            $t->string('locale', 8)->default('en');
            $t->string('remote_location_id', 128)->default('');
            $t->integer('inventory_buffer')->default(0);
            $t->boolean('enabled')->default(false);
            $t->boolean('sync_products')->default(true);
            $t->boolean('sync_inventory')->default(true);
            $t->boolean('sync_orders')->default(true);
            $t->boolean('publish_products')->default(false);
            $t->string('status', 24)->default('disconnected');
            $t->string('last_error', 512)->default('');
            $t->integer('consecutive_failures')->default(0);
            $t->integer('rate_budget_per_min')->default(60);
            $t->datetime('circuit_open_until')->nullable();
            $t->datetime('last_sync_at')->nullable();
            $t->datetime('last_order_pull_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['channel', 'store_id', 'channel_id', 'shop_domain'], 'uq_ext_chan_acct_scope_shop');
            $t->index(['channel', 'store_id', 'channel_id'], 'idx_ext_chan_acct_scope');
            $t->index('shop_domain', 'idx_ext_chan_acct_shop');
        });

        Schema::create('ext_channel_mappings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('account_id', 26);
            $t->string('channel', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('entity_type', 24);
            $t->string('local_id', 64);
            $t->string('remote_id', 191)->nullable();
            $t->string('sku', 128)->default('');
            $t->string('state', 24)->default('pending');
            $t->string('last_hash', 64)->default('');
            $t->string('last_error', 512)->default('');
            $t->text('meta_json')->nullable();
            $t->datetime('last_synced_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['account_id', 'entity_type', 'local_id'], 'uq_ext_chan_map_local');
            $t->unique(['account_id', 'entity_type', 'remote_id'], 'uq_ext_chan_map_remote');
            $t->index(['account_id', 'entity_type', 'state'], 'idx_ext_chan_map_state');
            $t->index(['account_id', 'sku'], 'idx_ext_chan_map_sku');
        });

        Schema::create('ext_channel_jobs', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('account_id', 26);
            $t->string('channel', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('type', 32);
            $t->string('entity_type', 24)->default('');
            $t->string('entity_id', 64)->default('');
            $t->string('idempotency_key', 128);
            $t->text('payload_json')->nullable();
            $t->string('status', 24)->default('queued');
            $t->integer('attempts')->default(0);
            $t->string('last_error', 512)->default('');
            $t->datetime('next_run_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('idempotency_key', 'uq_ext_chan_jobs_idem');
            $t->index(['status', 'next_run_at'], 'idx_ext_chan_jobs_due');
            $t->index(['account_id', 'status'], 'idx_ext_chan_jobs_acct_status');
        });

        Schema::create('ext_channel_sync_log', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('account_id', 26);
            $t->string('channel', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('direction', 16)->default('push');
            $t->string('entity_type', 24)->default('');
            $t->string('entity_id', 64)->default('');
            $t->string('remote_id', 191)->default('');
            $t->string('action', 48)->default('');
            $t->string('status', 24)->default('success');
            $t->string('message', 512)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['account_id', 'created_at'], 'idx_ext_chan_log_acct_created');
            $t->index(['account_id', 'status'], 'idx_ext_chan_log_acct_status');
        });

        Schema::create('ext_channel_webhook_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('account_id', 26)->nullable();
            $t->string('channel', 32);
            $t->string('store_id', 64)->default('');
            $t->string('channel_id', 64)->default('');
            $t->string('topic', 64)->default('');
            $t->string('webhook_id', 128);
            $t->string('shop_domain', 128)->default('');
            $t->string('payload_hash', 64)->default('');
            $t->string('status', 24)->default('processed');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['channel', 'webhook_id'], 'uq_ext_chan_hook_dedupe');
            $t->index(['account_id', 'created_at'], 'idx_ext_chan_hook_acct');
        });

        Schema::create('ext_channel_order_imports', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('account_id', 26);
            $t->string('channel', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('remote_order_id', 191);
            $t->string('remote_order_number', 64)->default('');
            $t->string('local_order_id', 32)->nullable();
            $t->string('state', 32)->default('imported');
            $t->string('currency', 3)->default('USD');
            $t->integer('grand_total_minor')->default(0);
            $t->text('payload_json')->nullable();
            $t->string('last_error', 512)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['account_id', 'remote_order_id'], 'uq_ext_chan_order_remote');
            $t->index(['account_id', 'state'], 'idx_ext_chan_order_state');
            $t->index('local_order_id', 'idx_ext_chan_order_local');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_channel_order_imports');
        Schema::drop('ext_channel_webhook_events');
        Schema::drop('ext_channel_sync_log');
        Schema::drop('ext_channel_jobs');
        Schema::drop('ext_channel_mappings');
        Schema::drop('ext_channel_accounts');
    }
};
