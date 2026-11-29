<?php

declare(strict_types=1);

namespace App\Modules\Preorder\Application;

use Siro\Core\Database;

/**
 * Shared FIFO sequence assignment for the preorder queue (SPEC-pre-order
 * §4.1, mechanism (b) — RV-21 fix). `queue_seq` is a plain bigint with no
 * DB default; every writer assigns it through this helper and only this
 * helper: the `order.placed` listener in the C3 lane and the healing scan
 * in PreorderScheduledScan. No other code path assigns `queue_seq`.
 *
 * The sequence is scoped per (store_id, channel_id, variant_id) because
 * allocation is per variant; values are comparable only within one
 * variant's queue, never across variants.
 */
final class PreorderQueueSequence
{
    /**
     * Next `queue_seq` for one variant's queue: MAX(queue_seq)+1, or 1
     * when the queue is empty. Runs inside a transaction and locks the
     * variant's window row (the lock anchor — a purchasable preorder
     * always has a window row) with FOR UPDATE; when no window row exists
     * (healing a row whose window was deleted) it locks the variant's
     * existing queue rows instead. On SQLite lockForUpdate() is a no-op
     * and the transaction itself serializes writers. The unique key
     * (store_id, channel_id, variant_id, queue_seq) is the backstop: a
     * residual race fails loudly as a unique violation instead of
     * silently duplicating a queue position.
     */
    public static function next(string $storeId, string $channelId, string $variantId): int
    {
        $result = Database::transaction(static function () use ($storeId, $channelId, $variantId): int {
            $window = Database::table('ext_preorder_windows')
                ->where('store_id', $storeId)
                ->where('channel_id', $channelId)
                ->where('variant_id', $variantId)
                ->lockForUpdate()
                ->first();
            if ($window === null) {
                Database::table('ext_preorder_queue')
                    ->where('store_id', $storeId)
                    ->where('channel_id', $channelId)
                    ->where('variant_id', $variantId)
                    ->lockForUpdate()
                    ->get();
            }
            $max = Database::table('ext_preorder_queue')
                ->where('store_id', $storeId)
                ->where('channel_id', $channelId)
                ->where('variant_id', $variantId)
                ->max('queue_seq');
            return (int) $max + 1;
        });
        if (!is_numeric($result)) throw new \RuntimeException('Could not read the preorder queue sequence');
        return (int) $result;
    }
}
