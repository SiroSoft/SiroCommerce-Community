<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Table-rate shipping tables (siro/table-rate-shipping).
 *
 * Zones group destinations (country list, optional region list); rates
 * are condition tiers inside a zone. Selections bind a shopper's chosen
 * rate to a cart; the charged amount is always recomputed live from
 * the rate table at quote time, never trusted from the selection row.
 * Index names are kept short (MySQL identifier limit is 64 chars).
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_table_rate_zones', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('name', 120);
            // Comma-separated ISO country codes, or '*' for every country.
            $t->string('countries', 512)->default('*');
            // Comma-separated region/province names; empty = every region.
            $t->string('regions', 512)->default('');
            $t->integer('priority')->default(100);
            $t->integer('enabled')->default(1);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'name'], 'uq_tr_zone_scope_name');
            $t->index(['store_id', 'channel_id', 'enabled', 'priority'], 'idx_tr_zone_scope');
        });

        Schema::create('ext_table_rate_rates', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('zone_id', 26);
            $t->string('label', 120);
            // weight (grams) | subtotal (minor) | item_count
            $t->string('condition_type', 16)->default('weight');
            $t->bigint('min_value')->default(0);
            // Null max_value = open-ended top tier.
            $t->bigint('max_value')->nullable();
            $t->bigint('price_minor')->default(0);
            // Extra charge per started per_unit_step above min_value.
            $t->bigint('per_unit_minor')->default(0);
            $t->bigint('per_unit_step')->default(0);
            // Subtotal at/above which this rate ships free; 0 = never.
            $t->bigint('free_over_minor')->default(0);
            $t->string('currency', 3)->default('VND');
            $t->integer('priority')->default(100);
            $t->integer('enabled')->default(1);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'zone_id', 'enabled'], 'idx_tr_rate_scope_zone');
            $t->index(['zone_id', 'condition_type', 'currency'], 'idx_tr_rate_zone_cond');
        });

        Schema::create('ext_table_rate_selections', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('cart_id', 64);
            $t->string('rate_id', 26);
            $t->string('country', 2)->default('');
            $t->string('region', 120)->default('');
            // Display snapshot only; quote recomputes from the rate row.
            $t->bigint('amount_minor')->default(0);
            $t->string('currency', 3)->default('VND');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['cart_id'], 'uq_tr_selection_cart');
            $t->index(['store_id', 'channel_id'], 'idx_tr_selection_scope');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_table_rate_selections');
        Schema::drop('ext_table_rate_rates');
        Schema::drop('ext_table_rate_zones');
    }
};
