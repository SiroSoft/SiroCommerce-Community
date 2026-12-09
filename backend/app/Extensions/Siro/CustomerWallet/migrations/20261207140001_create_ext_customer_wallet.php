<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Customer wallet tables. Money rules baked into the schema:
 * - one wallet per (store, channel, customer, currency); balance is a
 *   cached sum of the ledger, never edited except by the atomic
 *   conditional UPDATEs in CustomerWalletService;
 * - ledger entries are append-only (no update/delete code paths) and
 *   carry a globally unique idempotency key, so a retried credit/debit
 *   can never move money twice;
 * - a cart tender selection is one row per cart; applied tenders keep
 *   applied/returned amounts so refunds return wallet money exactly
 *   once, cumulatively.
 * Index names stay well under MySQL's 64-char limit.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_customer_wallet_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->boolean('allow_partial')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_cw_settings_scope');
        });

        Schema::create('ext_customer_wallets', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('customer_id', 64);
            $t->string('currency', 3);
            // Signed BIGINT minor units; service caps movements at
            // Money::MAX_MINOR and the balance can never go negative
            // (conditional UPDATE ... WHERE balance_minor >= ?).
            $t->bigint('balance_minor', false)->default(0);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(
                ['store_id', 'channel_id', 'customer_id', 'currency'],
                'uq_ext_cw_wallet_owner'
            );
            $t->index(['store_id', 'channel_id', 'currency'], 'idx_ext_cw_wallet_scope_cur');
        });

        Schema::create('ext_customer_wallet_entries', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('wallet_id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('customer_id', 64);
            $t->string('currency', 3);
            // topup_admin | adjustment | order_payment | refund_return
            // | cancel_return | tender_rollback
            $t->string('kind', 32);
            $t->bigint('delta_minor', false);
            $t->bigint('balance_after_minor', false);
            $t->string('reason', 255)->default('');
            // admin | customer | system
            $t->string('actor_type', 16)->default('system');
            $t->string('actor_id', 64)->nullable();
            $t->string('order_id', 64)->nullable();
            $t->string('reference', 128)->nullable();
            $t->string('idempotency_key', 191);
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique('idempotency_key', 'uq_ext_cw_entry_idem');
            $t->index(['wallet_id', 'created_at'], 'idx_ext_cw_entry_wallet_time');
            $t->index(['store_id', 'channel_id', 'customer_id'], 'idx_ext_cw_entry_owner');
            $t->index('order_id', 'idx_ext_cw_entry_order');
        });

        Schema::create('ext_customer_wallet_tenders', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('cart_id', 64);
            $t->string('customer_id', 64);
            $t->string('wallet_id', 26);
            $t->string('currency', 3);
            // Shopper-selected amount; applied is capped at place time
            // to min(selected, balance, amount due).
            $t->bigint('selected_minor', false);
            $t->bigint('applied_minor', false)->default(0);
            $t->bigint('returned_minor', false)->default(0);
            // selected | applied | released | expired
            $t->string('state', 16)->default('selected');
            $t->string('order_id', 64)->nullable();
            $t->datetime('expires_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('cart_id', 'uq_ext_cw_tender_cart');
            $t->unique('order_id', 'uq_ext_cw_tender_order');
            $t->index(['store_id', 'channel_id', 'customer_id'], 'idx_ext_cw_tender_owner');
            $t->index(['state', 'expires_at'], 'idx_ext_cw_tender_state_exp');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_customer_wallet_tenders');
        Schema::drop('ext_customer_wallet_entries');
        Schema::drop('ext_customer_wallets');
        Schema::drop('ext_customer_wallet_settings');
    }
};
