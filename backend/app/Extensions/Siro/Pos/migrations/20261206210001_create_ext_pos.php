<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_pos_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(true);
            $t->integer('max_discount_percent')->default(100);
            $t->string('receipt_header', 255)->default('');
            $t->string('receipt_footer', 255)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_pos_settings_scope');
        });

        Schema::create('ext_pos_transactions', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 32);
            $t->string('order_number', 32);
            $t->string('operator_id', 64);
            $t->string('operator_label', 255)->default('');
            $t->string('customer_id', 26)->nullable();
            $t->string('customer_label', 255)->default('');
            $t->string('payment_method', 16);
            $t->string('currency', 3);
            $t->integer('subtotal_minor');
            $t->integer('discount_percent')->default(0);
            $t->integer('discount_minor')->default(0);
            $t->integer('grand_total_minor');
            $t->integer('tendered_minor')->nullable();
            $t->integer('change_minor')->default(0);
            $t->string('state', 16)->default('completed');
            $t->string('idempotency_key', 128);
            $t->string('request_hash', 64)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'idempotency_key'], 'uq_ext_pos_tx_scope_idem');
            $t->unique('order_id', 'uq_ext_pos_tx_order');
            $t->index(['store_id', 'channel_id', 'created_at'], 'idx_ext_pos_tx_scope_created');
            $t->index(['store_id', 'channel_id', 'operator_id', 'created_at'], 'idx_ext_pos_tx_scope_operator');
        });

        Schema::create('ext_pos_barcodes', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('variant_id', 26);
            $t->string('barcode', 64);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'barcode'], 'uq_ext_pos_barcode_scope_code');
            $t->index(['store_id', 'channel_id', 'variant_id'], 'idx_ext_pos_barcode_scope_variant');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_pos_barcodes');
        Schema::drop('ext_pos_transactions');
        Schema::drop('ext_pos_settings');
    }
};
