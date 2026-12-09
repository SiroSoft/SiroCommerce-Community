<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_sms_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('provider', 16)->default('fake');
            $t->string('sender_id', 32)->default('');
            $t->string('store_name', 128)->default('');
            $t->string('default_country_code', 8)->default('');
            $t->string('twilio_account_sid', 64)->default('');
            $t->string('twilio_auth_token_enc', 1024)->default('');
            $t->string('vonage_api_key_enc', 1024)->default('');
            $t->string('vonage_api_secret_enc', 1024)->default('');
            $t->string('webhook_secret_enc', 1024)->default('');
            $t->text('events_json')->nullable();
            $t->text('templates_json')->nullable();
            $t->boolean('otp_enabled')->default(false);
            $t->integer('rate_limit_per_hour')->default(10);
            $t->integer('daily_cap')->default(1000);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_sms_settings_scope');
        });

        Schema::create('ext_sms_consents', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('phone_e164', 20);
            $t->string('customer_id', 26)->nullable();
            $t->string('cart_id', 64)->nullable();
            $t->string('order_id', 32)->nullable();
            $t->string('locale', 8)->default('en');
            $t->string('status', 16)->default('opted_in');
            $t->string('source', 32)->default('checkout');
            $t->datetime('consent_at')->nullable();
            $t->datetime('opt_out_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'phone_e164'], 'uq_ext_sms_consents_scope_phone');
            $t->index(['store_id', 'channel_id', 'status'], 'idx_ext_sms_consents_scope_status');
            $t->index('customer_id', 'idx_ext_sms_consents_customer');
            $t->index('order_id', 'idx_ext_sms_consents_order');
            $t->index('cart_id', 'idx_ext_sms_consents_cart');
        });

        Schema::create('ext_sms_messages', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 32)->nullable();
            $t->string('customer_id', 26)->nullable();
            $t->string('phone_e164', 20);
            $t->string('event_type', 24);
            $t->string('locale', 8)->default('en');
            $t->string('provider', 16)->default('fake');
            $t->string('status', 24)->default('queued');
            // Rendered body for order/test messages (admin delivery log).
            // OTP bodies are never stored: the column stays empty for otp.
            $t->text('body')->nullable();
            $t->string('dedupe_key', 128)->nullable();
            $t->string('provider_message_id', 128)->default('');
            $t->integer('attempts')->default(0);
            $t->datetime('next_retry_at')->nullable();
            $t->string('last_error', 512)->default('');
            $t->datetime('sent_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('dedupe_key', 'uq_ext_sms_messages_dedupe');
            $t->index(['store_id', 'channel_id', 'status'], 'idx_ext_sms_messages_scope_status');
            $t->index(['store_id', 'channel_id', 'created_at'], 'idx_ext_sms_messages_scope_created');
            $t->index(['phone_e164', 'created_at'], 'idx_ext_sms_messages_phone_created');
            $t->index('provider_message_id', 'idx_ext_sms_messages_provider_ref');
            $t->index(['status', 'next_retry_at'], 'idx_ext_sms_messages_retry');
        });

        Schema::create('ext_sms_otp', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('phone_e164', 20);
            // HMAC of the code only; the plaintext code is never stored.
            $t->string('code_hash', 128);
            $t->integer('attempts')->default(0);
            $t->datetime('expires_at')->nullable();
            $t->datetime('consumed_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'phone_e164', 'created_at'], 'idx_ext_sms_otp_scope_phone');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_sms_otp');
        Schema::drop('ext_sms_messages');
        Schema::drop('ext_sms_consents');
        Schema::drop('ext_sms_settings');
    }
};
