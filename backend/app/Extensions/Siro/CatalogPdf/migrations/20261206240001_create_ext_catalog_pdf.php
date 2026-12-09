<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_catalog_pdf_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(true);
            $t->string('title', 160)->default('');
            $t->string('subtitle', 255)->default('');
            $t->integer('max_products')->default(500);
            $t->boolean('include_price')->default(true);
            $t->boolean('include_sku')->default(true);
            $t->boolean('include_description')->default(true);
            $t->boolean('include_image')->default(true);
            $t->string('font_regular_path', 512)->default('');
            $t->string('font_bold_path', 512)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_catalog_pdf_scope');
        });

        Schema::create('ext_catalog_pdf_generations', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('category_id', 64)->nullable();
            $t->string('category_name', 255)->nullable();
            $t->string('locale', 10);
            $t->string('currency', 3);
            $t->string('options_json', 2000)->default('{}');
            $t->integer('product_count')->default(0);
            $t->integer('page_count')->default(0);
            $t->bigint('byte_size')->default(0);
            $t->integer('images_embedded')->default(0);
            $t->integer('images_failed')->default(0);
            $t->integer('prices_unavailable')->default(0);
            $t->integer('missing_glyphs')->default(0);
            $t->boolean('truncated')->default(false);
            $t->string('filename', 255)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'created_at'], 'idx_ext_catalog_pdf_gen_scope');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_catalog_pdf_generations');
        Schema::drop('ext_catalog_pdf_settings');
    }
};
