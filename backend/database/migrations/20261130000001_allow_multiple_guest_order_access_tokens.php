<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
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
