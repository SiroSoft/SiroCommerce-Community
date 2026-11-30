<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        // Coupon <-> redemption link record, NOT a ledger: it records that a
        // coupon was minted for N points and whether those points were ever
        // debited in core. It never stores a balance or a points movement.
        Schema::create('ext_loyalty_redemptions', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('customer_id', 26);
            $t->string('cart_id', 26);
            $t->string('coupon_id', 26)->nullable();
            $t->string('coupon_code', 64);
            $t->integer('points');
            $t->integer('value_minor');
            $t->string('currency', 3);
            $t->string('state', 16);
            $t->string('order_id', 26)->nullable();
            $t->string('core_redeem_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('consumed_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'coupon_code']);
            $t->unique(['store_id', 'channel_id', 'core_redeem_key']);
            $t->index(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id', 'customer_id', 'created_at'], 'idx_loyalty_redem_scope_customer');
            $t->index(['store_id', 'channel_id', 'state', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_loyalty_redemptions');
    }
};
