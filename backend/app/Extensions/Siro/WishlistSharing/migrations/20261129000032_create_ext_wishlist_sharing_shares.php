<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_wishlist_sharing_shares', function (Blueprint $t) {
            // One share row per owner per scope. `token_hash` is the SHA-256
            // hex of the share token (64 chars); NULL when private and never
            // shared, or after a revoke. `revoked_at` is an additive column
            // beyond SPEC §8.2: it makes the admin "revoked" display state
            // and the "revoked in last 30d" overview count exact instead of
            // derived from updated_at. It is cleared on re-enable/regenerate.
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('customer_id', 64);
            $t->string('visibility', 16)->default('private');
            $t->string('token_hash', 64)->nullable();
            $t->string('message', 500)->nullable();
            $t->datetime('expires_at')->nullable();
            $t->integer('views_count')->default(0);
            $t->integer('added_count')->default(0);
            $t->integer('added_lines')->default(0);
            $t->datetime('revoked_at')->nullable();
            $t->datetime('last_viewed_at')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'customer_id'], 'uq_wl_share_owner');
            $t->unique(['store_id', 'channel_id', 'token_hash'], 'uq_wl_share_token');
            $t->index(['store_id', 'channel_id', 'customer_id'], 'idx_wl_share_owner');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_wishlist_sharing_shares');
    }
};
