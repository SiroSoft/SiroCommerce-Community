<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Returns & RMA (siro/returns-rma): guest-safe return/exchange requests.
 *
 * One migration, three scoped tables: the request record, its audit
 * trail and the per store/channel settings row. The shopper email is
 * stored (the admin needs a contact address and the status lookup
 * verifies RMA code + email); `email_hash` is the lookup key so the
 * public status query never compares plaintext. Order data itself is
 * never copied — only the verified order id/number reference.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_returns_rma_requests', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('rma_code', 32);
            $t->string('order_id', 32)->nullable();
            $t->string('order_number', 32);
            $t->string('customer_id', 64)->nullable();
            $t->string('email', 254);
            $t->string('email_hash', 64);
            $t->string('reason', 32);
            $t->text('items_json');
            $t->text('note')->nullable();
            $t->string('state', 32)->default('requested');
            $t->integer('verified')->default(0);
            $t->text('admin_note')->nullable();
            $t->string('rejection_reason', 255)->nullable();
            $t->datetime('decided_at')->nullable();
            $t->datetime('received_at')->nullable();
            $t->datetime('refunded_at')->nullable();
            $t->datetime('closed_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'rma_code'], 'uq_returns_rma_scope_code');
            $t->index(['store_id', 'channel_id', 'state', 'created_at'], 'idx_returns_rma_scope_state');
            $t->index(['store_id', 'channel_id', 'email_hash'], 'idx_returns_rma_scope_email');
            $t->index(['store_id', 'channel_id', 'order_number'], 'idx_returns_rma_scope_order');
        });

        Schema::create('ext_returns_rma_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('request_id', 26);
            $t->string('actor', 128);
            $t->string('from_state', 32)->nullable();
            $t->string('to_state', 32)->nullable();
            $t->text('note')->nullable();
            $t->datetime('created_at');
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'request_id', 'created_at'], 'idx_returns_rma_events_scope_request');
        });

        Schema::create('ext_returns_rma_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->integer('enabled')->default(1);
            $t->integer('return_window_days')->default(30);
            $t->text('instructions')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_returns_rma_settings_scope');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_returns_rma_settings');
        Schema::drop('ext_returns_rma_events');
        Schema::drop('ext_returns_rma_requests');
    }
};
