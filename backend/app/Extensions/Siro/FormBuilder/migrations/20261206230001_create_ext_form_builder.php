<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_form_builder_forms', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('slug', 80);
            $t->string('title', 191)->default('');
            $t->text('description')->nullable();
            $t->json('fields_json');
            $t->boolean('published')->default(false);
            $t->string('notify_email', 191)->nullable();
            $t->string('success_message', 500)->nullable();
            $t->integer('rate_limit_per_hour')->default(10);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'slug'], 'uq_ext_form_builder_scope_slug');
            $t->index(['store_id', 'channel_id', 'published'], 'idx_ext_form_builder_scope_published');
        });

        Schema::create('ext_form_builder_submissions', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('form_id', 26);
            $t->string('form_slug', 80);
            $t->json('values_json');
            $t->string('status', 16)->default('new');
            $t->string('locale', 8)->default('en');
            $t->string('ip_hash', 64)->default('');
            $t->string('notification_status', 24)->default('not_requested');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'form_id', 'status', 'created_at'], 'idx_ext_form_sub_scope_form_status');
            $t->index(['form_id', 'ip_hash', 'created_at'], 'idx_ext_form_sub_rate_limit');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_form_builder_submissions');
        Schema::drop('ext_form_builder_forms');
    }
};
