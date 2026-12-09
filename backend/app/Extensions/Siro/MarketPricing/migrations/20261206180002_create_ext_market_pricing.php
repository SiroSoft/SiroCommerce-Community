<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_market_pricing', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('base_currency', 3)->default('USD');
            $t->string('default_rounding', 32)->default('none');
            $t->boolean('fallback_to_base')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_mkt_pricing_scope');
            $t->index(['store_id', 'channel_id', 'enabled'], 'idx_ext_mkt_pricing_scope_enabled');
        });

        Schema::create('ext_market_pricing_markets', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('market_code', 32);
            $t->string('name', 128)->default('');
            $t->string('currency', 3);
            $t->bigint('exchange_rate_micro')->default(1000000);
            $t->integer('price_adjustment_bps')->default(0);
            $t->string('rounding_mode', 32)->default('inherit');
            $t->boolean('enabled')->default(true);
            $t->integer('sort')->default(0);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'market_code'], 'uq_ext_mkt_markets_scope_code');
            $t->index(['store_id', 'channel_id', 'enabled', 'sort'], 'idx_ext_mkt_markets_scope_sort');
        });

        Schema::create('ext_market_pricing_prices', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('market_code', 32);
            $t->string('variant_id', 26);
            $t->string('currency', 3);
            $t->integer('price_minor');
            $t->integer('compare_price_minor')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'market_code', 'variant_id'], 'uq_ext_mkt_prices_scope_variant');
            $t->index(['store_id', 'channel_id', 'market_code'], 'idx_ext_mkt_prices_scope_market');
            $t->index('variant_id');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_market_pricing_prices');
        Schema::drop('ext_market_pricing_markets');
        Schema::drop('ext_market_pricing');
    }
};
