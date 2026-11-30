<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Batch 3 C2 — GDPR Data Requests (siro/gdpr-requests).
 *
 * The workflow record (states, SLA, admin actor) + its audit trail.
 * Core's `privacy_requests` stays the execution receipt; this table is the
 * request the shopper can revisit and the admin reviews. Never stores a
 * PII payload: the guest email lives in `guest_email_pending` only while
 * the request is `identity_pending` (resend-verification path, SPEC §3.4)
 * and is cleared on verification, expiry or cancellation.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_gdpr_requests', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('type', 16);
            $t->string('state', 32)->default('received');
            $t->string('customer_id', 64)->nullable();
            $t->string('guest_email_hash', 64)->nullable();
            $t->string('guest_email_pending', 254)->nullable();
            $t->string('guest_order_id', 64)->nullable();
            $t->string('verify_token_hash', 64)->nullable();
            $t->datetime('verify_expires_at')->nullable();
            $t->text('details_json')->nullable();
            $t->datetime('sla_due_at');
            $t->integer('sla_paused_seconds')->default(0);
            $t->string('download_token_hash', 64)->nullable();
            $t->datetime('download_expires_at')->nullable();
            $t->string('blocked_reason', 255)->nullable();
            $t->string('rejection_reason', 255)->nullable();
            $t->string('core_privacy_request_id', 26)->nullable();
            $t->datetime('fulfilled_at')->nullable();
            $t->datetime('closed_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'state', 'sla_due_at'], 'idx_gdpr_req_scope_state_sla');
            $t->index(['store_id', 'channel_id', 'customer_id', 'type'], 'idx_gdpr_req_scope_customer_type');
            $t->index(['guest_email_hash'], 'idx_gdpr_req_guest_hash');
        });

        Schema::create('ext_gdpr_request_events', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('request_id', 26);
            $t->string('actor', 128);
            $t->string('from_state', 32)->nullable();
            $t->string('to_state', 32)->nullable();
            $t->text('note')->nullable();
            $t->datetime('created_at');
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'request_id', 'created_at'], 'idx_gdpr_events_scope_request');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_gdpr_request_events');
        Schema::drop('ext_gdpr_requests');
    }
};
