<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * SPEC-gift-cards §8.1/§8.2: Free settings (own-table pattern, G5) + the
 * PDP → order intent bridge (preorder cart-intent pattern, §8.3). One
 * intent per (store, channel, cart, variant); re-adding the same variant
 * updates the recipient, never duplicates the row.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_gift_cards_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->integer('enabled');
            $t->text('product_ids_json');
            $t->integer('min_amount_minor');
            $t->integer('max_amount_minor');
            $t->integer('max_units_per_line');
            $t->integer('default_expiry_months');
            $t->integer('max_purchases_per_buyer_per_day');
            $t->integer('max_purchases_per_session_per_hour');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_gc_settings_scope');
            $t->index(['store_id', 'channel_id'], 'idx_gc_settings_scope');
        });
        Schema::create('ext_gift_cards_cart_intents', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('cart_id', 64);
            $t->string('variant_id', 64);
            $t->string('product_id', 64);
            $t->string('recipient_name', 255)->nullable();
            $t->string('recipient_email', 254);
            $t->string('message', 500)->nullable();
            $t->string('session_hash', 64)->nullable();
            $t->datetime('deliver_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'cart_id', 'variant_id'], 'uq_gc_intent_cart_variant');
            $t->index(['store_id', 'channel_id', 'cart_id'], 'idx_gc_intent_cart');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_gift_cards_cart_intents');
        Schema::drop('ext_gift_cards_settings');
    }
};
