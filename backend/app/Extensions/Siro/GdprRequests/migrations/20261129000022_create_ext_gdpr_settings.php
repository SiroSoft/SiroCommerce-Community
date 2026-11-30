<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/** Batch 3 C2 — GDPR Data Requests (siro/gdpr-requests): per-scope settings. */
return new class {
    public function up(): void
    {
        Schema::create('ext_gdpr_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->integer('enabled')->default(1);
            $t->integer('sla_days')->default(30);
            $t->integer('verify_expiry_days')->default(7);
            $t->integer('export_download_days')->default(7);
            $t->integer('request_retention_months')->default(24);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_gdpr_settings_scope');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_gdpr_settings');
    }
};
