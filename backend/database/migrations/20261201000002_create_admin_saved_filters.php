<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('admin_saved_filters', function (Blueprint $t): void {
            $t->string('id', 26); $t->integer('user_id'); $t->string('store_id', 64); $t->string('channel_id', 64);
            $t->string('resource', 64); $t->string('name', 128); $t->text('filters_json'); $t->text('columns_json')->nullable();
            $t->datetime('created_at'); $t->datetime('updated_at'); $t->primary('id'); $t->index(['user_id', 'store_id', 'channel_id', 'resource']);
        });
    }

    public function down(): void
    {
        Schema::drop('admin_saved_filters');
    }
};
