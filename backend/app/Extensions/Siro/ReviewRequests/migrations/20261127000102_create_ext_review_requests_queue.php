<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_review_requests_queue', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 64);
            $t->string('order_line_id', 64);
            $t->string('customer_id', 64);
            $t->string('customer_email', 255);
            $t->string('customer_name', 255);
            $t->string('product_id', 64);
            $t->string('product_name', 255);
            $t->datetime('delivered_at');
            $t->datetime('due_at');
            $t->string('status', 32)->default('pending');
            $t->datetime('sent_at')->nullable();
            $t->integer('attempts')->default(0);
            $t->string('last_error', 255)->nullable();
            $t->string('idempotency_key', 128);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'order_id', 'order_line_id'], 'uq_rr_queue_scope_order_line');
            $t->unique(['store_id', 'channel_id', 'idempotency_key']);
            $t->index(['store_id', 'channel_id', 'status', 'due_at']);
            $t->index(['store_id', 'channel_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_review_requests_queue');
    }
};
