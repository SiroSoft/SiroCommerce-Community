<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('customer_impersonation_tokens', function (Blueprint $t): void {
            $t->string('id', 26); $t->string('customer_id', 26); $t->integer('staff_user_id');
            $t->string('token_hash', 64); $t->datetime('expires_at'); $t->datetime('used_at')->nullable();
            $t->datetime('created_at'); $t->primary('id'); $t->index(['token_hash']); $t->index(['customer_id']);
        });
    }

    public function down(): void
    {
        Schema::drop('customer_impersonation_tokens');
    }
};
