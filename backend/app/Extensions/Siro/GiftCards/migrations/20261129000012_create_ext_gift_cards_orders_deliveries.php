<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-gift-cards §8.2: the purchase record (one row = one purchased
 * gift-card unit — NOT a balance; the ledger lives in core
 * `gift_credits`) + the delivery record (one row = one email send).
 * The delivery row's `deliver_at` is the single source of truth for the
 * `gift-cards.due` scan (RV-04): Free sets it to the issue time, Pro
 * sets a future date through `scheduleDelivery()`.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_gift_cards_orders', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 64);
            $t->string('order_line_id', 64);
            $t->integer('unit_index');
            $t->string('buyer_customer_id', 64)->nullable();
            $t->string('buyer_email', 254);
            $t->string('recipient_name', 255)->nullable();
            $t->string('recipient_email', 254);
            $t->string('message', 500)->nullable();
            $t->integer('amount_minor');
            $t->string('currency', 3);
            $t->string('credit_id', 26)->nullable();
            $t->string('code_masked', 32)->nullable();
            $t->enum('status', ['pending_issue', 'issued', 'issue_failed', 'voided_refund', 'voided_admin', 'voided_tender_abuse']);
            $t->datetime('expires_at')->nullable();
            $t->datetime('issued_at')->nullable();
            // Carries the buyer-chosen delivery date (Pro schedule) from
            // intent → delivery row; Free always leaves it null (= now).
            $t->datetime('deliver_at')->nullable();
            $t->string('last_error', 255)->nullable();
            $t->string('idempotency_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'order_id', 'order_line_id', 'unit_index'], 'uq_gc_order_line_unit');
            $t->unique(['store_id', 'channel_id', 'idempotency_key'], 'uq_gc_order_idem');
            $t->index(['store_id', 'channel_id', 'status', 'created_at'], 'idx_gc_orders_scope_status');
            $t->index(['order_id'], 'idx_gc_orders_order');
        });
        Schema::create('ext_gift_cards_deliveries', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('gift_order_id', 26);
            $t->string('recipient_email', 254);
            $t->datetime('deliver_at');
            $t->enum('status', ['pending', 'sent', 'failed', 'cancelled']);
            $t->datetime('sent_at')->nullable();
            $t->integer('attempts');
            $t->string('last_error', 255)->nullable();
            $t->string('idempotency_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'gift_order_id'], 'uq_gc_delivery_order');
            $t->unique(['store_id', 'channel_id', 'idempotency_key'], 'uq_gc_delivery_idem');
            $t->index(['store_id', 'channel_id', 'status', 'deliver_at'], 'idx_gc_deliveries_scope_status');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_gift_cards_deliveries');
        Schema::drop('ext_gift_cards_orders');
    }
};
