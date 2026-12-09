<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_intl_carrier_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('carrier', 16);
            $t->boolean('enabled')->default(false);
            $t->string('mode', 16)->default('sandbox');
            $t->string('account_id', 128)->default('');
            $t->string('api_key', 512)->default('');
            $t->string('api_secret', 512)->default('');
            $t->string('origin_country', 2)->default('');
            $t->text('services_json');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'carrier']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });

        Schema::create('ext_intl_carrier_shipments', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('carrier', 16);
            $t->string('service', 64);
            $t->string('tracking_number', 64);
            $t->string('order_ref', 64)->default('');
            $t->string('destination_country', 2);
            $t->string('status', 32)->default('created');
            $t->bigint('amount_minor')->default(0);
            $t->string('currency', 3)->default('USD');
            $t->string('label_ref', 255)->default('');
            $t->string('source', 16)->default('fake');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'carrier', 'tracking_number'], 'idx_ext_intl_shipments_scope_carrier_tracking');
            $t->index(['store_id', 'channel_id', 'order_ref']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_intl_carrier_shipments');
        Schema::drop('ext_intl_carrier_settings');
    }
};
