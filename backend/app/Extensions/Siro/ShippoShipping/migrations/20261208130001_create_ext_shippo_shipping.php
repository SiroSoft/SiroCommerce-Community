<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_shippo_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('mode', 16)->default('test');
            // Encrypted at rest (SecretBox, enc:v1:...); never plaintext.
            $t->text('api_token_enc');
            $t->text('webhook_secret_enc');
            $t->string('origin_name', 128)->default('');
            $t->string('origin_street1', 255)->default('');
            $t->string('origin_city', 128)->default('');
            $t->string('origin_state', 64)->default('');
            $t->string('origin_postal_code', 32)->default('');
            $t->string('origin_country', 2)->default('');
            $t->string('origin_phone', 64)->default('');
            $t->string('origin_email', 191)->default('');
            $t->text('carriers_json');
            $t->string('label_file_type', 16)->default('PDF');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
        });

        Schema::create('ext_shippo_shipments', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            // Nullable: an absent order_ref is stored as NULL so the unique
            // scope+order_ref index below only constrains real order refs
            // ('' would collide across unrelated shipments).
            $t->string('order_ref', 64)->nullable();
            $t->string('shippo_shipment_id', 64)->default('');
            $t->string('shippo_rate_id', 64)->default('');
            $t->string('shippo_transaction_id', 64)->default('');
            $t->string('carrier', 32);
            $t->string('service', 64);
            $t->string('service_label', 191)->default('');
            $t->string('tracking_number', 64)->default('');
            $t->string('tracking_status', 32)->default('unknown');
            $t->text('label_url');
            $t->string('destination_country', 2);
            $t->string('destination_postal_code', 32)->default('');
            $t->string('status', 32)->default('label_purchased');
            $t->string('refund_status', 32)->default('');
            $t->bigint('amount_minor')->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('source', 16)->default('fake');
            $t->string('mode', 16)->default('test');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'tracking_number'], 'idx_ext_shippo_shipments_scope_tracking');
            // Idempotent label purchase: one shipment per scope + order_ref.
            $t->unique(['store_id', 'channel_id', 'order_ref'], 'uniq_ext_shippo_shipments_scope_order');
        });

        Schema::create('ext_shippo_webhook_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            // Dedupe key: sha256 of the canonical event fields. The unique
            // constraint is the webhook idempotency guarantee.
            $t->string('event_key', 64);
            $t->string('event_type', 64)->default('');
            $t->string('tracking_number', 64)->default('');
            $t->string('status', 32)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'event_key'], 'uniq_ext_shippo_webhook_event');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_shippo_webhook_events');
        Schema::drop('ext_shippo_shipments');
        Schema::drop('ext_shippo_settings');
    }
};
