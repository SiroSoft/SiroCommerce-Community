<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_email_marketing_sync', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('provider', 16)->default('klaviyo');
            $t->string('klaviyo_api_key_enc', 1024)->default('');
            $t->string('klaviyo_list_id', 64)->default('');
            $t->string('mailchimp_api_key_enc', 1024)->default('');
            $t->string('mailchimp_audience_id', 64)->default('');
            $t->string('mailchimp_server_prefix', 16)->default('');
            $t->boolean('double_opt_in')->default(true);
            $t->string('webhook_secret_enc', 1024)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });

        Schema::create('ext_email_marketing_subscribers', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('email', 254);
            $t->string('provider', 16);
            $t->string('status', 16)->default('pending');
            $t->string('source', 32)->default('manual');
            $t->datetime('consent_at')->nullable();
            $t->datetime('last_synced_at')->nullable();
            $t->string('last_error', 512)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'email', 'provider'], 'uq_ext_email_mkt_subscribers_scope_email_provider');
            $t->index(['store_id', 'channel_id', 'status']);
        });

        Schema::create('ext_email_marketing_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('email', 254);
            $t->string('provider', 16);
            $t->string('event_type', 32);
            $t->string('status', 16)->default('sent');
            $t->string('last_error', 512)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'event_type']);
            $t->index(['store_id', 'channel_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_email_marketing_events');
        Schema::drop('ext_email_marketing_subscribers');
        Schema::drop('ext_email_marketing_sync');
    }
};
