<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-pre-order §4 / §2.1: the cart-stage preorder flag. One intent row
 * per (cart, variant); deleted when the cart converts, expires, or the
 * intent is cleared (D7). Short-lived by design; the scheduled scan sweeps
 * intents whose cart is no longer `open`.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_preorder_cart_intents', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('cart_id', 64);
            $t->string('variant_id', 64);
            $t->integer('qty');
            $t->string('window_id', 64);
            $t->date('expected_date_at_add')->nullable();
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'cart_id', 'variant_id'], 'uq_preorder_intents_scope_variant');
            $t->index(['store_id', 'channel_id', 'cart_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_preorder_cart_intents');
    }
};
