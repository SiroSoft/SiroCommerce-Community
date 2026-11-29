<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $t): void {
            try { $t->boolean('is_preorder')->default(false); } catch (\Throwable $e) {}
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $t): void {
            try { $t->dropColumn('is_preorder'); } catch (\Throwable $e) {}
        });
    }
};
