<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Modification ledger: one row per capture/refund/cancel. Local actions
 * write a pending row carrying the modification PSP reference; the
 * asynchronous Adyen webhook (CAPTURE/REFUND/CANCELLATION) is matched to
 * that row and only confirms or rolls it back, so a locally-initiated
 * refund is never counted twice.
 */
return new class {
    public function up(): void
    {
        Schema::create('ext_adyen_modifications', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('session_ref', 26);
            $t->string('payment_id', 26)->nullable();
            $t->string('kind', 16);
            $t->string('psp_reference', 128)->nullable();
            $t->string('original_reference', 128)->nullable();
            $t->integer('amount_minor')->default(0);
            $t->string('currency', 3)->default('EUR');
            $t->string('status', 16)->default('pending');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['session_ref', 'kind', 'status']);
            $t->index('psp_reference');
            $t->index('payment_id');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_adyen_modifications');
    }
};
