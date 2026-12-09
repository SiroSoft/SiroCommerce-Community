<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_bulk_import_jobs', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('locale', 8)->default('en');
            $t->string('currency', 3)->default('USD');
            $t->string('filename', 255)->default('');
            $t->string('format', 8)->default('csv');
            $t->string('fingerprint', 64)->default('');
            $t->string('status', 24)->default('queued');
            $t->string('mode', 16)->default('upsert');
            $t->json('headers_json');
            $t->json('mapping_json');
            $t->json('settings_json');
            // JSON (LONGTEXT-backed on MySQL), never TEXT: a 500-row
            // sheet already exceeds TEXT's 65,535-byte ceiling, and the
            // documented limit is 5,000 rows.
            $t->json('rows_json');
            $t->json('errors_json');
            $t->integer('total_rows')->default(0);
            $t->integer('processed_rows')->default(0);
            $t->integer('created_count')->default(0);
            $t->integer('updated_count')->default(0);
            $t->integer('skipped_count')->default(0);
            $t->integer('failed_count')->default(0);
            $t->integer('error_count')->default(0);
            $t->string('actor', 191)->default('');
            $t->string('lock_token', 64)->nullable();
            $t->datetime('locked_at')->nullable();
            $t->string('failure_message', 500)->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->datetime('completed_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'created_at'], 'idx_ext_bulk_jobs_scope_created');
            $t->index(['store_id', 'channel_id', 'fingerprint'], 'idx_ext_bulk_jobs_scope_fingerprint');
            $t->index(['status', 'locked_at'], 'idx_ext_bulk_jobs_status_locked');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_bulk_import_jobs');
    }
};
