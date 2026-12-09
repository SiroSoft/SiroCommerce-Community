<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_wallet_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->boolean('apple_pay_enabled')->default(true);
            $t->boolean('google_pay_enabled')->default(true);
            $t->string('mode', 16)->default('sandbox');
            $t->string('publishable_key', 128)->default('');
            $t->text('secret_key_enc')->nullable();
            $t->text('webhook_secret_enc')->nullable();
            $t->string('merchant_name', 128)->default('');
            $t->string('merchant_country', 2)->default('US');
            $t->integer('min_amount_minor')->default(0);
            $t->integer('max_amount_minor')->default(0);
            $t->text('countries_json')->nullable();
            $t->text('currencies_json')->nullable();
            $t->string('apple_pay_domain', 255)->default('');
            $t->text('domain_association_content')->nullable();
            $t->boolean('show_on_checkout')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });
        Schema::create('ext_wallet_sessions', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('wallet', 32)->default('apple_pay');
            $t->string('order_id', 32);
            $t->string('payment_id', 26)->nullable();
            $t->string('provider_ref', 128)->nullable();
            $t->string('state', 32)->default('pending');
            $t->integer('amount_minor')->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('country', 2)->default('');
            $t->string('mode', 16)->default('sandbox');
            $t->string('idempotency_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('idempotency_key');
            $t->index(['store_id', 'channel_id', 'wallet']);
            $t->index('order_id');
            $t->index('provider_ref');
        });
        Schema::create('ext_wallet_events', function (Blueprint $t) {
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
        Schema::drop('ext_wallet_events');
        Schema::drop('ext_wallet_sessions');
        Schema::drop('ext_wallet_settings');
    }
};
