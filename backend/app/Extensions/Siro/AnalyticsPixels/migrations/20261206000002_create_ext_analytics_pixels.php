<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_analytics_pixels', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('ga4_measurement_id', 32)->default('');
            $t->string('meta_pixel_id', 32)->default('');
            $t->string('tiktok_pixel_id', 64)->default('');
            $t->string('pinterest_tag_id', 32)->default('');
            $t->boolean('consent_required')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
            $t->index(['store_id', 'channel_id', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::drop('ext_analytics_pixels');
    }
};
