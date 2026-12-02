<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        // NOTE (leftover-base-failures, 1 Dec 2026): this file was
        // renamed from 20261130000001_allow_multiple_guest_order_access_tokens.php.
        // That timestamp collided with 20261130000001_add_scope_to_customers.php,
        // which shipped in prod v0.3.10.9 and must NEVER be renamed (the
        // migrator records full filenames — a rename would re-run its
        // non-idempotent up() on prod). This migration had not shipped to
        // prod yet, so renaming it to the next free timestamp is safe.
        // Any non-prod database that already recorded the old filename
        // must delete that migrations row (or migrate:fresh) before
        // running this file, or it will attempt a duplicate run.
        // M1 (audit tickets): a post-order preorder mail mints a guest
        // token through core recovery, which used to rotate the order's
        // single access row — every new mail killed the link in every
        // older mail (and the place-response token). Minting now appends
        // a row instead, so all live tokens for the order stay valid
        // until they expire. The (order_id, expires_at) index keeps the
        // any-row validation lookup cheap.
        Schema::table('guest_order_access', function (Blueprint $t) {
            $t->dropUnique('uq_guest_order_access_order_id');
            $t->index(['order_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        // Restoring the single-row contract fails if an order holds
        // more than one live row (same limitation as the earlier
        // inventory-sources unique restore); drop such rows first.
        Schema::table('guest_order_access', function (Blueprint $t) {
            $t->dropIndex('idx_guest_order_access_order_id_expires_at');
            $t->unique('order_id');
        });
    }
};
