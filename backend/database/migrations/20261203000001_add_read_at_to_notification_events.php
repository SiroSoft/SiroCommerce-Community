<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * N12: read-state for admin notification events. The bell lists
 * commerce_notification_events but the table had no read-state, so every
 * event was shown as unread forever. read_at/read_by persist the dismiss;
 * the bell lists unread-only by default.
 */
return new class {
    public function up(): void
    {
        Schema::table('commerce_notification_events', function (Blueprint $t): void {
            $t->datetime('read_at')->nullable();
            $t->string('read_by', 128)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commerce_notification_events', function (Blueprint $t): void {
            $t->dropColumn('read_at');
            $t->dropColumn('read_by');
        });
    }
};
