<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ReviewRequests;

use App\Models\Customer;
use App\Models\FulfillmentOrder;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Event;

/**
 * Free Post-Purchase Review Requests (siro/review-requests).
 *
 * One consent-gated, deduped email per delivered order line, N days after
 * delivery (default 7), sent through the platform `review_request` template
 * on the `review-requests.due` scheduler tick. No storefront surface.
 *
 * Dual trigger (SPEC §1.1): `fulfillment.delivered` (primary) and the
 * `order.delivered` typed hook (secondary, incl. pickup). Enqueue is keyed
 * by (store_id, channel_id, order_id, order_line_id) with a unique
 * constraint, so whichever signal fires second is a no-op. Listeners never
 * throw: a failure here must not break the core order/fulfillment flow.
 * After inserting, `enqueueFromOrder()` emits `review-requests.enqueued`
 * with the inserted rows — the causal handoff Pro creates its steps from
 * (see EVENT_ENQUEUED).
 *
 * Scope note: orders carry store_id/channel_id, so queue rows inherit the
 * order's scope (falling back to the platform default scope when the order
 * carries none — e.g. legacy rows).
     */
final class ReviewRequestsService
{
    public const SCOPE_STORE_ID = 'default';
    public const SCOPE_CHANNEL_ID = 'web';

    public const DEFAULT_DELAY_DAYS = 7;
    public const MIN_DELAY_DAYS = 1;
    public const MAX_DELAY_DAYS = 30;
    public const MAX_ATTEMPTS = 3;

    public const EVENT_DUE = 'review-requests.due';
    public const MAIL_EVENT = 'review-requests.due';

    /**
     * Emitted by `enqueueFromOrder()` with `['rows' => [...]]` — the queue
     * rows JUST inserted by this call. This is the causal handoff Pro
     * creates its steps from: Pro must not depend on listener registration
     * order, because in production Pro boots (and registers its
     * `fulfillment.delivered` listener) BEFORE Free — `ExtensionDiscovery`
     * sorts class names, and `…ReviewRequestsPro\Extension` sorts before
     * `…ReviewRequests\Extension` (`'P'` 0x50 < `'\'` 0x5C) — so on the
     * delivery emit Pro's re-read of the queue runs before Free's insert
     * and sees 0 rows. The enqueued event fires only after the insert, so
     * a Pro subscriber always sees the rows.
     */
    public const EVENT_ENQUEUED = 'review-requests.enqueued';

    private ?CustomerEngagementService $engagement = null;

    public function __construct(
        private readonly ?ConsentService $consent = null,
    ) {
    }

    public static function storefrontBaseUrl(): string
    {
        $url = trim((string) (Env::get('STOREFRONT_URL', '') !== '' ? Env::get('STOREFRONT_URL', '') : Env::get('APP_URL', 'https://ecommerce.sirophp.com')));
        return rtrim($url, '/') ?: 'https://ecommerce.sirophp.com';
    }

    public static function reviewUrl(string $productId, string $orderId, string $orderLineId): string
    {
        return self::storefrontBaseUrl() . '/account?review_product=' . urlencode($productId)
            . '&review_order=' . urlencode($orderId)
            . '&review_line=' . urlencode($orderLineId)
            . '#account-reviews-title';
    }

    /**
     * @return array{store_id: string, channel_id: string}
     */
    public static function defaultScope(): array
    {
        return ['store_id' => self::SCOPE_STORE_ID, 'channel_id' => self::SCOPE_CHANNEL_ID];
    }

    public static function idempotencyKey(string $storeId, string $channelId, string $orderLineId, int $step = 1): string
    {
        return 'review-request:' . $storeId . ':' . $channelId . ':' . $orderLineId . ':step-' . $step;
    }

    /**
     * @return string due datetime (Y-m-d H:i:s), delay clamped to 1..30 days
     */
    public static function dueAt(string $deliveredAt, int $delayDays): string
    {
        $ts = strtotime($deliveredAt);
        if ($ts === false) $ts = time();
        return date('Y-m-d H:i:s', $ts + self::clampDelay($delayDays) * 86400);
    }

    public static function clampDelay(int $delayDays): int
    {
        return max(self::MIN_DELAY_DAYS, min(self::MAX_DELAY_DAYS, $delayDays));
    }

    // ------------------------------------------------------------ listeners

    /**
 * Handle one `fulfillment.delivered` payload. Never throws.
     * @param array<string, mixed> $payload
     */
    public function onFulfillmentDelivered(array $payload): void
    {
        try {
            $fulfillmentId = Arr::str($payload, 'fulfillment_id');
            if ($fulfillmentId === '') return;
            $fulfillment = FulfillmentOrder::find($fulfillmentId);
            if ($fulfillment === null) return;
            /** @var array<string, mixed> $fulfillmentRow */
            $fulfillmentRow = Arr::row($fulfillment);
            $orderId = Arr::str($fulfillmentRow, 'order_id');
            if ($orderId === '') return;
            $this->enqueueFromOrder($orderId, date('Y-m-d H:i:s'));
        } catch (\Throwable $exception) {
            error_log('[review-requests] fulfillment.delivered listener failed: ' . $exception->getMessage());
        }
    }

    /**
 * Handle one `order.delivered` hook payload. Never throws.
     * @param array<string, mixed> $payload
     */
    public function onOrderDelivered(array $payload): void
    {
        try {
            $orderId = Arr::str($payload, 'order_id');
            if ($orderId === '') return;
            $this->enqueueFromOrder($orderId, date('Y-m-d H:i:s'));
        } catch (\Throwable $exception) {
            error_log('[review-requests] order.delivered listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * Cancel still-pending rows when a review is submitted for the line, so
     * a fast reviewer never gets the ask after submitting. Never throws.
     * @param array<string, mixed> $payload
     */
    public function onReviewSubmitted(array $payload): void
    {
        try {
            $reviewId = Arr::str($payload, 'review_id');
            if ($reviewId === '') return;
            $review = ProductReview::find($reviewId);
            if ($review === null) return;
            /** @var array<string, mixed> $reviewRow */
            $reviewRow = Arr::row($review);
            $lineId = Arr::str($reviewRow, 'order_line_id');
            if ($lineId === '') return;
            $this->cancelPendingForLine($lineId);
        } catch (\Throwable $exception) {
            error_log('[review-requests] review.submitted listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * Process due rows on the `review-requests.due` tick. Never throws.
     * @param array<string, mixed> $payload
     * @return array{processed: int, sent: int, failed: int, superseded: int, skipped: int, retried: int}
     */
    public function onDueTick(array $payload): array
    {
        /** @var array{processed: int, sent: int, failed: int, superseded: int, skipped: int, retried: int} $summary */
        $summary = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'superseded' => 0, 'skipped' => 0, 'retried' => 0];
        try {
            $limit = Arr::int($payload, 'limit', 100);
            $now = Arr::str($payload, 'at');
            if ($now === '' || strtotime($now) === false) $now = date('Y-m-d H:i:s');
            $result = $this->processDue($now, $limit > 0 ? $limit : 100);
            $summary = array_merge($summary, $result);
        } catch (\Throwable $exception) {
            error_log('[review-requests] due tick failed: ' . $exception->getMessage());
        }
        return $summary;
    }

    // ------------------------------------------------------------- enqueue

    /**
     * Enqueue one row per delivered order line. Idempotent: a second call
     * for the same order/line is a no-op (unique key + pre-check).
     *
     * B-01: member-placed orders are stamped with the auth user id, not
     * the customer profile id. The stamp is resolved through the public
     * `CustomerEngagementService::resolveCustomerId()` (the C1 consume
     * precedent, commit `eb99b35`) before the `Customer::find()` lookup,
     * and the resolved profile id is what the queue row stores — so the
     * send-time consent check and the Pro coupon mail, which both read
     * the row's `customer_id`, also see a profile id. An unresolvable
     * stamp fails closed (no row, counted failed): without a profile
     * there is no customer row — and no email — to send to.
     * @return array{enqueued: int, skipped_guest: int, failed: int}
     */
    public function enqueueFromOrder(string $orderId, string $deliveredAt): array
    {
        $counts = ['enqueued' => 0, 'skipped_guest' => 0, 'failed' => 0];
        $order = Order::find($orderId);
        if ($order === null) {
            $counts['failed']++;
            return $counts;
        }
        /** @var array<string, mixed> $orderRow */
        $orderRow = Arr::row($order);
        $customerId = Arr::str($orderRow, 'customer_id');
        if ($customerId === '') {
            // Guest orders have no consent record the plugin can check days
            // after delivery (SPEC §3.1.5) — skipped, never enqueued.
            $counts['skipped_guest']++;
            return $counts;
        }
        try {
            $customerId = $this->engagement()->resolveCustomerId($customerId);
        } catch (\Throwable $exception) {
            error_log('[review-requests] enqueue skipped for order ' . $orderId . ': ' . $exception->getMessage());
            $counts['failed']++;
            return $counts;
        }
        $scope = $this->scopeForOrder($orderRow);
        $delayDays = $this->delayDaysForScope($scope);
        $customer = Customer::find($customerId);
        /** @var array<string, mixed> $customerRow */
        $customerRow = $customer === null ? [] : Arr::row($customer);
        $email = Arr::str($customerRow, 'email');
        $name = Arr::str($customerRow, 'name');
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $counts['failed']++;
            return $counts;
        }
        /** @var list<array<string, mixed>> $lines */
        $lines = [];
        foreach (OrderLine::query()->where('order_id', $orderId)->get() as $line) {
            /** @var array<string, mixed> $lineRow */
            $lineRow = Arr::row($line);
            $lines[] = $lineRow;
        }
        if ($lines === []) {
            $counts['failed']++;
            return $counts;
        }
        $enqueuedRows = [];
        foreach ($lines as $line) {
            $lineId = Arr::str($line, 'order_line_id', Arr::str($line, 'id'));
            if ($lineId === '') {
                $counts['failed']++;
                continue;
            }
            $productId = $this->resolveProductId(Arr::str($line, 'variant_id'));
            if ($productId === null) {
                // Unresolvable line: skipped, counted as failed — never
                // enqueued with a broken link (SPEC §3.1.1).
                $counts['failed']++;
                continue;
            }
            $row = $this->enqueueLine($scope, $orderRow, $line, $lineId, $customerId, $email, $name, $productId, $deliveredAt, $delayDays);
            if ($row !== null) {
                $counts['enqueued']++;
                $enqueuedRows[] = $row;
            }
        }
        if ($enqueuedRows !== []) {
            // Causal handoff (see EVENT_ENQUEUED): emit only after the
            // inserts, carrying the inserted rows, so a Pro subscriber
            // creates steps from the payload instead of re-reading the
            // queue — which it cannot do reliably on the delivery emit.
            Event::emit(self::EVENT_ENQUEUED, ['rows' => $enqueuedRows]);
        }
        return $counts;
    }

    /**
     * Insert one queue row for a delivered order line. Returns the inserted
     * row (so the caller can hand it to the `review-requests.enqueued`
     * event), or null when the line was already enqueued or the insert
     * lost a concurrent first-write race.
     *
     * @param array<string, string> $scope
     * @param array<string, mixed> $orderRow
     * @param array<string, mixed> $line
     * @return array<string, mixed>|null
     */
    private function enqueueLine(array $scope, array $orderRow, array $line, string $lineId, string $customerId, string $email, string $name, string $productId, string $deliveredAt, int $delayDays): ?array
    {
        $storeId = $scope['store_id'];
        $channelId = $scope['channel_id'];
        $orderId = Arr::str($orderRow, 'id');
        $existing = $this->firstRow(
            'SELECT id FROM ext_review_requests_queue WHERE store_id = ? AND channel_id = ? AND order_id = ? AND order_line_id = ?',
            [$storeId, $channelId, $orderId, $lineId]
        );
        if ($existing !== null) return null;
        $now = date('Y-m-d H:i:s');
        $row = [
            'id' => Ids::new(),
            'store_id' => $storeId,
            'channel_id' => $channelId,
            'order_id' => $orderId,
            'order_line_id' => $lineId,
            'customer_id' => $customerId,
            'customer_email' => $email,
            'customer_name' => $name,
            'product_id' => $productId,
            'product_name' => Arr::str($line, 'name'),
            'delivered_at' => $deliveredAt,
            'due_at' => self::dueAt($deliveredAt, $delayDays),
            'status' => 'pending',
            'sent_at' => null,
            'attempts' => 0,
            'last_error' => null,
            'idempotency_key' => self::idempotencyKey($storeId, $channelId, $lineId, 1),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        try {
            Database::table('ext_review_requests_queue')->insert($row);
        } catch (\Throwable) {
            // Concurrent first-write race on the unique key: the winner's
            // row stands; a second enqueue is a no-op either way.
            return null;
        }
        return $row;
    }

    /** Resolve variant_id -> product_id the same way ReviewStoreAdapter does. */
    private function resolveProductId(string $variantId): ?string
    {
        if ($variantId === '') return null;
        $variant = ProductVariant::find($variantId);
        if ($variant === null) return null;
        $productId = Arr::str(Arr::row($variant), 'product_id');
        return $productId === '' ? null : $productId;
    }

    /**
     * @param array<string, mixed> $orderRow
     * @return array{store_id: string, channel_id: string}
     */
    private function scopeForOrder(array $orderRow): array
    {
        $storeId = Arr::str($orderRow, 'store_id');
        $channelId = Arr::str($orderRow, 'channel_id');
        return [
            'store_id' => $storeId !== '' ? $storeId : self::SCOPE_STORE_ID,
            'channel_id' => $channelId !== '' ? $channelId : self::SCOPE_CHANNEL_ID,
        ];
    }

    /**
     * @param array<string, string> $scope
     */
    private function delayDaysForScope(array $scope): int
    {
        $row = $this->firstRow(
            'SELECT delay_days FROM ext_review_requests_settings WHERE store_id = ? AND channel_id = ?',
            [$scope['store_id'], $scope['channel_id']]
        );
        if ($row === null) return self::DEFAULT_DELAY_DAYS;
        return self::clampDelay(Arr::int($row, 'delay_days', self::DEFAULT_DELAY_DAYS));
    }

    /**
     * @param array<string, string> $scope
     */
    private function enabledForScope(array $scope): bool
    {
        $row = $this->firstRow(
            'SELECT enabled FROM ext_review_requests_settings WHERE store_id = ? AND channel_id = ?',
            [$scope['store_id'], $scope['channel_id']]
        );
        if ($row === null) return true;
        return Arr::int($row, 'enabled', 1) === 1;
    }

    // ----------------------------------------------------------- due sender

    /**
     * Send eligibility (SPEC §3.1.6 as amended 27 Nov 2026 — coordinator
     * decision on SPEC-DEFECT-1, user-approved 22:11 ICT).
     *
     * A due row may send when the order state is `delivered` or `picked_up`,
     * OR the order has a fulfillment in `delivered` state. Fulfillment
     * delivery is the actual receipt signal; core never transitions the
     * order to `delivered` automatically, so the order-state check alone
     * would silently drop fulfillment-flow merchants. `order_not_delivered`
     * applies only when none of these holds.
     *
     * Uses `->get()` (fetch-all) rather than `->first()` for the fulfillment
     * lookup: core `Database::first()` leaves the statement cursor open,
     * which blocks later DDL on SQLite (see PLATFORM-BUG-1).
     */
    public static function isOrderDelivered(string $orderId, string $orderState): bool
    {
        if (in_array($orderState, ['delivered', 'picked_up'], true)) return true;
        if ($orderId === '') return false;
        return FulfillmentOrder::query()
            ->where('order_id', $orderId)
            ->where('state', 'delivered')
            ->get() !== [];
    }

    /**
     * Send due rows (status pending, due_at <= now), oldest due first.
     * @return array{processed: int, sent: int, failed: int, superseded: int, skipped: int, retried: int}
     */
    public function processDue(string $now, int $limit = 100): array
    {
        /** @var array{processed: int, sent: int, failed: int, superseded: int, skipped: int, retried: int} $summary */
        $summary = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'superseded' => 0, 'skipped' => 0, 'retried' => 0];
        $rows = Database::select(
            'SELECT * FROM ext_review_requests_queue WHERE status = ? AND due_at <= ? ORDER BY due_at ASC LIMIT ' . max(1, $limit),
            ['pending', $now]
        );
        foreach ($rows as $row) {
            $summary['processed']++;
            $outcome = $this->processRow($row, $now);
            $summary[$outcome]++;
        }
        return $summary;
    }

    /**
     * @param array<string, mixed> $row
     * @return 'sent'|'failed'|'superseded'|'skipped'|'retried'
     */
    private function processRow(array $row, string $now): string
    {
        $id = Arr::str($row, 'id');
        $scope = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        if (!$this->enabledForScope($scope)) return 'skipped';
        // Atomic claim: only the tick that wins the attempts increment owns
        // this row for this pass (the scheduler lock serializes ticks; the
        // claim guards re-entry within a tick).
        $claimed = $this->claimRow($id, (int) Arr::int($row, 'attempts'));
        if (!$claimed) return 'skipped';
        $attempts = Arr::int($row, 'attempts') + 1;

        // Send-time revalidation (SPEC §3.1.6 as amended 27 Nov 2026):
        // order `delivered`/`picked_up`, or a fulfillment delivered.
        $order = Order::find(Arr::str($row, 'order_id'));
        /** @var array<string, mixed> $orderRow */
        $orderRow = $order === null ? [] : Arr::row($order);
        if ($order === null || !self::isOrderDelivered(Arr::str($row, 'order_id'), Arr::str($orderRow, 'state'))) {
            // An order with no delivery signal at all is data drift; do
            // not retry forever.
            $this->markFailed($id, $now, 'order_not_delivered', $attempts);
            return 'failed';
        }
        if ($this->reviewExistsForLine(Arr::str($row, 'order_line_id'))) {
            $this->markStatus($id, 'superseded', $now, null, $attempts);
            return 'superseded';
        }
        if (!$this->hasMarketingConsent(Arr::str($row, 'customer_id'))) {
            $this->markFailed($id, $now, 'consent_revoked', $attempts);
            return 'failed';
        }
        $sent = MailTemplateRegistry::send(self::MAIL_EVENT, Arr::str($row, 'customer_email'), [
            'customer_name' => Arr::str($row, 'customer_name'),
            'product_name' => Arr::str($row, 'product_name'),
            'review_url' => self::reviewUrl(Arr::str($row, 'product_id'), Arr::str($row, 'order_id'), Arr::str($row, 'order_line_id')),
            'coupon_note' => '',
        ]);
        if (!$sent) {
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->markFailed($id, $now, 'mail_send_failed', $attempts);
                return 'failed';
            }
            // Still pending: the next tick retries (attempts already counted).
            $this->markAttempt($id, $now, 'mail_send_failed', $attempts);
            return 'retried';
        }
        $this->markStatus($id, 'sent', $now, $now, $attempts);
        return 'sent';
    }

    private function claimRow(string $id, int $attempts): bool
    {
        try {
            $stmt = Database::connection()->prepare(
                "UPDATE ext_review_requests_queue SET attempts = ?, updated_at = ? WHERE id = ? AND status = 'pending'"
            );
            if (!($stmt instanceof \PDOStatement)) return false;
            $stmt->execute([$attempts + 1, date('Y-m-d H:i:s'), $id]);
            return $stmt->rowCount() === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function markStatus(string $id, string $status, string $now, ?string $sentAt, int $attempts): void
    {
        try {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_review_requests_queue SET status = ?, sent_at = ?, attempts = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) $stmt->execute([$status, $sentAt, $attempts, $now, $id]);
        } catch (\Throwable $exception) {
            error_log('[review-requests] status update failed: ' . $exception->getMessage());
        }
    }

    private function markFailed(string $id, string $now, string $error, int $attempts): void
    {
        try {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_review_requests_queue SET status = ?, last_error = ?, attempts = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) $stmt->execute(['failed', $error, $attempts, $now, $id]);
        } catch (\Throwable $exception) {
            error_log('[review-requests] failed-mark failed: ' . $exception->getMessage());
        }
        error_log('[review-requests] send failed row ' . $id . ': ' . $error);
    }

    private function markAttempt(string $id, string $now, string $error, int $attempts): void
    {
        try {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_review_requests_queue SET last_error = ?, attempts = ?, updated_at = ? WHERE id = ? AND status = ?'
            );
            if ($stmt instanceof \PDOStatement) $stmt->execute([$error, $attempts, $now, $id, 'pending']);
        } catch (\Throwable $exception) {
            error_log('[review-requests] attempt-mark failed: ' . $exception->getMessage());
        }
        error_log('[review-requests] send attempt failed row ' . $id . ': ' . $error);
    }

    private function reviewExistsForLine(string $orderLineId): bool
    {
        if ($orderLineId === '') return false;
        return ProductReview::query()->where('order_line_id', $orderLineId)->first() !== null;
    }

    private function cancelPendingForLine(string $orderLineId): void
    {
        try {
            $stmt = Database::connection()->prepare(
                "UPDATE ext_review_requests_queue SET status = 'cancelled', updated_at = ? WHERE order_line_id = ? AND status = 'pending'"
            );
            if ($stmt instanceof \PDOStatement) $stmt->execute([date('Y-m-d H:i:s'), $orderLineId]);
        } catch (\Throwable $exception) {
            error_log('[review-requests] cancel pending failed: ' . $exception->getMessage());
        }
    }

    private function hasMarketingConsent(string $customerId): bool
    {
        try {
            return $this->consent()->hasMarketingConsent($customerId);
        } catch (\Throwable) {
            // Fail closed: without a readable consent answer, send nothing.
            return false;
        }
    }

    private function consent(): ConsentService
    {
        if ($this->consent !== null) return $this->consent;
        $resolved = Container::getInstance()->make(ConsentService::class);
        if (!$resolved instanceof ConsentService) throw new \RuntimeException('Consent service is unavailable');
        return $resolved;
    }

    private function engagement(): CustomerEngagementService
    {
        if ($this->engagement !== null) return $this->engagement;
        $resolved = Container::getInstance()->make(CustomerEngagementService::class);
        if (!$resolved instanceof CustomerEngagementService) throw new \RuntimeException('Customer engagement service is unavailable');
        $this->engagement = $resolved;
        return $this->engagement;
    }

    // -------------------------------------------------------------- resend

    /**
     * Admin resend of a failed row: back to pending, due now, attempts
     * reset. Idempotent: resending a non-failed row returns it unchanged.
     * @return array<string, mixed>|null
     */
    public function resend(string $id): ?array
    {
        $row = $this->firstRow('SELECT * FROM ext_review_requests_queue WHERE id = ?', [$id]);
        if ($row === null) return null;
        if (Arr::str($row, 'status') !== 'failed') return $row;
        $now = date('Y-m-d H:i:s');
        try {
            $stmt = Database::connection()->prepare(
                "UPDATE ext_review_requests_queue SET status = 'pending', due_at = ?, attempts = 0, last_error = NULL, updated_at = ? WHERE id = ? AND status = 'failed'"
            );
            if ($stmt instanceof \PDOStatement) $stmt->execute([$now, $now, $id]);
        } catch (\Throwable $exception) {
            error_log('[review-requests] resend failed: ' . $exception->getMessage());
            return null;
        }
        return $this->firstRow('SELECT * FROM ext_review_requests_queue WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------- settings

    /**
     * @return array<string, mixed>
     */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row !== null) return $this->presentSettings($row);
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => true,
            'delay_days' => self::DEFAULT_DELAY_DAYS,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Upsert settings for the scope. Validation mirrors the manifest
     * contract: delay_days 1-30. Throws InvalidArgumentException on bad input.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $delay = Arr::int($data, 'delay_days', self::DEFAULT_DELAY_DAYS);
        if ($delay < self::MIN_DELAY_DAYS || $delay > self::MAX_DELAY_DAYS) {
            throw new \InvalidArgumentException('delay_days must be between 1 and 30');
        }
        $enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true;
        $scopeRow = ExtensionScope::fromScope($scope);
        $now = date('Y-m-d H:i:s');
        $existing = $this->findSettings($scope);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_review_requests_settings SET enabled = ?, delay_days = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$enabled ? 1 : 0, $delay, $now, $scopeRow['store_id'], $scopeRow['channel_id'], Arr::str($existing, 'id')]);
            }
            // Present from the written values — no post-write re-read.
            return $this->presentSettings(array_merge($existing, ['enabled' => $enabled ? 1 : 0, 'delay_days' => $delay, 'updated_at' => $now]));
        }
        $id = Ids::new();
        try {
            Database::table('ext_review_requests_settings')->insert([
                'id' => $id,
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'enabled' => $enabled ? 1 : 0,
                'delay_days' => $delay,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
            // Concurrent first-write race: the row now exists — re-read it.
            $row = $this->findSettings($scope);
            if ($row === null) throw new \RuntimeException('Review request settings could not be saved');
            return $this->presentSettings($row);
        }
        return $this->presentSettings([
            'id' => $id,
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'enabled' => $enabled ? 1 : 0,
            'delay_days' => $delay,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** Seed the defaults row for a scope on first enable (idempotent). */
    public function seedSettings(CommerceScope $scope): void
    {
        if ($this->findSettings($scope) !== null) return;
        $this->saveSettings($scope, ['enabled' => true, 'delay_days' => self::DEFAULT_DELAY_DAYS]);
    }

    /**
     * First-row read that exhausts the cursor. Do NOT use Database::first()
     * here: it fetches one row and returns the cached prepared statement
     * still active, and an active statement blocks DROP TABLE on SQLite
     * (SQLITE_LOCKED) — which breaks uninstall-with-remove-data after any
     * boot() that seeds settings. Database::select() fetches all rows, so
     * the cursor is done. Same result, same cache behaviour.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = Database::select($sql, $params);
        return $rows[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSettings(CommerceScope $scope): ?array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        return $this->firstRow(
            'SELECT * FROM ext_review_requests_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        return [
            'id' => Arr::nullableStr($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => Arr::int($row, 'enabled') === 1,
            'delay_days' => Arr::int($row, 'delay_days', self::DEFAULT_DELAY_DAYS),
            'created_at' => Arr::nullableStr($row, 'created_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ];
    }

    // ----------------------------------------------------------- admin reads

    /**
     * Admin overview stats for a scope. All counts computed live from the
     * queue (+ a join to product_reviews for attribution) — no cached counters.
     * @return array{stats: list<array{label: string, value: int|string}>}
     */
    public function overview(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        [$where, $params] = ExtensionScope::where($scopeRow);
        $counts = [];
        foreach (['pending', 'sent', 'failed', 'superseded', 'cancelled'] as $status) {
            $row = $this->firstRow(
                "SELECT COUNT(*) AS n FROM ext_review_requests_queue WHERE {$where} AND status = ?",
                [...$params, $status]
            );
            $counts[$status] = $row === null ? 0 : Arr::int($row, 'n');
        }
        $sent7 = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_review_requests_queue WHERE {$where} AND status = 'sent' AND sent_at >= ?",
            [...$params, date('Y-m-d H:i:s', time() - 7 * 86400)]
        );
        $sent30 = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_review_requests_queue WHERE {$where} AND status = 'sent' AND sent_at >= ?",
            [...$params, date('Y-m-d H:i:s', time() - 30 * 86400)]
        );
        $attributed = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_review_requests_queue q WHERE {$where} AND q.status = 'sent' AND EXISTS (SELECT 1 FROM product_reviews r WHERE r.order_line_id = q.order_line_id)",
            $params
        );
        $oldest = $this->firstRow(
            "SELECT MIN(due_at) AS d FROM ext_review_requests_queue WHERE {$where} AND status = 'pending'",
            $params
        );
        return ['stats' => [
            ['label' => 'Queued requests', 'value' => $counts['pending']],
            ['label' => 'Requests sent', 'value' => $counts['sent']],
            ['label' => 'Failed requests', 'value' => $counts['failed']],
            ['label' => 'Superseded requests', 'value' => $counts['superseded']],
            ['label' => 'Cancelled requests', 'value' => $counts['cancelled']],
            ['label' => 'Sent in last 7 days', 'value' => $sent7 === null ? 0 : Arr::int($sent7, 'n')],
            ['label' => 'Sent in last 30 days', 'value' => $sent30 === null ? 0 : Arr::int($sent30, 'n')],
            ['label' => 'Attributed reviews', 'value' => $attributed === null ? 0 : Arr::int($attributed, 'n')],
            ['label' => 'Oldest pending due at', 'value' => $oldest === null ? '' : Arr::str($oldest, 'd')],
        ]];
    }

    /**
     * Admin requests table for a scope (newest first, max 50 rows).
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function requestsTable(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        // Qualified scope: orders also carry store_id/channel_id, so the
        // shared ExtensionScope::where fragment would be ambiguous here.
        $where = 'q.store_id = ? AND q.channel_id = ?';
        $params = [$scopeRow['store_id'], $scopeRow['channel_id']];
        /** @var list<array<string, mixed>> $rows */
        $rows = Database::select(
            "SELECT q.*, o.number AS order_number FROM ext_review_requests_queue q LEFT JOIN orders o ON o.id = q.order_id WHERE {$where} ORDER BY q.created_at DESC LIMIT 50",
            $params
        );
        $columns = [
            ['key' => 'order_number', 'label' => 'Order'],
            ['key' => 'product_name', 'label' => 'Product'],
            ['key' => 'customer_name', 'label' => 'Customer'],
            ['key' => 'customer_email', 'label' => 'Email'],
            ['key' => 'delivered_at', 'label' => 'Delivered at'],
            ['key' => 'due_at', 'label' => 'Due at'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'sent_at', 'label' => 'Sent at'],
            ['key' => 'attempts', 'label' => 'Attempts'],
        ];
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => Arr::str($row, 'id'),
                'order_number' => Arr::str($row, 'order_number'),
                'product_name' => Arr::str($row, 'product_name'),
                'customer_name' => Arr::str($row, 'customer_name'),
                'customer_email' => Arr::str($row, 'customer_email'),
                'delivered_at' => Arr::str($row, 'delivered_at'),
                'due_at' => Arr::str($row, 'due_at'),
                'status' => Arr::str($row, 'status'),
                'sent_at' => Arr::str($row, 'sent_at'),
                'attempts' => (string) Arr::int($row, 'attempts'),
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $out]];
    }
}
