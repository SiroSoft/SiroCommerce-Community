<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_bnpl_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('provider', 32);
            $t->boolean('enabled')->default(false);
            $t->string('mode', 16)->default('sandbox');
            $t->string('merchant_id', 128)->default('');
            $t->text('api_key_enc')->nullable();
            $t->text('webhook_secret_enc')->nullable();
            $t->integer('min_amount_minor')->default(0);
            $t->integer('max_amount_minor')->default(0);
            $t->integer('installments')->default(4);
            $t->text('countries_json')->nullable();
            $t->text('currencies_json')->nullable();
            $t->boolean('show_on_pdp')->default(true);
            $t->boolean('show_on_checkout')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'provider']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });
        Schema::create('ext_bnpl_sessions', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('provider', 32);
            $t->string('order_id', 32);
            $t->string('payment_id', 26)->nullable();
            $t->string('provider_ref', 128)->nullable();
            $t->string('state', 32)->default('pending');
            $t->integer('amount_minor')->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('country', 2)->default('');
            $t->string('mode', 16)->default('sandbox');
            $t->text('redirect_url')->nullable();
            $t->string('idempotency_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('idempotency_key');
            $t->index(['store_id', 'channel_id', 'provider']);
            $t->index('order_id');
            $t->index('provider_ref');
        });
        Schema::create('ext_bnpl_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('provider', 32);
            $t->string('event_id', 128);
            $t->string('event_type', 64)->default('');
            $t->string('provider_ref', 128)->nullable();
            $t->string('state', 32)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['provider', 'event_id']);
            $t->index(['store_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_bnpl_events');
        Schema::drop('ext_bnpl_sessions');
        Schema::drop('ext_bnpl_settings');
    }
};
