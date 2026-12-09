<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_accounting_sync', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('provider', 16)->default('quickbooks');
            $t->string('mode', 16)->default('sandbox');
            $t->string('qb_realm_id', 64)->default('');
            $t->string('qb_client_id_enc', 1024)->default('');
            $t->string('qb_client_secret_enc', 1024)->default('');
            $t->string('qb_access_token_enc', 2048)->default('');
            $t->string('qb_refresh_token_enc', 2048)->default('');
            $t->string('xero_tenant_id', 64)->default('');
            $t->string('xero_client_id_enc', 1024)->default('');
            $t->string('xero_client_secret_enc', 1024)->default('');
            $t->string('xero_access_token_enc', 2048)->default('');
            $t->string('xero_refresh_token_enc', 2048)->default('');
            $t->string('income_account_ref', 64)->default('');
            $t->boolean('sync_customers')->default(true);
            $t->boolean('sync_orders')->default(true);
            $t->boolean('sync_refunds')->default(true);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id'], 'uq_ext_acct_sync_scope');
            $t->index(['store_id', 'channel_id', 'enabled'], 'idx_ext_acct_sync_scope_enabled');
        });

        Schema::create('ext_accounting_sync_records', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('provider', 16);
            $t->string('entity_type', 32);
            $t->string('entity_id', 128);
            $t->string('external_id', 128)->default('');
            $t->string('status', 16)->default('pending');
            $t->integer('attempts')->default(0);
            $t->string('idempotency_key', 128);
            $t->string('last_error', 512)->default('');
            $t->datetime('last_synced_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'provider', 'entity_type', 'entity_id'], 'uq_ext_acct_records_entity');
            $t->unique('idempotency_key');
            $t->index(['store_id', 'channel_id', 'status'], 'idx_ext_acct_records_scope_status');
            $t->index(['store_id', 'channel_id', 'entity_type', 'status'], 'idx_ext_acct_records_type_status');
        });

        Schema::create('ext_accounting_sync_log', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('provider', 16);
            $t->string('entity_type', 32);
            $t->string('entity_id', 128);
            $t->string('action', 32);
            $t->string('status', 16);
            $t->string('message', 512)->default('');
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'created_at'], 'idx_ext_acct_log_scope_created');
            $t->index(['store_id', 'channel_id', 'entity_type', 'entity_id'], 'idx_ext_acct_log_entity');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_accounting_sync_log');
        Schema::drop('ext_accounting_sync_records');
        Schema::drop('ext_accounting_sync');
    }
};
