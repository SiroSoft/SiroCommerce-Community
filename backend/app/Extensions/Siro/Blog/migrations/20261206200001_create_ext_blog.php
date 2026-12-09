<?php

declare(strict_types=1);

use Siro\Core\Database;
use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_blog_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('title', 128)->default('Blog');
            $t->string('description', 512)->default('');
            $t->integer('posts_per_page')->default(12);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_blog_settings_scope');
        });

        Schema::create('ext_blog_categories', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('slug', 160);
            $t->string('name', 160);
            $t->string('description', 512)->default('');
            $t->integer('sort')->default(0);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'slug'], 'uq_ext_blog_categories_scope_slug');
            $t->index(['store_id', 'channel_id', 'sort'], 'idx_ext_blog_categories_scope_sort');
        });

        Schema::create('ext_blog_posts', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('slug', 191);
            $t->string('title', 255);
            $t->text('excerpt')->nullable();
            $t->text('body')->nullable();
            $t->string('cover_image_url', 1024)->default('');
            $t->string('category_id', 26)->nullable();
            $t->text('tags_json')->nullable();
            $t->string('status', 16)->default('draft');
            $t->datetime('published_at')->nullable();
            $t->string('author_name', 128)->default('');
            $t->string('seo_title', 255)->default('');
            $t->string('seo_description', 512)->default('');
            $t->string('seo_keywords', 512)->default('');
            $t->string('og_image_url', 1024)->default('');
            $t->string('canonical_url', 1024)->default('');
            $t->boolean('featured')->default(false);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'slug'], 'uq_ext_blog_posts_scope_slug');
            $t->index(['store_id', 'channel_id', 'status', 'published_at'], 'idx_ext_blog_posts_scope_live');
            $t->index(['store_id', 'channel_id', 'category_id'], 'idx_ext_blog_posts_scope_category');
        });

        // Blueprint has no longText type and MySQL TEXT caps at 65,535
        // bytes, below the 200,000-byte body limit BlogService accepts
        // (strict mode would reject the insert with error 1406).
        // SQLite TEXT is unbounded, so only MySQL needs the widening.
        if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            Database::connection()->exec(
                'ALTER TABLE `ext_blog_posts` MODIFY `body` LONGTEXT NULL'
            );
        }
    }

    public function down(): void
    {
        Schema::drop('ext_blog_posts');
        Schema::drop('ext_blog_categories');
        Schema::drop('ext_blog_settings');
    }
};
