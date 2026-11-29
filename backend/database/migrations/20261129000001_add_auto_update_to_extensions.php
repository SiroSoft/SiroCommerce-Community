<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::table('extensions', function (Blueprint $t): void {
            $t->boolean('auto_update')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropColumn('extensions', 'auto_update');
    }
};
