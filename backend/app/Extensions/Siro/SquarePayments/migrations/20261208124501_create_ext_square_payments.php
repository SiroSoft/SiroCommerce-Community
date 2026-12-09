<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_square_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('mode', 16)->default('sandbox');
            $t->string('capture_mode', 16)->default('automatic');
            $t->text('access_token_enc')->nullable();
            $t->text('application_id_enc')->nullable();
            $t->text('location_id_enc')->nullable();
            $t->text('webhook_signature_key_enc')->nullable();
            $t->text('webhook_notification_url')->nullable();
            $t->integer('min_amount_minor')->default(0);
            $t->integer('max_amount_minor')->default(0);
            $t->text('countries_json')->nullable();
            $t->text('currencies_json')->nullable();
            $t->boolean('show_on_checkout')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });
        Schema::create('ext_square_payments', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 32);
            $t->string('payment_id', 26)->nullable();
            $t->string('provider_ref', 128)->nullable();
            $t->string('refund_ref', 128)->nullable();
            $t->string('state', 32)->default('pending');
            $t->integer('amount_minor')->default(0);
            $t->integer('captured_amount_minor')->default(0);
            $t->integer('refunded_amount_minor')->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('country', 2)->default('');
            $t->string('mode', 16)->default('sandbox');
            $t->string('idempotency_key', 64);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('idempotency_key');
            $t->index(['store_id', 'channel_id', 'state']);
            $t->index('order_id');
            $t->index('payment_id');
            $t->index('provider_ref');
        });
        Schema::create('ext_square_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('event_id', 128);
            $t->string('event_type', 64)->default('');
            $t->string('provider_ref', 128)->nullable();
            $t->string('state', 32)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique('event_id');
            $t->index(['store_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_square_events');
        Schema::drop('ext_square_payments');
        Schema::drop('ext_square_settings');
    }
};
