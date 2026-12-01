<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('group_id', 26)->nullable();
            $table->index(['group_id'], 'idx_customers_group_id');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropIndex('idx_customers_group_id');
            $table->dropColumn('group_id');
        });
    }
};
