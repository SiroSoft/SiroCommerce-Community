<?php

declare(strict_types=1);

namespace App\Modules\Preorder\Application;

use App\Models\Customer;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Repositories\InventoryRepository;
use App\Support\Arr;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Schema;

/**
 * Preorder scheduled scan (W0-5e, SPEC-pre-order §7) — allocation +
 * healing + intent sweep, called from `commerce:scheduled` (every 5 min)
 * under the result key `preorders` (RV-23; distinct from the C6 key
 * `review_requests`).
 *
 * The scan is platform-owned but operates on the plugin's `ext_preorder_*`
 * tables, whose schema is frozen in SPEC-pre-order §4. When the plugin is
 * not installed (tables absent) the scan is a no-op that returns zero
 * counts — it never fails the scheduler run. The C3 lane owns the
 * migrations and must keep the §4 column names this scan reads/writes.
 *
 * Result shape (both modes):
 *   processed     — actions taken (apply) / 0 (dry-run)
 *   skipped       — candidates seen but not processed: dry-run counts the
 *                   would-be actions; on apply it counts head-of-line
 *                   blocked lines (same meaning as the sibling scans)
 *   failed        — rows that errored during processing
 *   allocated     — queue rows moved queued → allocated (would-be on dry-run)
 *   healed        — queue rows created by the healing scan (would-be on dry-run)
 *   intents_swept — stale intent rows deleted (would-be on dry-run)
 *   blocked       — lines that hit head-of-line blocking in the FIFO walk
 *   emails_failed — allocated lines whose preorder_ready mail failed to send
 *   tables_present— whether the plugin tables exist (false = plugin absent)
 *
 * Allocation (SPEC §2 D3): strict FIFO by queue_seq ascending, whole-line
 * only, no skipping — the walk stops at the first queued line that does
 * not fit the remaining restocked qty and logs one `skip` row for it.
 * Allocation is intent + merchant worklist, NOT a hard stock hold: it
 * writes no core reservations row and decrements no inventory (§4, R4).
 */
final class PreorderScheduledScan
{
    /** @var array<string, bool> Scope (store|channel) → allocation enabled. */
    private array $scopeEnabled = [];

    private ?CustomerEngagementService $engagement = null;

    private function engagement(): CustomerEngagementService
    {
        if ($this->engagement !== null) return $this->engagement;
        $resolved = Container::getInstance()->make(CustomerEngagementService::class);
        if (!$resolved instanceof CustomerEngagementService) throw new \RuntimeException('Customer engagement service is unavailable');
        $this->engagement = $resolved;
        return $this->engagement;
    }

    /**
     * Resolve a raw customer identity (auth user id stamp or profile id)
     * to the canonical profile id. Returns null for empty or
     * unresolvable ids — callers treat that as "no member account".
     */
    private function resolveProfileId(?string $customerId): ?string
    {
        if ($customerId === null || $customerId === '') return null;
        try {
            return $this->engagement()->resolveCustomerId($customerId);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    public function scan(int $limit, bool $dryRun): array
    {
        $result = [
            'processed' => 0,
            'skipped' => 0,
            'failed' => 0,
            'allocated' => 0,
            'healed' => 0,
            'intents_swept' => 0,
            'blocked' => 0,
            'emails_failed' => 0,
            'tables_present' => false,
        ];
        if (!Schema::hasTable('ext_preorder_queue')
            || !Schema::hasTable('ext_preorder_allocation_log')
            || !Schema::hasTable('ext_preorder_cart_intents')
            || !Schema::hasTable('ext_preorder_windows')) {
            return $result;
        }
        $result['tables_present'] = true;
        $runId = Ids::new();

        $allocation = $this->allocate($limit, $dryRun, $runId);
        $healing = $this->heal($limit, $dryRun);
        $sweep = $this->sweepIntents($limit, $dryRun);

        $result['allocated'] = $allocation['allocated'];
        $result['blocked'] = $allocation['blocked'];
        $result['failed'] += $allocation['failed'];
        $result['healed'] = $healing['healed'];
        $result['failed'] += $healing['failed'];
        $result['intents_swept'] = $sweep['swept'];
        $result['failed'] += $sweep['failed'];
        $result['emails_failed'] = $allocation['emails_failed'];
        $wouldBe = $result['allocated'] + $result['healed'] + $result['intents_swept'];
        $result['processed'] = $dryRun ? 0 : $wouldBe;
        $result['skipped'] = $dryRun ? $wouldBe : $result['blocked'];
        return $result;
    }

    /**
     * Available qty for one variant (RV-22).
     *
     * Formula: the sum of `sourceAvailability()`'s per-source `available`
     * (itself `on_hand - reserved`) across the variant's ACTIVE sources,
     * clamped per source at 0 — i.e. SUM(MAX(0, on_hand - reserved)).
     * Reused rather than re-derived because `sourceAvailability()` is the
     * platform's own ATP definition (reserveAcrossSources() takes from
     * the same per-source `available`), so the scan can never drift from
     * what checkout can actually reserve; the per-source clamp matches
     * reserveAcrossSources()' take logic (a source whose reserved exceeds
     * its on_hand contributes 0, never a negative that would eat another
     * source's stock). Sources in a non-active state are excluded by
     * sourceAvailability() itself.
     */
    public function availableQty(string $variantId, ?string $storeId = null, ?string $companyId = null): int
    {
        $total = 0;
        foreach ((new InventoryRepository())->sourceAvailability($variantId, $storeId, $companyId) as $source) {
            $total += max(0, Arr::int($source, 'available'));
        }
        return $total;
    }

    /**
     * @return array{allocated: int, blocked: int, failed: int, emails_failed: int}
     */
    private function allocate(int $limit, bool $dryRun, string $runId): array
    {
        $allocated = 0;
        $blocked = 0;
        $failed = 0;
        $emailsFailed = 0;
        $rows = $this->queuedRows($limit);
        // Group by variant, preserving FIFO (queue_seq asc) within each.
        /** @var array<string, list<array<string, mixed>>> $byVariant */
        $byVariant = [];
        foreach ($rows as $row) {
            $byVariant[Arr::str($row, 'variant_id')][] = $row;
        }
        foreach ($byVariant as $variantId => $queueRows) {
            if ($queueRows === []) continue;
            $first = $queueRows[0];
            if (!$this->isScopeEnabled(Arr::str($first, 'store_id'), Arr::str($first, 'channel_id'))) continue;
            $remaining = $this->availableQty($variantId);
            foreach ($queueRows as $row) {
                $qty = Arr::int($row, 'qty');
                if ($qty <= 0) { $failed++; continue; }
                if ($remaining < $qty) {
                    $blocked++;
                    if (!$dryRun) $this->logAllocation($row, 'skip', $runId, $remaining, $remaining, 'Insufficient restocked quantity for whole-line allocation (head-of-line blocking)');
                    break;
                }
                $stockBefore = $remaining;
                $remaining -= $qty;
                if ($dryRun) { $allocated++; continue; }
                try {
                    $updated = Database::table('ext_preorder_queue')->where('id', Arr::str($row, 'id'))->where('state', 'queued')->update([
                        'state' => 'allocated',
                        'qty_allocated' => $qty,
                        'allocated_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    // 0 rows: a concurrent run allocated this row first —
                    // do not log it, mail it, or count it twice.
                    if ($updated !== 1) continue;
                    $this->logAllocation($row, 'auto', $runId, $stockBefore, $remaining, null);
                    $allocated++;
                    if (!$this->sendReadyMail($row)) $emailsFailed++;
                } catch (\Throwable) {
                    $failed++;
                }
            }
        }
        return ['allocated' => $allocated, 'blocked' => $blocked, 'failed' => $failed, 'emails_failed' => $emailsFailed];
    }

    /** @return list<array<string, mixed>> */
    private function queuedRows(int $limit): array
    {
        $statement = Database::connection()->prepare(
            'SELECT q.*, o.number AS order_number, o.guest_email AS order_guest_email,'
            . ' o.customer_id AS order_customer_id, ol.name AS line_name'
            . ' FROM ext_preorder_queue q'
            . ' JOIN orders o ON o.id = q.order_id'
            . ' JOIN order_lines ol ON ol.id = q.order_line_id'
            . " WHERE q.state = 'queued'"
            . ' ORDER BY q.variant_id ASC, q.queue_seq ASC LIMIT ?'
        );
        $statement->execute([$limit]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach ($row as $key => $value) if (is_string($key)) $clean[$key] = $value;
            $out[] = $clean;
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private function logAllocation(array $row, string $action, string $runId, int $stockBefore, int $stockAfter, ?string $reason): void
    {
        Database::table('ext_preorder_allocation_log')->insert([
            'id' => Ids::new(),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'queue_id' => Arr::str($row, 'id'),
            'order_id' => Arr::str($row, 'order_id'),
            'variant_id' => Arr::str($row, 'variant_id'),
            'qty' => Arr::int($row, 'qty'),
            'action' => $action,
            'run_id' => $runId,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'actor' => null,
            'reason' => $reason,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function sendReadyMail(array $row): bool
    {
        $email = Arr::nullableStr($row, 'guest_email');
        if ($email === null || $email === '') $email = Arr::nullableStr($row, 'order_guest_email');
        $customerName = '';
        $customerId = Arr::nullableStr($row, 'customer_id');
        if ($customerId !== null && $customerId !== '') {
            // A legacy row may still carry the raw order stamp (auth user
            // id); resolve it so the lookup below finds the profile.
            $customerId = $this->resolveProfileId($customerId) ?? $customerId;
        }
        if ($customerId === null || $customerId === '') {
            // Fall back to the order stamp, resolved the same way as the
            // queue write (B-02): the raw stamp is the auth user id for
            // member-placed orders, which has no customers row.
            $customerId = $this->resolveProfileId(Arr::nullableStr($row, 'order_customer_id'));
        }
        if ($customerId !== null && $customerId !== '') {
            $customer = Customer::find($customerId);
            if ($customer !== null) {
                $customerRow = Arr::row($customer);
                if ($email === null || $email === '') $email = Arr::nullableStr($customerRow, 'email');
                $customerName = Arr::str($customerRow, 'name');
            }
        }
        if ($email === null || $email === '') return false;
        // order_url is empty here: core has no storefront origin to build
        // it from; the render omits the link line. The C3 lane's manual
        // allocate sends the same template with the real order URL.
        return MailTemplateRegistry::send('preorder.ready', $email, [
            'customer_name' => $customerName !== '' ? $customerName : 'there',
            'product_name' => Arr::str($row, 'line_name', 'your item'),
            'order_number' => Arr::str($row, 'order_number'),
            'order_url' => '',
        ]);
    }

    /** @return array{healed: int, failed: int} */
    private function heal(int $limit, bool $dryRun): array
    {
        $healed = 0;
        $failed = 0;
        $statement = Database::connection()->prepare(
            'SELECT ol.id AS order_line_id, ol.order_id, ol.variant_id, ol.qty,'
            . ' o.store_id, o.channel_id, o.customer_id, o.guest_email, pv.product_id'
            . ' FROM order_lines ol'
            . ' JOIN orders o ON o.id = ol.order_id'
            . ' LEFT JOIN product_variants pv ON pv.id = ol.variant_id'
            . ' LEFT JOIN ext_preorder_queue q ON q.order_id = ol.order_id AND q.order_line_id = ol.id'
            . ' WHERE ol.is_preorder = 1 AND q.id IS NULL LIMIT ?'
        );
        $statement->execute([$limit]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach ($row as $key => $value) if (is_string($key)) $clean[$key] = $value;
            if ($dryRun) { $healed++; continue; }
            try {
                // B-02: the healing writer canonicalizes the order stamp
                // to the profile id, like handleOrderPlaced — a healed
                // row for a member order must be visible to myPreorders().
                $healedCustomerId = $this->resolveProfileId(Arr::nullableStr($clean, 'customer_id'));
                Database::table('ext_preorder_queue')->insert([
                    'id' => Ids::new(),
                    'store_id' => Arr::str($clean, 'store_id'),
                    'channel_id' => Arr::str($clean, 'channel_id'),
                    'order_id' => Arr::str($clean, 'order_id'),
                    'order_line_id' => Arr::str($clean, 'order_line_id'),
                    'product_id' => Arr::nullableStr($clean, 'product_id'),
                    'variant_id' => Arr::str($clean, 'variant_id'),
                    'customer_id' => $healedCustomerId,
                    'guest_email' => Arr::nullableStr($clean, 'guest_email'),
                    'qty' => Arr::int($clean, 'qty'),
                    'qty_allocated' => 0,
                    'queue_seq' => PreorderQueueSequence::next(Arr::str($clean, 'store_id'), Arr::str($clean, 'channel_id'), Arr::str($clean, 'variant_id')),
                    'expected_date_at_order' => null,
                    'expected_date_current' => null,
                    'state' => 'queued',
                    'allocated_at' => null,
                    'fulfilled_at' => null,
                    'cancelled_at' => null,
                    'cancel_reason' => null,
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                $healed++;
            } catch (\Throwable) {
                // Unique-violation race: another writer healed the same row.
                $failed++;
            }
        }
        return ['healed' => $healed, 'failed' => $failed];
    }

    /** @return array{swept: int, failed: int} */
    private function sweepIntents(int $limit, bool $dryRun): array
    {
        $swept = 0;
        $failed = 0;
        $statement = Database::connection()->prepare(
            'SELECT i.id FROM ext_preorder_cart_intents i'
            . ' LEFT JOIN carts c ON c.id = i.cart_id'
            . " WHERE c.id IS NULL OR c.state <> 'open' LIMIT ?"
        );
        $statement->execute([$limit]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach ($row as $key => $value) if (is_string($key)) $clean[$key] = $value;
            $id = Arr::str($clean, 'id');
            if ($id === '') { $failed++; continue; }
            if ($dryRun) { $swept++; continue; }
            try {
                Database::table('ext_preorder_cart_intents')->where('id', $id)->delete();
                $swept++;
            } catch (\Throwable) {
                $failed++;
            }
        }
        return ['swept' => $swept, 'failed' => $failed];
    }

    private function isScopeEnabled(string $storeId, string $channelId): bool
    {
        $key = $storeId . '|' . $channelId;
        if (array_key_exists($key, $this->scopeEnabled)) return $this->scopeEnabled[$key];
        // C3 (SPEC §8 / T16): a disabled lifecycle stops allocation even
        // when the settings flag is still on — `disable()` flips the
        // lifecycle state, not the settings row. No Extension row (never
        // installed) reads as enabled; the tables-present guard above
        // already returns early in that case.
        $enabled = true;
        try {
            $row = \App\Models\Extension::find('siro/preorder-sales');
            if ($row !== null) $enabled = ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable $exception) {
            // F-02: fail CLOSED on a lookup error, with the reason
            // recorded. A missing Extension row (never installed) still
            // reads as enabled above; only an actual lookup failure
            // lands here — and allocation must not proceed while the
            // plugin's state cannot be established. Healing + the intent
            // sweep do not consult this gate (spec §8) and stay active.
            error_log('[preorder-sales] scope-enabled lookup failed, allocation disabled: ' . $exception->getMessage());
            $enabled = false;
        }
        if ($enabled && Schema::hasTable('ext_preorder_settings')) {
            $row = Database::table('ext_preorder_settings')
                ->where('store_id', $storeId)
                ->where('channel_id', $channelId)
                ->first();
            if (is_array($row)) $enabled = Arr::int($row, 'enabled', 1) === 1;
        }
        $this->scopeEnabled[$key] = $enabled;
        return $enabled;
    }
}
