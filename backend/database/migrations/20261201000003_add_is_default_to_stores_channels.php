<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('is_default')->default(false);
        });
        Schema::table('channels', function (Blueprint $table): void {
            $table->boolean('is_default')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('is_default');
        });
        Schema::table('channels', function (Blueprint $table): void {
            $table->dropColumn('is_default');
        });
    }
};
