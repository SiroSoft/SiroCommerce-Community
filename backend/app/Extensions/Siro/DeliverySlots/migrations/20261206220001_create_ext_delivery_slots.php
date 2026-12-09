<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_delivery_slots', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            // Empty = inherit the store timezone from core settings.
            $t->string('timezone', 64)->default('');
            $t->integer('cutoff_hours')->default(2);
            $t->integer('booking_window_days')->default(7);
            $t->integer('hold_minutes')->default(30);
            $t->boolean('require_slot')->default(false);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_delivery_slots_scope');
        });

        Schema::create('ext_delivery_slot_windows', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            // ISO-8601 weekday: 1 = Monday .. 7 = Sunday.
            $t->integer('weekday');
            $t->string('start_time', 5);
            $t->string('end_time', 5);
            $t->integer('capacity')->default(10);
            $t->integer('fee_minor')->default(0);
            $t->string('currency', 3)->default('VND');
            $t->string('label', 128)->default('');
            $t->boolean('enabled')->default(true);
            $t->integer('sort')->default(0);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(
                ['store_id', 'channel_id', 'weekday', 'start_time', 'end_time'],
                'uq_ext_delivery_windows_scope_slot'
            );
            $t->index(['store_id', 'channel_id', 'weekday', 'enabled'], 'idx_ext_delivery_windows_scope_day');
        });

        Schema::create('ext_delivery_slot_blackouts', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('blackout_date', 10);
            $t->string('reason', 255)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'blackout_date'], 'uq_ext_delivery_blackouts_scope_date');
        });

        // One counter row per (scope, date, window). Capacity is claimed
        // with a single conditional UPDATE ... WHERE booked_count < ?
        // so concurrent checkouts cannot overbook the last seat.
        Schema::create('ext_delivery_slot_occupancy', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('slot_date', 10);
            $t->string('window_id', 26);
            $t->integer('booked_count')->default(0);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(
                ['store_id', 'channel_id', 'slot_date', 'window_id'],
                'uq_ext_delivery_occupancy_scope_slot'
            );
        });

        Schema::create('ext_delivery_slot_bookings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('cart_id', 64)->nullable();
            $t->string('order_id', 64)->nullable();
            $t->string('window_id', 26);
            $t->string('slot_date', 10);
            $t->string('start_time', 5);
            $t->string('end_time', 5);
            $t->string('timezone', 64);
            $t->integer('fee_minor')->default(0);
            $t->string('currency', 3)->default('VND');
            // held | booked | released | expired | cancelled | conflict
            $t->string('state', 16)->default('held');
            $t->datetime('expires_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique('order_id', 'uq_ext_delivery_bookings_order');
            $t->index(['store_id', 'channel_id', 'slot_date', 'state'], 'idx_ext_delivery_bookings_scope_date');
            $t->index('cart_id', 'idx_ext_delivery_bookings_cart');
            $t->index(['window_id', 'slot_date', 'state'], 'idx_ext_delivery_bookings_window_date');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_delivery_slot_bookings');
        Schema::drop('ext_delivery_slot_occupancy');
        Schema::drop('ext_delivery_slot_blackouts');
        Schema::drop('ext_delivery_slot_windows');
        Schema::drop('ext_delivery_slots');
    }
};
