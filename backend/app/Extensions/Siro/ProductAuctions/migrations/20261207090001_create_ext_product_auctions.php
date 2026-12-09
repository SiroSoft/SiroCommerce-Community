<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_product_auctions', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('product_id', 26);
            $t->string('variant_id', 26)->nullable();
            $t->string('title', 191)->default('');
            $t->string('currency', 3)->default('USD');
            $t->integer('start_price_minor');
            $t->integer('reserve_price_minor')->nullable();
            $t->integer('bid_increment_minor');
            $t->integer('current_bid_minor')->nullable();
            $t->integer('current_bidder_id')->nullable();
            $t->integer('bid_count')->default(0);
            $t->string('status', 16)->default('draft');
            $t->datetime('starts_at');
            $t->datetime('ends_at');
            $t->datetime('original_ends_at');
            $t->integer('anti_sniping_minutes')->default(5);
            $t->integer('extension_minutes')->default(5);
            $t->integer('extension_count')->default(0);
            $t->integer('winner_user_id')->nullable();
            $t->string('winner_bid_id', 26)->nullable();
            $t->integer('winning_amount_minor')->nullable();
            $t->boolean('reserve_met')->default(false);
            $t->string('settlement_status', 24)->default('none');
            $t->datetime('payment_deadline_at')->nullable();
            $t->string('order_id', 32)->nullable();
            $t->string('order_number', 32)->nullable();
            $t->string('reservation_id', 26)->nullable();
            $t->integer('offered_user_id')->nullable();
            $t->integer('offered_amount_minor')->nullable();
            $t->datetime('offer_deadline_at')->nullable();
            $t->string('relisted_auction_id', 26)->nullable();
            $t->integer('created_by')->nullable();
            $t->string('cancelled_reason', 500)->nullable();
            $t->datetime('ended_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'status', 'ends_at'], 'idx_ext_auc_scope_status');
            $t->index(['store_id', 'channel_id', 'product_id', 'status'], 'idx_ext_auc_scope_product');
            $t->index(['variant_id', 'status'], 'idx_ext_auc_variant_status');
        });

        Schema::create('ext_product_auction_bids', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('auction_id', 26);
            $t->integer('user_id');
            $t->string('bidder_name', 191)->default('');
            $t->string('bidder_email', 191)->default('');
            $t->integer('amount_minor');
            $t->string('status', 16)->default('active');
            $t->string('idempotency_key', 128);
            $t->string('request_hash', 64)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['auction_id', 'idempotency_key'], 'uq_ext_auc_bid_idem');
            $t->index(['auction_id', 'amount_minor'], 'idx_ext_auc_bid_amount');
            $t->index(['store_id', 'channel_id', 'user_id', 'created_at'], 'idx_ext_auc_bid_user');
        });

        Schema::create('ext_product_auction_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(true);
            $t->integer('default_anti_sniping_minutes')->default(5);
            $t->integer('default_extension_minutes')->default(5);
            $t->integer('payment_window_hours')->default(48);
            $t->string('expiry_action', 16)->default('offer_next');
            $t->integer('relist_duration_hours')->default(72);
            $t->boolean('notify_winner')->default(true);
            $t->boolean('notify_outbid')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_auc_settings_scope');
        });

        Schema::create('ext_product_auction_notifications', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('auction_id', 26);
            $t->integer('user_id');
            $t->string('kind', 24);
            $t->string('title', 191)->default('');
            $t->string('body', 500)->default('');
            // Structured template params so title/body re-render in the
            // reader's locale (mine) instead of the triggering locale.
            // TEXT, not varchar(1000): a long Unicode title in the
            // params must never overflow and lose the notification
            // after the bid/win already committed.
            $t->text('params_json')->nullable();
            $t->string('email_status', 24)->default('not_requested');
            $t->datetime('read_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'user_id', 'read_at'], 'idx_ext_auc_notif_user');
            $t->index(['auction_id', 'kind'], 'idx_ext_auc_notif_auction');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_product_auction_notifications');
        Schema::drop('ext_product_auction_settings');
        Schema::drop('ext_product_auction_bids');
        Schema::drop('ext_product_auctions');
    }
};
