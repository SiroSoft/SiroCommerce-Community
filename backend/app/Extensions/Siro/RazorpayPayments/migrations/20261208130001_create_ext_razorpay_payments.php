<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_razorpay_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('mode', 16)->default('test');
            $t->text('key_id_enc')->nullable();
            $t->text('key_secret_enc')->nullable();
            $t->text('webhook_secret_enc')->nullable();
            $t->text('currencies_json')->nullable();
            $t->integer('min_amount_minor')->default(0);
            $t->integer('max_amount_minor')->default(0);
            $t->boolean('auto_capture')->default(true);
            $t->boolean('show_on_checkout')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
        });
        Schema::create('ext_razorpay_orders', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 32);
            $t->string('payment_id', 26)->nullable();
            $t->string('razorpay_order_id', 128)->nullable();
            $t->string('razorpay_payment_id', 128)->nullable();
            $t->string('state', 32)->default('pending');
            $t->integer('amount_minor')->default(0);
            $t->integer('captured_amount_minor')->default(0);
            $t->integer('refunded_amount_minor')->default(0);
            $t->string('currency', 3)->default('INR');
            $t->string('mode', 16)->default('test');
            $t->string('receipt', 64)->default('');
            $t->string('idempotency_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('idempotency_key');
            $t->index(['store_id', 'channel_id', 'state']);
            $t->index('order_id');
            $t->index('razorpay_order_id');
            $t->index('razorpay_payment_id');
        });
        Schema::create('ext_razorpay_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('event_id', 191);
            $t->string('event_type', 64)->default('');
            $t->string('razorpay_order_id', 128)->nullable();
            $t->string('razorpay_payment_id', 128)->nullable();
            $t->string('state', 32)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'event_id']);
            $t->index('razorpay_order_id');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_razorpay_events');
        Schema::drop('ext_razorpay_orders');
        Schema::drop('ext_razorpay_settings');
    }
};
