<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ProductAuctions;

use App\Modules\Checkout\Contracts\InventoryPort;
use App\Modules\Checkout\Contracts\OrderPort;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Shared\Domain\Currency;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Container;
use Siro\Core\Database;

/**
 * Product Auctions scoped by store/channel.
 *
 * A merchant auctions one product (or one variant) with a start price,
 * an optional reserve, a fixed bid increment and a scheduled window.
 * Bids are placed by signed-in customers only; the bidder identity is
 * the session user id, never a request-supplied id. Every bid runs in
 * a transaction that locks the auction row (SELECT ... FOR UPDATE on
 * MySQL; SQLite serializes writers), re-reads the current price under
 * the lock and only then inserts, so two simultaneous bids cannot
 * both become the highest bid. A bid in the anti-sniping window
 * extends the end time.
 *
 * Settlement is lazy but exact: any read/bid/admin action first
 * finalizes auctions whose end time has passed (and wins whose
 * payment deadline has passed). The winner, when the reserve is met,
 * gets a real core order at the winning price (inventory reserved and
 * committed through the core ports, order pending ->
 * awaiting_payment) with a payment deadline. A bank-transfer proof
 * submitted on or before the deadline freezes expiry (settlement
 * `awaiting_verification`) until the merchant captures (paid) or
 * rejects the proof, which reopens a short payment window. If the
 * deadline passes with no on-time proof, the settings decide: offer
 * the item to the next-highest
 * distinct bidder at their bid, relist a fresh auction, or close as
 * no-sale. No money is ever handled as a float; amounts are integer
 * minor units in the auction currency.
 *
 * Notifications are in-app rows plus best-effort email through the
 * core mailer; the recorded email_status is honest (sent / failed /
 * not_configured / not_requested).
 */
final class ProductAuctionsService
{
    /** @var list<string> */
    public const STATUSES = ['draft', 'live', 'ended', 'cancelled'];

    /** @var list<string> */
    public const EXPIRY_ACTIONS = ['offer_next', 'relist', 'none'];

    public const MAX_EXTENSIONS = 50;

    /** Hours a winner gets to resubmit after a proof rejection. */
    public const PROOF_REJECT_WINDOW_HOURS = 24;
    public const MAX_BID_HISTORY = 50;

    private const AUCTION_COLUMNS = 'id, store_id, channel_id, product_id, variant_id, title, currency, '
        . 'start_price_minor, reserve_price_minor, bid_increment_minor, current_bid_minor, '
        . 'current_bidder_id, bid_count, status, starts_at, ends_at, original_ends_at, '
        . 'anti_sniping_minutes, extension_minutes, extension_count, winner_user_id, winner_bid_id, '
        . 'winning_amount_minor, reserve_met, settlement_status, payment_deadline_at, order_id, '
        . 'order_number, reservation_id, offered_user_id, offered_amount_minor, offer_deadline_at, '
        . 'relisted_auction_id, created_by, cancelled_reason, ended_at, created_at, updated_at';

    /** @var null|\Closure(): int */
    private readonly ?\Closure $clock;

    /** @param null|callable(): int $clock Unix timestamp source (tests). */
    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function stamp(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }

    private function parseTime(string $value): ?int
    {
        $parsed = strtotime($value);
        return $parsed === false ? null : $parsed;
    }

    // ------------------------------------------------------------- settings

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array{enabled: bool, default_anti_sniping_minutes: int, default_extension_minutes: int, payment_window_hours: int, expiry_action: string, relist_duration_hours: int, notify_winner: bool, notify_outbid: bool}
     */
    private function settingsRow(array $scopeRow): array
    {
        $row = $this->firstRow(
            'SELECT enabled, default_anti_sniping_minutes, default_extension_minutes, '
            . 'payment_window_hours, expiry_action, relist_duration_hours, notify_winner, notify_outbid '
            . 'FROM ext_product_auction_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($row === null) {
            return [
                'enabled' => true,
                'default_anti_sniping_minutes' => 5,
                'default_extension_minutes' => 5,
                'payment_window_hours' => 48,
                'expiry_action' => 'offer_next',
                'relist_duration_hours' => 72,
                'notify_winner' => true,
                'notify_outbid' => true,
            ];
        }
        $action = Arr::str($row, 'expiry_action', 'offer_next');
        return [
            'enabled' => Arr::int($row, 'enabled', 1) === 1,
            'default_anti_sniping_minutes' => Arr::int($row, 'default_anti_sniping_minutes', 5),
            'default_extension_minutes' => Arr::int($row, 'default_extension_minutes', 5),
            'payment_window_hours' => Arr::int($row, 'payment_window_hours', 48),
            'expiry_action' => in_array($action, self::EXPIRY_ACTIONS, true) ? $action : 'offer_next',
            'relist_duration_hours' => Arr::int($row, 'relist_duration_hours', 72),
            'notify_winner' => Arr::int($row, 'notify_winner', 1) === 1,
            'notify_outbid' => Arr::int($row, 'notify_outbid', 1) === 1,
        ];
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        return $this->settingsRow($scopeRow) + ['mail_configured' => Mailer::isConfigured()];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $current = $this->settingsRow($scopeRow);
        $enabled = $this->boolField($data, 'enabled', $current['enabled']);
        $antiSniping = $this->intField($data, 'default_anti_sniping_minutes', $current['default_anti_sniping_minutes'], 0, 1440);
        $extension = $this->intField($data, 'default_extension_minutes', $current['default_extension_minutes'], 0, 1440);
        $paymentWindow = $this->intField($data, 'payment_window_hours', $current['payment_window_hours'], 1, 720);
        $relistHours = $this->intField($data, 'relist_duration_hours', $current['relist_duration_hours'], 1, 2160);
        $action = $current['expiry_action'];
        if (array_key_exists('expiry_action', $data) && $data['expiry_action'] !== null) {
            $candidate = $data['expiry_action'];
            if (!is_string($candidate) || !in_array($candidate, self::EXPIRY_ACTIONS, true)) {
                throw new \InvalidArgumentException('expiry_action must be one of: ' . implode(', ', self::EXPIRY_ACTIONS));
            }
            $action = $candidate;
        }
        $notifyWinner = $this->boolField($data, 'notify_winner', $current['notify_winner']);
        $notifyOutbid = $this->boolField($data, 'notify_outbid', $current['notify_outbid']);
        $now = $this->stamp($this->now());
        $values = [
            $enabled ? 1 : 0, $antiSniping, $extension, $paymentWindow, $action,
            $relistHours, $notifyWinner ? 1 : 0, $notifyOutbid ? 1 : 0, $now,
        ];
        // Existence first: MySQL rowCount() is 0 when an UPDATE writes
        // identical values, so it cannot distinguish "no row yet" from
        // "saved unchanged" (that misread recursed into insert).
        if ($this->settingsRowExists($scopeRow)) {
            $this->updateSettingsRow($scopeRow, $values);
        } else {
            try {
                Database::table('ext_product_auction_settings')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scopeRow['store_id'],
                    'channel_id' => $scopeRow['channel_id'],
                    'enabled' => $enabled ? 1 : 0,
                    'default_anti_sniping_minutes' => $antiSniping,
                    'default_extension_minutes' => $extension,
                    'payment_window_hours' => $paymentWindow,
                    'expiry_action' => $action,
                    'relist_duration_hours' => $relistHours,
                    'notify_winner' => $notifyWinner ? 1 : 0,
                    'notify_outbid' => $notifyOutbid ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                // A concurrent first save won the unique scope row:
                // apply our values over it exactly once.
                if (!$this->settingsRowExists($scopeRow)) {
                    throw new \RuntimeException('Auction settings could not be saved', 0, $exception);
                }
                $this->updateSettingsRow($scopeRow, $values);
            }
        }
        return $this->settings($scope);
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @phpstan-impure
     */
    private function settingsRowExists(array $scopeRow): bool
    {
        return $this->firstRow(
            'SELECT id FROM ext_product_auction_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        ) !== null;
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param list<mixed> $values
     */
    private function updateSettingsRow(array $scopeRow, array $values): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_product_auction_settings SET enabled = ?, default_anti_sniping_minutes = ?, '
            . 'default_extension_minutes = ?, payment_window_hours = ?, expiry_action = ?, '
            . 'relist_duration_hours = ?, notify_winner = ?, notify_outbid = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Auction settings could not be saved');
        }
        $stmt->execute([...$values, $scopeRow['store_id'], $scopeRow['channel_id']]);
    }

    // ------------------------------------------------------------ admin CRUD

    /**
     * Product picker for the admin editor: active products in scope with
     * their variants. The auction currency is the product currency.
     *
     * @return array{currency: string, items: list<array<string, mixed>>}
     */
    public function adminProducts(CommerceScope $scope, string $query, int $limit = 24): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $query = trim($query);
        if (mb_strlen($query) > 100) {
            throw new \InvalidArgumentException('Search query is too long');
        }
        $limit = max(1, min(50, $limit));
        $like = '%' . $this->escapeLike($query) . '%';
        $rows = Database::select(
            'SELECT v.id AS variant_id, v.sku AS sku, v.price_minor AS price_minor, '
            . 'p.id AS product_id, p.name AS name, p.slug AS slug, p.currency AS currency, '
            . 'COALESCE((SELECT i.on_hand - i.reserved FROM inventory_items i '
            . 'WHERE i.variant_id = v.id AND i.source_id = ? LIMIT 1), 0) AS available '
            . 'FROM product_variants v JOIN products p ON p.id = v.product_id '
            . 'WHERE p.store_id = ? AND p.channel_id = ? AND p.currency = ? AND p.status = ? '
            . 'AND (? = \'\' OR p.name LIKE ? ESCAPE \'~\' OR v.sku LIKE ? ESCAPE \'~\') '
            . 'ORDER BY p.name ASC, v.sku ASC LIMIT ' . $limit,
            ['default', $scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, 'active', $query, $like, $like]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'product_id' => Arr::str($row, 'product_id'),
                'variant_id' => Arr::str($row, 'variant_id'),
                'name' => Arr::str($row, 'name'),
                'slug' => Arr::str($row, 'slug'),
                'sku' => Arr::str($row, 'sku'),
                'price_minor' => Arr::int($row, 'price_minor'),
                'available' => Arr::int($row, 'available'),
                'currency' => Arr::str($row, 'currency', $scope->currency),
            ];
        }
        return ['currency' => $scope->currency, 'items' => $items];
    }

    /**
     * Cursor-paginated admin list (newest first). The cursor is the
     * last row's (created_at, id); next_cursor is null on the last page.
     *
     * @return array{auctions: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function adminAuctions(CommerceScope $scope, ?string $status = null, int $limit = 50, ?string $cursor = null): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $this->settleDue($scope, true);
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
        }
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT ' . self::AUCTION_COLUMNS . ' FROM ext_product_auctions '
            . 'WHERE store_id = ? AND channel_id = ?'
            . ($status === null ? '' : ' AND status = ?');
        $params = [$scopeRow['store_id'], $scopeRow['channel_id']];
        if ($status !== null) {
            $params[] = $status;
        }
        if ($cursor !== null && $cursor !== '') {
            $decoded = base64_decode($cursor, true);
            $parts = is_string($decoded) ? explode('|', $decoded, 2) : [];
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new \InvalidArgumentException('Invalid pagination cursor');
            }
            $sql .= ' AND (created_at < ? OR (created_at = ? AND id < ?))';
            array_push($params, $parts[0], $parts[0], $parts[1]);
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . ($limit + 1);
        $rows = Database::select($sql, $params);
        $nextCursor = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $nextCursor = base64_encode(Arr::str($last, 'created_at') . '|' . Arr::str($last, 'id'));
        }
        $auctions = [];
        foreach ($rows as $row) {
            $auctions[] = $this->presentAdmin($scope, $row);
        }
        return ['auctions' => $auctions, 'next_cursor' => $nextCursor];
    }

    /**
     * Create (no id) or update a draft auction. Live auctions are
     * immutable except cancel/close: changing price rules mid-auction
     * would break bids already placed under them.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveAuction(CommerceScope $scope, array $data, ?int $adminUserId): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $settings = $this->settingsRow($scopeRow);
        $id = isset($data['id']) && is_string($data['id']) && $data['id'] !== '' ? $data['id'] : null;
        $current = $id === null ? null : $this->findAuction($scopeRow, $id);
        if ($id !== null && $current === null) {
            throw new \InvalidArgumentException('auction not found: ' . $id);
        }
        if ($current !== null && Arr::str($current, 'status') !== 'draft') {
            throw new \InvalidArgumentException('Only draft auctions can be edited; cancel or close this auction instead');
        }

        $productId = $this->stringField($data, 'product_id', $current, '', 26);
        $variantId = $this->nullableStringField($data, 'variant_id', $current, 26);
        if ($productId === '') {
            throw new \InvalidArgumentException('product_id is required');
        }
        $product = $this->scopedProduct($scopeRow, $scope->currency, $productId, $variantId);
        // One open auction per variant (or per product when no variant):
        // two live auctions for the same unit could both sell it.
        $this->assertNoOpenAuction($scopeRow, $productId, $variantId, $id);

        $title = $this->stringField($data, 'title', $current, '', 191);
        if ($title === '') {
            $title = mb_substr(Arr::str($product, 'name'), 0, 191);
        }
        $startPrice = $this->moneyField($data, 'start_price_minor', $current, null);
        if ($startPrice === null || $startPrice <= 0) {
            throw new \InvalidArgumentException('start_price_minor must be a positive integer (minor units)');
        }
        $reserve = $this->moneyField($data, 'reserve_price_minor', $current, null, true);
        if ($reserve !== null && $reserve < $startPrice) {
            throw new \InvalidArgumentException('reserve_price_minor must be at least the start price');
        }
        $increment = $this->moneyField($data, 'bid_increment_minor', $current, null);
        if ($increment === null || $increment <= 0) {
            throw new \InvalidArgumentException('bid_increment_minor must be a positive integer (minor units)');
        }
        $startsAt = $this->timeField($data, 'starts_at', $current);
        $endsAt = $this->timeField($data, 'ends_at', $current);
        if ($startsAt === null || $endsAt === null) {
            throw new \InvalidArgumentException('starts_at and ends_at are required');
        }
        if ($endsAt <= $startsAt) {
            throw new \InvalidArgumentException('ends_at must be after starts_at');
        }
        if ($endsAt <= $this->now()) {
            throw new \InvalidArgumentException('ends_at must be in the future');
        }
        $antiSniping = $this->intField($data, 'anti_sniping_minutes', $current === null ? $settings['default_anti_sniping_minutes'] : Arr::int($current, 'anti_sniping_minutes', 5), 0, 1440);
        $extension = $this->intField($data, 'extension_minutes', $current === null ? $settings['default_extension_minutes'] : Arr::int($current, 'extension_minutes', 5), 0, 1440);
        $now = $this->stamp($this->now());

        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_product_auctions SET product_id = ?, variant_id = ?, title = ?, currency = ?, '
                . 'start_price_minor = ?, reserve_price_minor = ?, bid_increment_minor = ?, starts_at = ?, '
                . 'ends_at = ?, original_ends_at = ?, anti_sniping_minutes = ?, extension_minutes = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ? AND status = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Auction could not be saved');
            }
            $stmt->execute([
                $productId, $variantId, $title, $scope->currency, $startPrice, $reserve, $increment,
                $this->stamp($startsAt), $this->stamp($endsAt), $this->stamp($endsAt),
                $antiSniping, $extension, $now,
                $scopeRow['store_id'], $scopeRow['channel_id'], $id, 'draft',
            ]);
            if ($stmt->rowCount() === 0) {
                // MySQL reports 0 for an unchanged-values UPDATE too:
                // only reject when the row really left draft state.
                $still = $this->findAuction($scopeRow, (string) $id);
                if ($still === null || Arr::str($still, 'status') !== 'draft') {
                    throw new \InvalidArgumentException('Only draft auctions can be edited; cancel or close this auction instead');
                }
            }
            $savedId = (string) $id;
        } else {
            $savedId = Ids::new();
            Database::table('ext_product_auctions')->insert([
                'id' => $savedId,
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'product_id' => $productId,
                'variant_id' => $variantId,
                'title' => $title,
                'currency' => $scope->currency,
                'start_price_minor' => $startPrice,
                'reserve_price_minor' => $reserve,
                'bid_increment_minor' => $increment,
                'current_bid_minor' => null,
                'current_bidder_id' => null,
                'bid_count' => 0,
                'status' => 'draft',
                'starts_at' => $this->stamp($startsAt),
                'ends_at' => $this->stamp($endsAt),
                'original_ends_at' => $this->stamp($endsAt),
                'anti_sniping_minutes' => $antiSniping,
                'extension_minutes' => $extension,
                'extension_count' => 0,
                'reserve_met' => 0,
                'settlement_status' => 'none',
                'created_by' => $adminUserId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $saved = $this->findAuction($scopeRow, $savedId);
        if ($saved === null) {
            throw new \RuntimeException('Auction could not be saved');
        }
        return $this->presentAdmin($scope, $saved);
    }

    /** @return array<string, mixed> */
    public function publishAuction(CommerceScope $scope, string $id): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->findAuction($scopeRow, $id);
        if ($row === null) {
            throw new \InvalidArgumentException('auction not found: ' . $id);
        }
        if (Arr::str($row, 'status') !== 'draft') {
            throw new \InvalidArgumentException('Only draft auctions can be published');
        }
        if (!$this->settingsRow($scopeRow)['enabled']) {
            throw new \InvalidArgumentException('Product auctions are disabled in settings');
        }
        $endsAt = $this->parseTime(Arr::str($row, 'ends_at')) ?? 0;
        if ($endsAt <= $this->now()) {
            throw new \InvalidArgumentException('ends_at must be in the future');
        }
        // The product may have been deleted/deactivated since drafting.
        $this->scopedProduct($scopeRow, Arr::str($row, 'currency', $scope->currency), Arr::str($row, 'product_id'), Arr::nullableStr($row, 'variant_id'));
        $this->assertNoOpenAuction($scopeRow, Arr::str($row, 'product_id'), Arr::nullableStr($row, 'variant_id'), $id, true);
        $stmt = Database::connection()->prepare(
            'UPDATE ext_product_auctions SET status = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ? AND status = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Auction could not be published');
        }
        $stmt->execute(['live', $this->stamp($this->now()), $scopeRow['store_id'], $scopeRow['channel_id'], $id, 'draft']);
        if ($stmt->rowCount() === 0) {
            throw new \InvalidArgumentException('Only draft auctions can be published');
        }
        $saved = $this->findAuction($scopeRow, $id) ?? $row;
        return $this->presentAdmin($scope, $saved);
    }

    /** @return array<string, mixed> */
    public function cancelAuction(CommerceScope $scope, string $id, string $reason): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $this->settleDue($scope, true);
        $row = $this->findAuction($scopeRow, $id);
        if ($row === null) {
            throw new \InvalidArgumentException('auction not found: ' . $id);
        }
        $status = Arr::str($row, 'status');
        if (!in_array($status, ['draft', 'live'], true)) {
            throw new \InvalidArgumentException('Only draft or live auctions can be cancelled');
        }
        $reason = mb_substr(trim($reason), 0, 500);
        $now = $this->stamp($this->now());
        Database::transaction(function () use ($scopeRow, $id, $reason, $now): void {
            $locked = $this->lockAuction($scopeRow, $id);
            if ($locked === null || !in_array(Arr::str($locked, 'status'), ['draft', 'live'], true)) {
                throw new \InvalidArgumentException('Only draft or live auctions can be cancelled');
            }
            $stmt = Database::connection()->prepare(
                'UPDATE ext_product_auctions SET status = ?, cancelled_reason = ?, ended_at = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Auction could not be cancelled');
            }
            $stmt->execute(['cancelled', $reason === '' ? null : $reason, $now, $now, $scopeRow['store_id'], $scopeRow['channel_id'], $id]);
            $void = Database::connection()->prepare(
                'UPDATE ext_product_auction_bids SET status = ? WHERE store_id = ? AND channel_id = ? AND auction_id = ? AND status = ?'
            );
            if ($void instanceof \PDOStatement) {
                $void->execute(['void', $scopeRow['store_id'], $scopeRow['channel_id'], $id, 'active']);
            }
        });
        // Tell every distinct bidder the auction was cancelled. The
        // in-app row always lands; email follows the bidder-notification
        // setting (notify_outbid), like outbid mail.
        $title = Arr::str($row, 'title');
        $emailWanted = $this->settingsRow($scopeRow)['notify_outbid'];
        foreach ($this->distinctBidders($scopeRow, $id) as $bidder) {
            $this->notify($scopeRow, $id, $bidder['user_id'], $bidder['email'], 'cancelled',
                ['title' => $title], $emailWanted, $scope->locale);
        }
        $saved = $this->findAuction($scopeRow, $id) ?? $row;
        return $this->presentAdmin($scope, $saved);
    }

    /**
     * Close a live auction now and settle it.
     *
     * @return array<string, mixed>
     */
    public function closeAuction(CommerceScope $scope, string $id): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->findAuction($scopeRow, $id);
        if ($row === null) {
            throw new \InvalidArgumentException('auction not found: ' . $id);
        }
        if (Arr::str($row, 'status') === 'live') {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_product_auctions SET ends_at = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ? AND status = ? AND ends_at > ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $now = $this->stamp($this->now());
                $stmt->execute([$now, $now, $scopeRow['store_id'], $scopeRow['channel_id'], $id, 'live', $now]);
            }
        }
        $this->settleDue($scope, true);
        $saved = $this->findAuction($scopeRow, $id) ?? $row;
        if (Arr::str($saved, 'status') === 'draft') {
            throw new \InvalidArgumentException('Draft auctions cannot be closed; publish or delete them');
        }
        if (Arr::str($saved, 'status') === 'cancelled') {
            throw new \InvalidArgumentException('Cancelled auctions cannot be closed');
        }
        return $this->presentAdmin($scope, $saved);
    }

    /** @return array<string, mixed> */
    public function deleteAuction(CommerceScope $scope, string $id): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->findAuction($scopeRow, $id);
        if ($row === null) {
            throw new \InvalidArgumentException('auction not found: ' . $id);
        }
        if (Arr::str($row, 'status') !== 'draft') {
            throw new \InvalidArgumentException('Only draft auctions can be deleted; cancel live auctions instead');
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? AND id = ? AND status = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Auction could not be deleted');
        }
        $stmt->execute([$scopeRow['store_id'], $scopeRow['channel_id'], $id, 'draft']);
        return ['id' => $id, 'deleted' => $stmt->rowCount() > 0];
    }

    /**
     * Full bid list for the admin (unmasked).
     *
     * @return list<array<string, mixed>>
     */
    public function adminBids(CommerceScope $scope, string $id): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        if ($this->findAuction($scopeRow, $id) === null) {
            throw new \InvalidArgumentException('auction not found: ' . $id);
        }
        $rows = Database::select(
            'SELECT id, user_id, bidder_name, bidder_email, amount_minor, status, created_at '
            . 'FROM ext_product_auction_bids WHERE store_id = ? AND channel_id = ? AND auction_id = ? '
            . 'ORDER BY amount_minor DESC, created_at ASC, id ASC LIMIT 200',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $id]
        );
        $bids = [];
        foreach ($rows as $row) {
            $bids[] = [
                'id' => Arr::str($row, 'id'),
                'user_id' => Arr::int($row, 'user_id'),
                'bidder_name' => Arr::str($row, 'bidder_name'),
                'bidder_email' => Arr::str($row, 'bidder_email'),
                'amount_minor' => Arr::int($row, 'amount_minor'),
                'status' => Arr::str($row, 'status'),
                'created_at' => Arr::nullableStr($row, 'created_at'),
            ];
        }
        return $bids;
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $this->settleDue($scope, true);
        $counts = ['draft' => 0, 'live' => 0, 'ended' => 0, 'cancelled' => 0];
        $rows = Database::select(
            'SELECT status, COUNT(*) AS total FROM ext_product_auctions '
            . 'WHERE store_id = ? AND channel_id = ? GROUP BY status',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        foreach ($rows as $row) {
            $key = Arr::str($row, 'status');
            if (array_key_exists($key, $counts)) {
                $counts[$key] = Arr::int($row, 'total');
            }
        }
        $bids = $this->firstRow(
            'SELECT COUNT(*) AS total FROM ext_product_auction_bids WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        $awaiting = $this->firstRow(
            'SELECT COUNT(*) AS total FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? AND settlement_status = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id'], 'awaiting_payment']
        );
        return [
            'auctions_draft' => $counts['draft'],
            'auctions_live' => $counts['live'],
            'auctions_ended' => $counts['ended'],
            'auctions_cancelled' => $counts['cancelled'],
            'bids' => $bids === null ? 0 : Arr::int($bids, 'total'),
            'awaiting_payment' => $awaiting === null ? 0 : Arr::int($awaiting, 'total'),
            'enabled' => $this->settingsRow($scopeRow)['enabled'],
            'mail_configured' => Mailer::isConfigured(),
        ];
    }

    // -------------------------------------------------------------- public

    /**
     * Live (incl. scheduled) and recently ended auctions for the
     * storefront list / PDP embed. Draft and cancelled never leak.
     *
     * @return list<array<string, mixed>>
     */
    public function publicAuctions(CommerceScope $scope, ?string $productId = null, ?int $viewerUserId = null): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        if (!$this->settingsRow($scopeRow)['enabled']) {
            return [];
        }
        $this->settleDue($scope);
        $sql = 'SELECT ' . self::AUCTION_COLUMNS . ' FROM ext_product_auctions '
            . 'WHERE store_id = ? AND channel_id = ? AND currency = ? AND status IN (?, ?)'
            . ($productId === null || $productId === '' ? '' : ' AND product_id = ?')
            . ' ORDER BY CASE WHEN status = \'live\' THEN 0 ELSE 1 END, ends_at ASC LIMIT 100';
        $params = [$scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, 'live', 'ended'];
        if ($productId !== null && $productId !== '') {
            $params[] = $productId;
        }
        $auctions = [];
        foreach (Database::select($sql, $params) as $row) {
            $auctions[] = $this->presentPublic($scopeRow, $row, $viewerUserId);
        }
        return $auctions;
    }

    /** @return array<string, mixed>|null */
    public function publicAuction(CommerceScope $scope, string $id, ?int $viewerUserId): ?array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        if (!$this->settingsRow($scopeRow)['enabled']) {
            return null;
        }
        $this->settleDue($scope);
        $row = $this->findAuction($scopeRow, $id);
        if ($row === null || !in_array(Arr::str($row, 'status'), ['live', 'ended'], true)) {
            return null;
        }
        if (Arr::str($row, 'currency') !== $scope->currency) {
            return null;
        }
        $presented = $this->presentPublic($scopeRow, $row, $viewerUserId);
        $presented['bids'] = $this->maskedBids($scopeRow, $id, $viewerUserId);
        return $presented;
    }

    // ----------------------------------------------------------------- bid

    /**
     * Place a bid. The whole decision happens under the auction row
     * lock: status/window re-check, minimum re-check against the
     * locked current price, insert, current-price update and the
     * anti-sniping extension are one transaction.
     *
     * @return array<string, mixed>
     */
    public function placeBid(
        CommerceScope $scope,
        string $auctionId,
        int $userId,
        string $bidderName,
        string $bidderEmail,
        mixed $amountMinor,
        string $idempotencyKey
    ): array {
        $scopeRow = ExtensionScope::fromScope($scope);
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Sign-in is required to bid');
        }
        if (!is_int($amountMinor) || $amountMinor <= 0 || $amountMinor > Money::MAX_MINOR) {
            throw new \InvalidArgumentException('amount_minor must be a positive integer (minor units)');
        }
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
            throw new \InvalidArgumentException('A valid Idempotency-Key is required');
        }
        if (!$this->settingsRow($scopeRow)['enabled']) {
            throw new \InvalidArgumentException('Product auctions are disabled');
        }
        $this->settleDue($scope);
        $requestHash = hash('sha256', $userId . '|' . $amountMinor);
        $previousBidder = null;
        $previousAmount = null;
        $extended = false;

        /** @var array<string, mixed> $result */
        $result = Database::transaction(function () use (
            $scopeRow, $scope, $auctionId, $userId, $bidderName, $bidderEmail,
            $amountMinor, $idempotencyKey, $requestHash, &$previousBidder, &$previousAmount, &$extended
        ): array {
            // Idempotent retry first: same key returns the original bid
            // even if the auction has since moved on or ended.
            $existing = $this->firstRow(
                'SELECT id, user_id, amount_minor, request_hash FROM ext_product_auction_bids '
                . 'WHERE auction_id = ? AND idempotency_key = ?',
                [$auctionId, $idempotencyKey]
            );
            if ($existing !== null) {
                if (Arr::str($existing, 'request_hash') !== $requestHash) {
                    throw new \InvalidArgumentException('Idempotency-Key was already used for a different bid');
                }
                $row = $this->lockAuction($scopeRow, $auctionId);
                if ($row === null) {
                    throw new \InvalidArgumentException('auction not found: ' . $auctionId);
                }
                return [
                    'bid_id' => Arr::str($existing, 'id'),
                    'amount_minor' => Arr::int($existing, 'amount_minor'),
                    'replayed' => true,
                    'auction' => $this->presentPublic($scopeRow, $row, $userId),
                ];
            }

            $row = $this->lockAuction($scopeRow, $auctionId);
            if ($row === null || !in_array(Arr::str($row, 'status'), ['live', 'ended', 'cancelled', 'draft'], true)) {
                throw new \InvalidArgumentException('auction not found: ' . $auctionId);
            }
            if (Arr::str($row, 'currency') !== $scope->currency) {
                throw new \InvalidArgumentException('auction not found: ' . $auctionId);
            }
            $now = $this->now();
            if (Arr::str($row, 'status') !== 'live') {
                throw new \InvalidArgumentException('This auction is not accepting bids');
            }
            $startsAt = $this->parseTime(Arr::str($row, 'starts_at')) ?? PHP_INT_MAX;
            $endsAt = $this->parseTime(Arr::str($row, 'ends_at')) ?? 0;
            if ($now < $startsAt) {
                throw new \InvalidArgumentException('This auction has not started yet');
            }
            if ($now >= $endsAt) {
                throw new \InvalidArgumentException('This auction has ended');
            }
            $currentBid = Arr::int($row, 'current_bid_minor', 0);
            $hasBid = $row['current_bid_minor'] !== null;
            $currentBidder = $row['current_bidder_id'] === null ? null : Arr::int($row, 'current_bidder_id');
            if ($hasBid && $currentBidder === $userId) {
                throw new \InvalidArgumentException('You are already the highest bidder');
            }
            $minimum = $hasBid
                ? $currentBid + Arr::int($row, 'bid_increment_minor')
                : Arr::int($row, 'start_price_minor');
            if ($amountMinor < $minimum) {
                throw new \InvalidArgumentException('Bid must be at least ' . $minimum . ' (minor units)');
            }
            // The product may have been deleted/deactivated mid-auction.
            $this->scopedProduct($scopeRow, Arr::str($row, 'currency'), Arr::str($row, 'product_id'), Arr::nullableStr($row, 'variant_id'));

            $bidId = Ids::new();
            $nowStamp = $this->stamp($now);
            try {
                Database::table('ext_product_auction_bids')->insert([
                    'id' => $bidId,
                    'store_id' => $scopeRow['store_id'],
                    'channel_id' => $scopeRow['channel_id'],
                    'auction_id' => $auctionId,
                    'user_id' => $userId,
                    'bidder_name' => mb_substr($bidderName, 0, 191),
                    'bidder_email' => mb_substr($bidderEmail, 0, 191),
                    'amount_minor' => $amountMinor,
                    'status' => 'active',
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'created_at' => $nowStamp,
                ]);
            } catch (\Throwable $exception) {
                // Unique (auction, key) lost a same-key race: replay.
                $winner = $this->firstRow(
                    'SELECT id, amount_minor, request_hash FROM ext_product_auction_bids '
                    . 'WHERE auction_id = ? AND idempotency_key = ?',
                    [$auctionId, $idempotencyKey]
                );
                if ($winner === null) {
                    throw $exception;
                }
                if (Arr::str($winner, 'request_hash') !== $requestHash) {
                    throw new \InvalidArgumentException('Idempotency-Key was already used for a different bid');
                }
                return [
                    'bid_id' => Arr::str($winner, 'id'),
                    'amount_minor' => Arr::int($winner, 'amount_minor'),
                    'replayed' => true,
                    'auction' => $this->presentPublic($scopeRow, $row, $userId),
                ];
            }
            if ($hasBid) {
                $outbid = Database::connection()->prepare(
                    'UPDATE ext_product_auction_bids SET status = ? WHERE auction_id = ? AND status = ? AND id <> ?'
                );
                if ($outbid instanceof \PDOStatement) {
                    $outbid->execute(['outbid', $auctionId, 'active', $bidId]);
                }
                $previousBidder = $currentBidder;
                $previousAmount = $currentBid;
            }
            // Anti-sniping: a bid inside the final window pushes the
            // end out by the extension, capped so an auction cannot
            // be extended forever.
            $newEndsAt = $endsAt;
            $antiSniping = Arr::int($row, 'anti_sniping_minutes');
            $extensionMinutes = Arr::int($row, 'extension_minutes');
            $extensionCount = Arr::int($row, 'extension_count');
            if ($antiSniping > 0 && $extensionMinutes > 0
                && $endsAt - $now <= $antiSniping * 60
                && $extensionCount < self::MAX_EXTENSIONS) {
                $candidate = $now + $extensionMinutes * 60;
                if ($candidate > $newEndsAt) {
                    $newEndsAt = $candidate;
                    $extensionCount++;
                    $extended = true;
                }
            }
            $update = Database::connection()->prepare(
                'UPDATE ext_product_auctions SET current_bid_minor = ?, current_bidder_id = ?, '
                . 'bid_count = bid_count + 1, ends_at = ?, extension_count = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$update instanceof \PDOStatement) {
                throw new \RuntimeException('Bid could not be placed');
            }
            $update->execute([
                $amountMinor, $userId, $this->stamp($newEndsAt), $extensionCount, $nowStamp,
                $scopeRow['store_id'], $scopeRow['channel_id'], $auctionId,
            ]);
            $fresh = $this->findAuction($scopeRow, $auctionId) ?? $row;
            return [
                'bid_id' => $bidId,
                'amount_minor' => $amountMinor,
                'replayed' => false,
                'extended' => $extended,
                'auction' => $this->presentPublic($scopeRow, $fresh, $userId),
            ];
        });

        if ($previousBidder !== null && $previousBidder !== $userId) {
            // notify_outbid gates the EMAIL only (README contract); the
            // in-app notification always lands.
            $auction = $this->findAuction($scopeRow, $auctionId);
            $title = $auction === null ? '' : Arr::str($auction, 'title');
            $email = $this->userEmail($previousBidder);
            $this->notify($scopeRow, $auctionId, $previousBidder, $email, 'outbid',
                [
                    'title' => $title,
                    'amount_minor' => $previousAmount,
                    'currency' => $auction === null ? $scope->currency : Arr::str($auction, 'currency', $scope->currency),
                ],
                $this->settingsRow($scopeRow)['notify_outbid'],
                $scope->locale);
        }
        return $result;
    }

    /**
     * The signed-in shopper's auctions (bidding / won / offered) and
     * in-app notifications.
     *
     * @return array<string, mixed>
     */
    public function mine(CommerceScope $scope, int $userId): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $this->settleDue($scope);
        $rows = Database::select(
            'SELECT ' . self::AUCTION_COLUMNS . ' FROM ext_product_auctions a '
            . 'WHERE a.store_id = ? AND a.channel_id = ? AND ('
            . 'EXISTS (SELECT 1 FROM ext_product_auction_bids b WHERE b.auction_id = a.id AND b.user_id = ?) '
            . 'OR a.winner_user_id = ? OR a.offered_user_id = ?) '
            . 'ORDER BY a.ends_at DESC LIMIT 100',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $userId, $userId, $userId]
        );
        $auctions = [];
        foreach ($rows as $row) {
            $presented = $this->presentPublic($scopeRow, $row, $userId);
            $myBest = $this->firstRow(
                'SELECT MAX(amount_minor) AS best FROM ext_product_auction_bids WHERE auction_id = ? AND user_id = ?',
                [Arr::str($row, 'id'), $userId]
            );
            $presented['my_best_bid_minor'] = $myBest === null || $myBest['best'] === null ? null : Arr::int($myBest, 'best');
            $auctions[] = $presented;
        }
        $notifications = [];
        $noteRows = Database::select(
            'SELECT id, auction_id, kind, title, body, params_json, email_status, read_at, created_at '
            . 'FROM ext_product_auction_notifications '
            . 'WHERE store_id = ? AND channel_id = ? AND user_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT 50',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $userId]
        );
        foreach ($noteRows as $row) {
            // Re-render from structured params in the reader's locale;
            // rows written before params existed keep their stored text.
            /** @var mixed $params */
            $params = json_decode(Arr::str($row, 'params_json'), true);
            $rendered = null;
            if (is_array($params)) {
                $stringParams = [];
                foreach ($params as $key => $value) {
                    if (is_string($key)) {
                        $stringParams[$key] = $value;
                    }
                }
                $rendered = $this->renderNotification(Arr::str($row, 'kind'), $stringParams, $scope->locale);
            }
            $notifications[] = [
                'id' => Arr::str($row, 'id'),
                'auction_id' => Arr::str($row, 'auction_id'),
                'kind' => Arr::str($row, 'kind'),
                'title' => $rendered['title'] ?? Arr::str($row, 'title'),
                'body' => $rendered['body'] ?? Arr::str($row, 'body'),
                'email_status' => Arr::str($row, 'email_status'),
                'read_at' => Arr::nullableStr($row, 'read_at'),
                'created_at' => Arr::nullableStr($row, 'created_at'),
            ];
        }
        return ['auctions' => $auctions, 'notifications' => $notifications];
    }

    /** @return array{updated: int} */
    public function markNotificationsRead(CommerceScope $scope, int $userId): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $stmt = Database::connection()->prepare(
            'UPDATE ext_product_auction_notifications SET read_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND user_id = ? AND read_at IS NULL'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Notifications could not be updated');
        }
        $stmt->execute([$this->stamp($this->now()), $scopeRow['store_id'], $scopeRow['channel_id'], $userId]);
        return ['updated' => $stmt->rowCount()];
    }

    /**
     * The offered next bidder accepts: a core order is created at
     * their bid with a fresh payment deadline. Only the offered user,
     * only before the offer deadline.
     *
     * @return array<string, mixed>
     */
    public function acceptOffer(CommerceScope $scope, string $auctionId, int $userId, string $email): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $this->settleDue($scope);
        $settings = $this->settingsRow($scopeRow);
        // Lock first, decide second: an accept racing offer expiry
        // serializes on the auction row, so exactly one of them wins
        // and no orphan order/reservation survives the loser (a CAS
        // miss rolls the whole transaction, order included, back).
        /** @var array<string, mixed> $accepted */
        $accepted = Database::transaction(function () use ($scope, $scopeRow, $auctionId, $userId, $email, $settings): array {
            $row = $this->lockAuction($scopeRow, $auctionId);
            if ($row === null || Arr::str($row, 'status') !== 'ended') {
                throw new \InvalidArgumentException('auction not found: ' . $auctionId);
            }
            if (Arr::str($row, 'settlement_status') !== 'offered_next'
                || $row['offered_user_id'] === null
                || Arr::int($row, 'offered_user_id') !== $userId) {
                // Retry replay: this user already accepted the offer
                // (the first response was lost) and is now the winner
                // with an order. Return that state instead of a 422 so
                // a network retry cannot strand them. The offer
                // notification distinguishes an accepter from the
                // original winner, who never held an offer.
                if (in_array(Arr::str($row, 'settlement_status'), ['awaiting_payment', 'awaiting_verification', 'paid'], true)
                    && $row['winner_user_id'] !== null
                    && Arr::int($row, 'winner_user_id') === $userId
                    && Arr::nullableStr($row, 'order_id') !== null
                    && $this->wasOffered($auctionId, $userId)) {
                    return $this->presentPublic($scopeRow, $row, $userId);
                }
                throw new \InvalidArgumentException('This offer is not available to you');
            }
            if (!$settings['enabled']) {
                // Disabled pauses settlement: no new order may be
                // created until the merchant re-enables (replay above
                // still returns an already-accepted state).
                throw new \InvalidArgumentException('Product auctions are disabled');
            }
            $deadline = $this->parseTime(Arr::str($row, 'offer_deadline_at')) ?? 0;
            if ($this->now() > $deadline) {
                throw new \InvalidArgumentException('This offer has expired');
            }
            $amount = Arr::int($row, 'offered_amount_minor');
            $order = $this->createWinnerOrder($scope, $scopeRow, $row, $userId, $email, $amount, 'offer');
            $paymentDeadline = $this->now() + $settings['payment_window_hours'] * 3600;
            $updated = $this->casUpdateAuction($scopeRow, $auctionId, [
                'winner_user_id' => $userId,
                'winning_amount_minor' => $amount,
                'settlement_status' => 'awaiting_payment',
                'payment_deadline_at' => $this->stamp($paymentDeadline),
                'order_id' => $order['order_id'],
                'order_number' => $order['order_number'],
                'reservation_id' => $order['reservation_id'],
                'offered_user_id' => null,
                'offered_amount_minor' => null,
                'offer_deadline_at' => null,
            ], $row);
            if (!$updated) {
                throw new \InvalidArgumentException('This offer is not available to you');
            }
            $saved = $this->findAuction($scopeRow, $auctionId) ?? $row;
            return $this->presentPublic($scopeRow, $saved, $userId);
        });
        return $accepted;
    }

    // ----------------------------------------------------------- settlement

    /**
     * Finalize every due auction in scope: live auctions past their
     * end, wins past their payment deadline, offers past theirs.
     * Called lazily from reads/bids/admin actions; each auction is
     * settled under its row lock so concurrent settlers agree.
     *
     * Disabled pauses settlement for customer surfaces: only admin
     * surfaces ($fromAdmin) may settle while disabled, so a shopper
     * opening My Auctions can never trigger win expiry / offer walks
     * the merchant paused.
     *
     * Each transition gets its own ordered, bounded query so a large
     * backlog of one kind (e.g. frozen awaiting_verification wins,
     * which stay "due" until the merchant decides) can never starve
     * the others out of a shared LIMIT.
     */
    public function settleDue(CommerceScope $scope, bool $fromAdmin = false): void
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        if (!$fromAdmin && !$this->settingsRow($scopeRow)['enabled']) {
            return;
        }
        $now = $this->stamp($this->now());
        $base = [$scopeRow['store_id'], $scopeRow['channel_id']];
        $queries = [
            // Live auctions past their end, oldest end first.
            ['SELECT id FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? '
                . 'AND status = ? AND ends_at <= ? ORDER BY ends_at ASC, id ASC LIMIT 100',
                [...$base, 'live', $now]],
            // Wins past the payment deadline (expiry / offer walk).
            ['SELECT id FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? '
                . 'AND status = ? AND settlement_status = ? AND payment_deadline_at IS NOT NULL '
                . 'AND payment_deadline_at <= ? ORDER BY payment_deadline_at ASC, id ASC LIMIT 100',
                [...$base, 'ended', 'awaiting_payment', $now]],
            // On-time proof freeze pickup, even before the deadline.
            ['SELECT id FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? '
                . 'AND status = ? AND settlement_status = ? AND order_id IS NOT NULL AND EXISTS ('
                . 'SELECT 1 FROM payments WHERE payments.order_id = ext_product_auctions.order_id '
                . 'AND payments.proof_uploaded_at IS NOT NULL) '
                . 'ORDER BY payment_deadline_at ASC, id ASC LIMIT 50',
                [...$base, 'ended', 'awaiting_payment']],
            // Frozen wins: touched only to observe merchant capture /
            // proof clearing; own small budget, never blocks the rest.
            ['SELECT id FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? '
                . 'AND status = ? AND settlement_status = ? '
                . 'ORDER BY payment_deadline_at ASC, id ASC LIMIT 50',
                [...$base, 'ended', 'awaiting_verification']],
            // Offers past their deadline (walk to the next bidder).
            ['SELECT id FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? '
                . 'AND status = ? AND settlement_status = ? AND offer_deadline_at IS NOT NULL '
                . 'AND offer_deadline_at <= ? ORDER BY offer_deadline_at ASC, id ASC LIMIT 100',
                [...$base, 'ended', 'offered_next', $now]],
        ];
        $seen = [];
        foreach ($queries as [$sql, $params]) {
            foreach (Database::select($sql, $params) as $row) {
                $id = Arr::str($row, 'id');
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                try {
                    $this->settleOne($scope, $scopeRow, $id);
                } catch (\Throwable) {
                    // One broken auction (deleted product, stock race)
                    // must not take down every read; its state stays
                    // due and the admin status surface shows it.
                    continue;
                }
            }
        }
    }

    /** @param array{store_id: string, channel_id: string} $scopeRow */
    private function settleOne(CommerceScope $scope, array $scopeRow, string $id): void
    {
        $row = $this->findAuction($scopeRow, $id);
        if ($row === null) {
            return;
        }
        $now = $this->now();
        if (Arr::str($row, 'status') === 'live'
            && ($this->parseTime(Arr::str($row, 'ends_at')) ?? PHP_INT_MAX) <= $now) {
            $this->finalizeAuction($scope, $scopeRow, $id);
            return;
        }
        if (Arr::str($row, 'status') !== 'ended') {
            return;
        }
        // Expiry settlement is a locked transaction with a CAS update:
        // N concurrent readers past a deadline serialize on the row,
        // the first applies the transition, the rest re-read the new
        // state under the lock and no-op. Side effects that must not
        // repeat (order cancel, reservation release/commit,
        // notifications) run only after that commit, exactly once.
        /** @var list<array{0: string, 1: string, 2: string}> $effects */
        $effects = [];
        /** @var list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes */
        $notes = [];
        Database::transaction(function () use ($scope, $scopeRow, $id, &$effects, &$notes): void {
            $locked = $this->lockAuction($scopeRow, $id);
            if ($locked === null || Arr::str($locked, 'status') !== 'ended') {
                return;
            }
            $settlement = Arr::str($locked, 'settlement_status');
            if ($settlement === 'awaiting_payment' || $settlement === 'awaiting_verification') {
                $orderId = Arr::nullableStr($locked, 'order_id');
                $orderState = $orderId === null ? null : $this->orderState($orderId);
                if ($orderState !== null && in_array($orderState, ['paid', 'processing', 'completed', 'shipped', 'delivered'], true)) {
                    if ($this->casUpdateAuction($scopeRow, $id, ['settlement_status' => 'paid'], $locked)) {
                        $reservationId = Arr::nullableStr($locked, 'reservation_id');
                        if ($reservationId !== null) {
                            $effects[] = ['commit', $reservationId, (string) $orderId];
                        }
                    }
                    return;
                }
                $deadline = $this->parseTime(Arr::str($locked, 'payment_deadline_at')) ?? PHP_INT_MAX;
                $proofAt = $orderId === null ? null : $this->currentProofAt($orderId);
                if ($settlement === 'awaiting_verification') {
                    if ($proofAt === null) {
                        // Proof cleared outside rejectProof (core admin):
                        // same contract as a rejection — reopen a short
                        // window instead of expiring the win outright.
                        $this->reopenAfterProofRejectionLocked($scope, $scopeRow, $locked, $notes);
                    }
                    // Frozen: expiry never runs while the merchant is
                    // verifying an on-time proof, however long it takes.
                    return;
                }
                if ($proofAt !== null && $proofAt <= $deadline) {
                    // Winner paid on time; the merchant just has not
                    // verified yet. Freeze expiry and tell both sides.
                    if ($this->casUpdateAuction($scopeRow, $id, ['settlement_status' => 'awaiting_verification'], $locked)) {
                        $this->queueProofNotes($scopeRow, $locked, $notes);
                    }
                    return;
                }
                if ($this->now() > $deadline) {
                    $this->expireWinLocked($scope, $scopeRow, $locked, $effects, $notes);
                }
                return;
            }
            if ($settlement === 'offered_next') {
                $deadline = $this->parseTime(Arr::str($locked, 'offer_deadline_at')) ?? PHP_INT_MAX;
                if ($this->now() > $deadline) {
                    $this->expireOfferLocked($scope, $scopeRow, $locked, $effects, $notes);
                }
            }
        });
        foreach ($effects as $effect) {
            try {
                if ($effect[0] === 'cancel_order') {
                    $this->orderAdminService()->transition($effect[1], 'cancelled', 'product-auctions', 'Auction payment deadline passed');
                } elseif ($effect[0] === 'release') {
                    $this->inventoryPort()->release($effect[1], 'auction-payment-expired');
                } elseif ($effect[0] === 'commit') {
                    $this->inventoryPort()->commit($effect[1], $effect[2]);
                }
            } catch (\Throwable) {
                // Already cancelled/released/committed in core; the
                // auction transition itself is committed and stands.
                continue;
            }
        }
        foreach ($notes as $note) {
            $this->notify($scopeRow, $id, $note['user_id'], $note['email'], $note['kind'], $note['params'], $note['email_wanted'], $scope->locale);
        }
    }

    /** @param array{store_id: string, channel_id: string} $scopeRow */
    private function finalizeAuction(CommerceScope $scope, array $scopeRow, string $id): void
    {
        $settings = $this->settingsRow($scopeRow);
        /** @var list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notify */
        $notify = [];
        Database::transaction(function () use ($scope, $scopeRow, $id, $settings, &$notify): void {
            $row = $this->lockAuction($scopeRow, $id);
            if ($row === null || Arr::str($row, 'status') !== 'live') {
                return;
            }
            if (($this->parseTime(Arr::str($row, 'ends_at')) ?? PHP_INT_MAX) > $this->now()) {
                return; // Extended by a racing bid after the due scan.
            }
            $nowStamp = $this->stamp($this->now());
            $title = Arr::str($row, 'title');
            $top = $this->firstRow(
                'SELECT id, user_id, bidder_email, amount_minor FROM ext_product_auction_bids '
                . 'WHERE auction_id = ? AND status = ? ORDER BY amount_minor DESC, created_at ASC, id ASC LIMIT 1',
                [$id, 'active']
            );
            $reserve = $row['reserve_price_minor'] === null ? null : Arr::int($row, 'reserve_price_minor');
            if ($top === null || ($reserve !== null && Arr::int($top, 'amount_minor') < $reserve)) {
                if (!$this->casUpdateAuction($scopeRow, $id, [
                    'status' => 'ended',
                    'ended_at' => $nowStamp,
                    'reserve_met' => 0,
                    'settlement_status' => 'no_sale',
                ], $row)) {
                    return;
                }
                $lost = Database::connection()->prepare(
                    'UPDATE ext_product_auction_bids SET status = ? WHERE auction_id = ? AND status IN (?, ?)'
                );
                if ($lost instanceof \PDOStatement) {
                    $lost->execute(['lost', $id, 'active', 'outbid']);
                }
                if ($top !== null) {
                    $notify[] = [
                        'user_id' => Arr::int($top, 'user_id'),
                        'email' => Arr::str($top, 'bidder_email'),
                        'kind' => 'ended_no_sale',
                        'params' => ['title' => $title],
                        'email_wanted' => $settings['notify_winner'],
                    ];
                }
                return;
            }
            $winnerId = Arr::int($top, 'user_id');
            $amount = Arr::int($top, 'amount_minor');
            $deadline = $this->now() + $settings['payment_window_hours'] * 3600;
            $fields = [
                'status' => 'ended',
                'ended_at' => $nowStamp,
                'winner_user_id' => $winnerId,
                'winner_bid_id' => Arr::str($top, 'id'),
                'winning_amount_minor' => $amount,
                'reserve_met' => 1,
            ];
            try {
                $order = $this->createWinnerOrder($scope, $scopeRow, $row, $winnerId, Arr::str($top, 'bidder_email'), $amount, 'win');
                $fields['settlement_status'] = 'awaiting_payment';
                $fields['payment_deadline_at'] = $this->stamp($deadline);
                $fields['order_id'] = $order['order_id'];
                $fields['order_number'] = $order['order_number'];
                $fields['reservation_id'] = $order['reservation_id'];
                $notify[] = [
                    'user_id' => $winnerId,
                    'email' => Arr::str($top, 'bidder_email'),
                    'kind' => 'won',
                    'params' => [
                        'title' => $title,
                        'amount_minor' => $amount,
                        'currency' => Arr::str($row, 'currency'),
                        'order_number' => $order['order_number'],
                        'deadline' => $this->stamp($deadline),
                    ],
                    'email_wanted' => $settings['notify_winner'],
                ];
            } catch (\Throwable) {
                // Product deleted / out of stock between the last bid
                // and settlement: record the win honestly, create no
                // order, and let the merchant resolve it manually.
                $fields['settlement_status'] = 'failed';
                $notify[] = [
                    'user_id' => $winnerId,
                    'email' => Arr::str($top, 'bidder_email'),
                    'kind' => 'settlement_failed',
                    'params' => ['title' => $title],
                    'email_wanted' => $settings['notify_winner'],
                ];
            }
            if (!$this->casUpdateAuction($scopeRow, $id, $fields, $row)) {
                // Racing settler already finalized; drop our queued
                // notification. The deterministic order key means any
                // order we created is the same one it recorded.
                $notify = [];
                return;
            }
            $won = Database::connection()->prepare(
                'UPDATE ext_product_auction_bids SET status = ? WHERE id = ?'
            );
            if ($won instanceof \PDOStatement) {
                $won->execute(['won', Arr::str($top, 'id')]);
            }
            $lost = Database::connection()->prepare(
                'UPDATE ext_product_auction_bids SET status = ? WHERE auction_id = ? AND status = ?'
            );
            if ($lost instanceof \PDOStatement) {
                $lost->execute(['lost', $id, 'outbid']);
            }
        });
        foreach ($notify as $note) {
            $this->notify($scopeRow, $id, $note['user_id'], $note['email'], $note['kind'], $note['params'], $note['email_wanted'], $scope->locale);
        }
    }

    /**
     * Merchant rejects the winner's bank-transfer proof (wrong amount,
     * unreadable receipt, ...): the current proof is cleared from the
     * core payment (proof history rows stay for audit) and the win
     * reopens for a short resubmission window — the smaller of the
     * configured payment window and PROOF_REJECT_WINDOW_HOURS, at
     * least one hour. If that window also lapses without an on-time
     * proof, the normal expiry action applies. The winner is notified.
     *
     * @return array<string, mixed>
     */
    public function rejectProof(CommerceScope $scope, string $auctionId): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $this->settleDue($scope, true);
        /** @var list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes */
        $notes = [];
        Database::transaction(function () use ($scope, $scopeRow, $auctionId, &$notes): void {
            $locked = $this->lockAuction($scopeRow, $auctionId);
            if ($locked === null || Arr::str($locked, 'status') !== 'ended') {
                throw new \InvalidArgumentException('auction not found: ' . $auctionId);
            }
            $settlement = Arr::str($locked, 'settlement_status');
            $orderId = Arr::nullableStr($locked, 'order_id');
            if (!in_array($settlement, ['awaiting_payment', 'awaiting_verification'], true)
                || $orderId === null
                || $this->currentProofAt($orderId) === null) {
                throw new \InvalidArgumentException('There is no submitted payment proof to reject');
            }
            $clear = Database::connection()->prepare(
                'UPDATE payments SET proof_reference = NULL, proof_url = NULL, proof_uploaded_at = NULL WHERE order_id = ?'
            );
            if (!$clear instanceof \PDOStatement) {
                throw new \RuntimeException('Payment proof could not be cleared');
            }
            $clear->execute([$orderId]);
            $this->reopenAfterProofRejectionLocked($scope, $scopeRow, $locked, $notes);
        });
        foreach ($notes as $note) {
            $this->notify($scopeRow, $auctionId, $note['user_id'], $note['email'], $note['kind'], $note['params'], $note['email_wanted'], $scope->locale);
        }
        $saved = $this->findAuction($scopeRow, $auctionId);
        if ($saved === null) {
            throw new \RuntimeException('Auction could not be loaded');
        }
        return $this->presentAdmin($scope, $saved);
    }

    /**
     * When the order's current bank-transfer proof was submitted, or
     * null when none is on file. `payments.proof_uploaded_at` is the
     * live proof (cleared on rejection); historical payment_proofs
     * rows deliberately do not count, so a rejected proof can never
     * freeze expiry again.
     */
    private function currentProofAt(string $orderId): ?int
    {
        $row = $this->firstRow(
            'SELECT proof_reference, proof_uploaded_at FROM payments WHERE order_id = ? LIMIT 1',
            [$orderId]
        );
        if ($row === null || Arr::str($row, 'proof_reference') === '') {
            return null;
        }
        $uploadedAt = Arr::nullableStr($row, 'proof_uploaded_at');
        return $uploadedAt === null ? null : $this->parseTime($uploadedAt);
    }

    private function wasOffered(string $auctionId, int $userId): bool
    {
        $row = $this->firstRow(
            'SELECT id FROM ext_product_auction_notifications WHERE auction_id = ? AND user_id = ? AND kind = ? LIMIT 1',
            [$auctionId, $userId, 'offer']
        );
        return $row !== null;
    }

    /**
     * Queue the freeze notifications: the winner hears their proof is
     * being verified (expiry frozen), and merchant staff (admin/owner
     * users) hear a proof needs verification. Runs after commit via
     * settleOne's $notes, exactly once per freeze transition.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row Locked auction row.
     * @param list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes
     */
    private function queueProofNotes(array $scopeRow, array $row, array &$notes): void
    {
        $params = [
            'title' => Arr::str($row, 'title'),
            'amount_minor' => $row['winning_amount_minor'] === null ? 0 : Arr::int($row, 'winning_amount_minor'),
            'currency' => Arr::str($row, 'currency'),
            'order_number' => Arr::str($row, 'order_number'),
        ];
        if ($row['winner_user_id'] !== null) {
            $winnerId = Arr::int($row, 'winner_user_id');
            $notes[] = [
                'user_id' => $winnerId,
                'email' => $this->userEmail($winnerId),
                'kind' => 'proof_pending',
                'params' => $params,
                'email_wanted' => $this->settingsRow($scopeRow)['notify_winner'],
            ];
        }
        foreach ($this->merchantUsers($scopeRow) as $merchant) {
            $notes[] = [
                'user_id' => $merchant['id'],
                'email' => $merchant['email'],
                'kind' => 'proof_submitted',
                'params' => $params,
                'email_wanted' => true,
            ];
        }
    }

    /**
     * Reopen a win after its proof was rejected: back to
     * awaiting_payment with a short fresh deadline, winner notified.
     * Row locked by the caller.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row Locked auction row.
     * @param list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes
     */
    private function reopenAfterProofRejectionLocked(CommerceScope $scope, array $scopeRow, array $row, array &$notes): void
    {
        $settings = $this->settingsRow($scopeRow);
        $windowHours = max(1, min($settings['payment_window_hours'], self::PROOF_REJECT_WINDOW_HOURS));
        $deadline = $this->now() + $windowHours * 3600;
        $updated = $this->casUpdateAuction($scopeRow, Arr::str($row, 'id'), [
            'settlement_status' => 'awaiting_payment',
            'payment_deadline_at' => $this->stamp($deadline),
        ], $row);
        if (!$updated || $row['winner_user_id'] === null) {
            return;
        }
        $winnerId = Arr::int($row, 'winner_user_id');
        $notes[] = [
            'user_id' => $winnerId,
            'email' => $this->userEmail($winnerId),
            'kind' => 'proof_rejected',
            'params' => [
                'title' => Arr::str($row, 'title'),
                'amount_minor' => $row['winning_amount_minor'] === null ? 0 : Arr::int($row, 'winning_amount_minor'),
                'currency' => Arr::str($row, 'currency'),
                'order_number' => Arr::str($row, 'order_number'),
                'deadline' => $this->stamp($deadline),
            ],
            'email_wanted' => $settings['notify_winner'],
        ];
    }

    /**
     * Merchant staff who should hear about a proof awaiting
     * verification (in-app row + email when the mailer is configured).
     * Scoped: a staff user whose auth scope claims (tenant/seller/site
     * ids) name other stores is not notified about this store's proof;
     * users with no claims are unrestricted, matching AuthScopeClaims.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return list<array{id: int, email: string}>
     */
    private function merchantUsers(array $scopeRow): array
    {
        $rows = Database::select(
            "SELECT id, email, tenant_ids, seller_ids, site_ids FROM users "
            . "WHERE role IN ('admin', 'owner') ORDER BY id ASC LIMIT 200"
        );
        $users = [];
        foreach ($rows as $row) {
            $claims = \App\Support\AuthScopeClaims::fromUser($row);
            $scopedIds = array_merge(
                $claims['tenant_ids'] ?? [],
                $claims['seller_ids'] ?? [],
                $claims['site_ids'] ?? []
            );
            if ($scopedIds !== [] && !in_array($scopeRow['store_id'], $scopedIds, true)) {
                continue;
            }
            $users[] = ['id' => Arr::int($row, 'id'), 'email' => Arr::str($row, 'email')];
            if (count($users) >= 20) {
                break;
            }
        }
        return $users;
    }

    /**
     * Winner did not pay in time (called with the auction row locked
     * inside settleOne's transaction): queue the unpaid order cancel
     * + reservation release as post-commit effects, notify the winner
     * their win expired, then apply the merchant's expiry action.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row Locked auction row.
     * @param list<array{0: string, 1: string, 2: string}> $effects
     * @param list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes
     */
    private function expireWinLocked(CommerceScope $scope, array $scopeRow, array $row, array &$effects, array &$notes): void
    {
        $orderId = Arr::nullableStr($row, 'order_id');
        if ($orderId !== null) {
            $effects[] = ['cancel_order', $orderId, ''];
        }
        $reservationId = Arr::nullableStr($row, 'reservation_id');
        if ($reservationId !== null) {
            $effects[] = ['release', $reservationId, ''];
        }
        $excluded = [];
        if ($row['winner_user_id'] !== null) {
            $winnerId = Arr::int($row, 'winner_user_id');
            $excluded[] = $winnerId;
            $notes[] = [
                'user_id' => $winnerId,
                'email' => $this->userEmail($winnerId),
                'kind' => 'win_expired',
                'params' => [
                    'title' => Arr::str($row, 'title'),
                    'amount_minor' => $row['winning_amount_minor'] === null ? 0 : Arr::int($row, 'winning_amount_minor'),
                    'currency' => Arr::str($row, 'currency'),
                    'order_number' => Arr::str($row, 'order_number'),
                ],
                'email_wanted' => $this->settingsRow($scopeRow)['notify_winner'],
            ];
        }
        $this->applyExpiryActionLocked($scope, $scopeRow, $row, $excluded, $notes);
    }

    /**
     * Offered bidder let the offer lapse (row locked, see above):
     * notify them, then apply the expiry action again, excluding
     * everyone already offered (from notification history) and the
     * original winner.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row Locked auction row.
     * @param list<array{0: string, 1: string, 2: string}> $effects
     * @param list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes
     */
    private function expireOfferLocked(CommerceScope $scope, array $scopeRow, array $row, array &$effects, array &$notes): void
    {
        $id = Arr::str($row, 'id');
        $excluded = [];
        if ($row['winner_user_id'] !== null) {
            $excluded[] = Arr::int($row, 'winner_user_id');
        }
        $offered = Database::select(
            'SELECT DISTINCT user_id FROM ext_product_auction_notifications WHERE auction_id = ? AND kind = ?',
            [$id, 'offer']
        );
        foreach ($offered as $note) {
            $excluded[] = Arr::int($note, 'user_id');
        }
        if ($row['offered_user_id'] !== null) {
            $offeredId = Arr::int($row, 'offered_user_id');
            $excluded[] = $offeredId;
            $notes[] = [
                'user_id' => $offeredId,
                'email' => $this->userEmail($offeredId),
                'kind' => 'offer_expired',
                'params' => [
                    'title' => Arr::str($row, 'title'),
                    'amount_minor' => $row['offered_amount_minor'] === null ? 0 : Arr::int($row, 'offered_amount_minor'),
                    'currency' => Arr::str($row, 'currency'),
                ],
                'email_wanted' => $this->settingsRow($scopeRow)['notify_winner'],
            ];
        }
        $this->applyExpiryActionLocked($scope, $scopeRow, $row, array_values(array_unique($excluded)), $notes);
    }

    /**
     * Apply offer_next / relist / none with a CAS update against the
     * locked row's settlement state. Runs inside settleOne's
     * transaction; notifications are queued for after commit, so a
     * concurrent settler can never duplicate an offer or overwrite a
     * relist with `expired`.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row Locked auction row.
     * @param list<int> $excludedUserIds
     * @param list<array{user_id: int, email: string, kind: string, params: array<string, mixed>, email_wanted: bool}> $notes
     */
    private function applyExpiryActionLocked(CommerceScope $scope, array $scopeRow, array $row, array $excludedUserIds, array &$notes): void
    {
        $id = Arr::str($row, 'id');
        $settings = $this->settingsRow($scopeRow);
        $title = Arr::str($row, 'title');
        if ($settings['expiry_action'] === 'offer_next') {
            $next = $this->nextBidder($id, $excludedUserIds);
            if ($next !== null) {
                $deadline = $this->now() + $settings['payment_window_hours'] * 3600;
                $updated = $this->casUpdateAuction($scopeRow, $id, [
                    'settlement_status' => 'offered_next',
                    'offered_user_id' => $next['user_id'],
                    'offered_amount_minor' => $next['amount_minor'],
                    'offer_deadline_at' => $this->stamp($deadline),
                    'payment_deadline_at' => null,
                    'order_id' => null,
                    'order_number' => null,
                    'reservation_id' => null,
                ], $row);
                if ($updated) {
                    $notes[] = [
                        'user_id' => $next['user_id'],
                        'email' => $next['email'],
                        'kind' => 'offer',
                        'params' => [
                            'title' => $title,
                            'amount_minor' => $next['amount_minor'],
                            'currency' => Arr::str($row, 'currency'),
                            'deadline' => $this->stamp($deadline),
                        ],
                        'email_wanted' => $settings['notify_winner'],
                    ];
                }
                return;
            }
            // Nobody left to offer to: fall through to no-sale.
            $this->casUpdateAuction($scopeRow, $id, [
                'settlement_status' => 'expired',
                'offered_user_id' => null,
                'offered_amount_minor' => null,
                'offer_deadline_at' => null,
                'payment_deadline_at' => null,
                'order_id' => null,
                'order_number' => null,
                'reservation_id' => null,
            ], $row);
            return;
        }
        if ($settings['expiry_action'] === 'relist') {
            // A fresh open auction for the same unit may already exist
            // (created after this one ended); never run two at once.
            try {
                $this->assertNoOpenAuction($scopeRow, Arr::str($row, 'product_id'), Arr::nullableStr($row, 'variant_id'), $id, true);
            } catch (\InvalidArgumentException) {
                $this->casUpdateAuction($scopeRow, $id, [
                    'settlement_status' => 'expired',
                    'payment_deadline_at' => null,
                    'order_id' => null,
                    'order_number' => null,
                    'reservation_id' => null,
                ], $row);
                return;
            }
            $relistedId = $this->relist($scopeRow, $row, $settings['relist_duration_hours']);
            $updated = $this->casUpdateAuction($scopeRow, $id, [
                'settlement_status' => 'relisted',
                'relisted_auction_id' => $relistedId,
                'offered_user_id' => null,
                'offered_amount_minor' => null,
                'offer_deadline_at' => null,
                'payment_deadline_at' => null,
                'order_id' => null,
                'order_number' => null,
                'reservation_id' => null,
            ], $row);
            if (!$updated) {
                // CAS lost despite the lock (defense in depth): remove
                // the just-created relist so it cannot sell the unit.
                $delete = Database::connection()->prepare(
                    'DELETE FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? AND id = ? AND status = ? AND bid_count = 0'
                );
                if ($delete instanceof \PDOStatement) {
                    $delete->execute([$scopeRow['store_id'], $scopeRow['channel_id'], $relistedId, 'live']);
                }
            }
            return;
        }
        $this->casUpdateAuction($scopeRow, $id, [
            'settlement_status' => 'expired',
            'offered_user_id' => null,
            'offered_amount_minor' => null,
            'offer_deadline_at' => null,
            'payment_deadline_at' => null,
            'order_id' => null,
            'order_number' => null,
            'reservation_id' => null,
        ], $row);
    }

    /**
     * Highest bid from a user who has not already had their chance.
     *
     * @param list<int> $excludedUserIds
     * @return array{user_id: int, email: string, amount_minor: int}|null
     */
    private function nextBidder(string $auctionId, array $excludedUserIds): ?array
    {
        $rows = Database::select(
            'SELECT user_id, bidder_email, amount_minor FROM ext_product_auction_bids '
            . 'WHERE auction_id = ? AND status IN (?, ?) '
            . 'ORDER BY amount_minor DESC, created_at ASC, id ASC LIMIT 50',
            [$auctionId, 'lost', 'outbid']
        );
        foreach ($rows as $row) {
            $userId = Arr::int($row, 'user_id');
            if (in_array($userId, $excludedUserIds, true)) {
                continue;
            }
            return [
                'user_id' => $userId,
                'email' => Arr::str($row, 'bidder_email'),
                'amount_minor' => Arr::int($row, 'amount_minor'),
            ];
        }
        return null;
    }

    /**
     * Fresh live auction for the same product/variant and price rules.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row
     */
    private function relist(array $scopeRow, array $row, int $durationHours): string
    {
        $now = $this->now();
        $id = Ids::new();
        Database::table('ext_product_auctions')->insert([
            'id' => $id,
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'product_id' => Arr::str($row, 'product_id'),
            'variant_id' => Arr::nullableStr($row, 'variant_id'),
            'title' => Arr::str($row, 'title'),
            'currency' => Arr::str($row, 'currency'),
            'start_price_minor' => Arr::int($row, 'start_price_minor'),
            'reserve_price_minor' => $row['reserve_price_minor'] === null ? null : Arr::int($row, 'reserve_price_minor'),
            'bid_increment_minor' => Arr::int($row, 'bid_increment_minor'),
            'current_bid_minor' => null,
            'current_bidder_id' => null,
            'bid_count' => 0,
            'status' => 'live',
            'starts_at' => $this->stamp($now),
            'ends_at' => $this->stamp($now + $durationHours * 3600),
            'original_ends_at' => $this->stamp($now + $durationHours * 3600),
            'anti_sniping_minutes' => Arr::int($row, 'anti_sniping_minutes'),
            'extension_minutes' => Arr::int($row, 'extension_minutes'),
            'extension_count' => 0,
            'reserve_met' => 0,
            'settlement_status' => 'none',
            'created_by' => $row['created_by'] === null ? null : Arr::int($row, 'created_by'),
            'created_at' => $this->stamp($now),
            'updated_at' => $this->stamp($now),
        ]);
        return $id;
    }

    /**
     * Create the winner's core order at the winning price: reserve +
     * commit one unit through the inventory port, order + line +
     * pending payment through the order port, then
     * pending -> awaiting_payment so the normal payment path applies.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row
     * The unit stays RESERVED (not committed) until the winner pays:
     * commit on payment, release on expiry — so an unpaid win offered
     * to the next bidder never double-decrements stock.
     *
     * @return array{order_id: string, order_number: string, reservation_id: string|null}
     */
    private function createWinnerOrder(
        CommerceScope $scope,
        array $scopeRow,
        array $row,
        int $userId,
        string $email,
        int $amountMinor,
        string $kind
    ): array {
        $currency = Arr::str($row, 'currency', $scope->currency);
        $product = $this->scopedProduct($scopeRow, $currency, Arr::str($row, 'product_id'), Arr::nullableStr($row, 'variant_id'));
        $variantId = Arr::str($product, 'variant_id');
        $auctionId = Arr::str($row, 'id');
        // Deterministic keys: a retried settlement reuses the order
        // instead of creating a second one for the same win/offer.
        $orderKey = 'auc:' . substr(hash('sha256', $auctionId . '|' . $kind . '|' . $userId . '|' . $amountMinor), 0, 48);
        $orders = $this->orderPort();
        $existing = $orders->byIdempotency($orderKey);
        if ($existing !== null) {
            $held = $this->firstRow(
                'SELECT id FROM reservations WHERE idempotency_key = ?',
                [$orderKey . ':inv']
            );
            return [
                'order_id' => Arr::str($existing, 'id'),
                'order_number' => Arr::str($existing, 'number'),
                'reservation_id' => $held === null ? null : Arr::str($held, 'id'),
            ];
        }
        $inventory = $this->inventoryPort();
        $orderId = Ids::new();
        $orderNumber = Ids::orderNumber();
        $now = $this->stamp($this->now());
        $scopeMeta = $scope->metadata();
        $reservation = null;
        try {
            Database::transaction(function () use (
                $inventory, $orders, $variantId, $auctionId, $orderKey, $scopeMeta,
                $orderId, $orderNumber, $userId, $email, $currency, $scopeRow, $scope,
                $amountMinor, $product, $now, &$reservation
            ): void {
                $reservation = $inventory->reserve($variantId, 1, $auctionId, 'default', $orderKey . ':inv', $scopeMeta);
                $orders->create([
                    'id' => $orderId,
                    'number' => $orderNumber,
                    'customer_id' => (string) $userId,
                    'guest_email' => $email === '' ? null : $email,
                    'guest_access_token' => null,
                    'currency' => $currency,
                    'store_id' => $scopeRow['store_id'],
                    'channel_id' => $scopeRow['channel_id'],
                    'tenant_id' => $scope->tenantId,
                    'seller_id' => $scope->sellerId,
                    'site_id' => $scope->siteId,
                    'pickup_point_code' => null,
                    'minor_unit' => Currency::minorUnit($currency),
                    'tax_inclusive' => 0,
                    'tax_evidence_json' => '{}',
                    'promotion_evidence_json' => json_encode([[
                        'type' => 'product_auction',
                        'auction_id' => $auctionId,
                        'winning_amount_minor' => $amountMinor,
                    ]], JSON_THROW_ON_ERROR),
                    'promotion_rule_json' => null,
                    'subtotal_minor' => $amountMinor,
                    'discount_minor' => 0,
                    'shipping_minor' => 0,
                    'tax_minor' => 0,
                    'grand_total_minor' => $amountMinor,
                    'state' => 'pending',
                    'idempotency_key' => $orderKey,
                    'created_at' => $now,
                ]);
                $orders->addLine([
                    'id' => Ids::new(),
                    'order_id' => $orderId,
                    'variant_id' => $variantId,
                    'sku' => Arr::str($product, 'sku'),
                    'name' => Arr::str($product, 'name'),
                    'qty' => 1,
                    'unit_price_minor' => $amountMinor,
                    'product_type' => Arr::str($product, 'type', 'simple'),
                    'components_json' => '[]',
                    'vendor_id' => null,
                    'vendor_commission_minor' => null,
                    'is_preorder' => 0,
                ]);
                $orders->payment([
                    'id' => Ids::new(),
                    'order_id' => $orderId,
                    // bank_transfer is the core payment path a customer
                    // can actually complete for an existing order
                    // (proof upload in account order detail, merchant
                    // verifies/captures in admin). There is no core
                    // gateway checkout session for a pre-created order.
                    'provider' => 'bank_transfer',
                    'amount_minor' => $amountMinor,
                    'currency' => $currency,
                    'minor_unit' => Currency::minorUnit($currency),
                    'state' => 'pending',
                    'provider_ref' => $auctionId,
                    'idempotency_key' => $orderKey . ':pay',
                ]);
                $this->orderAdminService()->transition($orderId, 'awaiting_payment', 'product-auctions', 'Auction won');
            });
        } catch (\Throwable $exception) {
            if (is_array($reservation)) {
                try {
                    $inventory->release(Arr::requiredStr(Arr::row($reservation), 'id'), 'auction-order-failed');
                } catch (\Throwable) {
                    // Best effort: a committed reservation ignores release.
                }
            }
            throw $exception;
        }
        \Siro\Core\Event::emit('order.placed', [
            'order_id' => $orderId,
            'cart_id' => null,
            'customer_id' => (string) $userId,
            'total_minor' => $amountMinor,
        ]);
        return [
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'reservation_id' => is_array($reservation) ? Arr::requiredStr(Arr::row($reservation), 'id') : null,
        ];
    }

    // ------------------------------------------------------------ presenting

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentPublic(array $scopeRow, array $row, ?int $viewerUserId): array
    {
        $now = $this->now();
        $startsAt = $this->parseTime(Arr::str($row, 'starts_at')) ?? 0;
        $endsAt = $this->parseTime(Arr::str($row, 'ends_at')) ?? 0;
        $status = Arr::str($row, 'status');
        $phase = $status;
        if ($status === 'live') {
            $phase = $now < $startsAt ? 'scheduled' : 'live';
        }
        $currentBid = $row['current_bid_minor'] === null ? null : Arr::int($row, 'current_bid_minor');
        $reserve = $row['reserve_price_minor'] === null ? null : Arr::int($row, 'reserve_price_minor');
        $product = $this->productSummary($scopeRow, Arr::str($row, 'product_id'), Arr::nullableStr($row, 'variant_id'));
        $isWinner = $viewerUserId !== null && $row['winner_user_id'] !== null
            && Arr::int($row, 'winner_user_id') === $viewerUserId;
        $isOffered = $viewerUserId !== null && $row['offered_user_id'] !== null
            && Arr::int($row, 'offered_user_id') === $viewerUserId;
        return [
            'id' => Arr::str($row, 'id'),
            'product_id' => Arr::str($row, 'product_id'),
            'variant_id' => Arr::nullableStr($row, 'variant_id'),
            'product_name' => $product['name'],
            'product_slug' => $product['slug'],
            'sku' => $product['sku'],
            'title' => Arr::str($row, 'title'),
            'currency' => Arr::str($row, 'currency'),
            'status' => $status,
            'phase' => $phase,
            'start_price_minor' => Arr::int($row, 'start_price_minor'),
            'has_reserve' => $reserve !== null,
            'reserve_met' => $reserve === null
                ? $currentBid !== null
                : ($currentBid !== null && $currentBid >= $reserve),
            'bid_increment_minor' => Arr::int($row, 'bid_increment_minor'),
            'current_bid_minor' => $currentBid,
            'minimum_next_bid_minor' => $currentBid === null
                ? Arr::int($row, 'start_price_minor')
                : $currentBid + Arr::int($row, 'bid_increment_minor'),
            'bid_count' => Arr::int($row, 'bid_count'),
            'starts_at' => Arr::str($row, 'starts_at'),
            'ends_at' => Arr::str($row, 'ends_at'),
            'extended' => Arr::int($row, 'extension_count') > 0,
            'server_now' => $this->stamp($now),
            'settlement_status' => Arr::str($row, 'settlement_status'),
            'is_highest_bidder' => $viewerUserId !== null && $row['current_bidder_id'] !== null
                && Arr::int($row, 'current_bidder_id') === $viewerUserId,
            'is_winner' => $isWinner,
            'is_offered' => $isOffered,
            'offered_amount_minor' => $isOffered ? Arr::int($row, 'offered_amount_minor') : null,
            'offer_deadline_at' => $isOffered ? Arr::nullableStr($row, 'offer_deadline_at') : null,
            // Order details only for the winner who must pay it: the
            // storefront pay CTA deep-links to the core account order.
            'order_id' => $isWinner ? Arr::nullableStr($row, 'order_id') : null,
            'order_number' => $isWinner ? Arr::nullableStr($row, 'order_number') : null,
            'payment_deadline_at' => $isWinner ? Arr::nullableStr($row, 'payment_deadline_at') : null,
            'winning_amount_minor' => $status === 'ended' && $row['winning_amount_minor'] !== null
                ? Arr::int($row, 'winning_amount_minor') : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentAdmin(CommerceScope $scope, array $row): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $presented = $this->presentPublic($scopeRow, $row, null);
        return array_merge($presented, [
            'reserve_price_minor' => $row['reserve_price_minor'] === null ? null : Arr::int($row, 'reserve_price_minor'),
            'current_bidder_id' => $row['current_bidder_id'] === null ? null : Arr::int($row, 'current_bidder_id'),
            'anti_sniping_minutes' => Arr::int($row, 'anti_sniping_minutes'),
            'extension_minutes' => Arr::int($row, 'extension_minutes'),
            'extension_count' => Arr::int($row, 'extension_count'),
            'original_ends_at' => Arr::str($row, 'original_ends_at'),
            'winner_user_id' => $row['winner_user_id'] === null ? null : Arr::int($row, 'winner_user_id'),
            'order_id' => Arr::nullableStr($row, 'order_id'),
            'order_number' => Arr::nullableStr($row, 'order_number'),
            'payment_deadline_at' => Arr::nullableStr($row, 'payment_deadline_at'),
            'offered_user_id' => $row['offered_user_id'] === null ? null : Arr::int($row, 'offered_user_id'),
            'offered_amount_minor' => $row['offered_amount_minor'] === null ? null : Arr::int($row, 'offered_amount_minor'),
            'offer_deadline_at' => Arr::nullableStr($row, 'offer_deadline_at'),
            'relisted_auction_id' => Arr::nullableStr($row, 'relisted_auction_id'),
            'cancelled_reason' => Arr::nullableStr($row, 'cancelled_reason'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ]);
    }

    /**
     * Bid history with partially masked bidder identity. The viewer
     * sees their own bids marked, never another bidder's email/id.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return list<array<string, mixed>>
     */
    private function maskedBids(array $scopeRow, string $auctionId, ?int $viewerUserId): array
    {
        $rows = Database::select(
            'SELECT user_id, bidder_name, amount_minor, status, created_at '
            . 'FROM ext_product_auction_bids WHERE store_id = ? AND channel_id = ? AND auction_id = ? '
            . 'ORDER BY amount_minor DESC, created_at ASC, id ASC LIMIT ' . self::MAX_BID_HISTORY,
            [$scopeRow['store_id'], $scopeRow['channel_id'], $auctionId]
        );
        $bids = [];
        foreach ($rows as $row) {
            $bids[] = [
                'bidder' => self::maskName(Arr::str($row, 'bidder_name')),
                'amount_minor' => Arr::int($row, 'amount_minor'),
                'status' => Arr::str($row, 'status'),
                'is_mine' => $viewerUserId !== null && Arr::int($row, 'user_id') === $viewerUserId,
                'created_at' => Arr::nullableStr($row, 'created_at'),
            ];
        }
        return $bids;
    }

    /** "An Nguyen" -> "A*** N***"; empty/short names stay opaque. */
    public static function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '***';
        }
        $parts = preg_split('/\s+/u', $name) ?: [];
        $masked = [];
        foreach ($parts as $part) {
            $masked[] = mb_substr($part, 0, 1) . '***';
        }
        return implode(' ', $masked);
    }

    // --------------------------------------------------------------- helpers

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>|null
     */
    private function findAuction(array $scopeRow, string $id): ?array
    {
        if ($id === '' || mb_strlen($id) > 26) {
            return null;
        }
        return $this->firstRow(
            'SELECT ' . self::AUCTION_COLUMNS . ' FROM ext_product_auctions '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $id]
        );
    }

    /**
     * Lock the auction row for the current transaction. MySQL takes a
     * real row lock; SQLite serializes writers at the database level,
     * so the plain read inside the transaction is already exclusive
     * once the first write lands — the lock read keeps both drivers
     * on the same code path.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>|null
     */
    private function lockAuction(array $scopeRow, string $id): ?array
    {
        $driver = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $suffix = is_string($driver) && strtolower($driver) === 'mysql' ? ' FOR UPDATE' : '';
        return $this->firstRow(
            'SELECT ' . self::AUCTION_COLUMNS . ' FROM ext_product_auctions '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?' . $suffix,
            [$scopeRow['store_id'], $scopeRow['channel_id'], $id]
        );
    }

    /**
     * Compare-and-swap update: applies only while the row still holds
     * the settlement state observed under the lock (status +
     * settlement_status + winner/offered identity + deadlines).
     * Returns false when a racing transition already moved the row,
     * so callers skip their side effects instead of duplicating them.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $expected Locked row snapshot.
     */
    private function casUpdateAuction(array $scopeRow, string $id, array $fields, array $expected): bool
    {
        $fields['updated_at'] = $this->stamp($this->now());
        $sets = [];
        $params = [];
        foreach ($fields as $column => $value) {
            $sets[] = $column . ' = ?';
            $params[] = $value;
        }
        $conditions = ['store_id = ?', 'channel_id = ?', 'id = ?', 'status = ?', 'settlement_status = ?'];
        $params[] = $scopeRow['store_id'];
        $params[] = $scopeRow['channel_id'];
        $params[] = $id;
        $params[] = Arr::str($expected, 'status');
        $params[] = Arr::str($expected, 'settlement_status');
        foreach (['winner_user_id', 'offered_user_id', 'payment_deadline_at', 'offer_deadline_at'] as $column) {
            if (($expected[$column] ?? null) === null) {
                $conditions[] = $column . ' IS NULL';
            } else {
                $conditions[] = $column . ' = ?';
                $params[] = $expected[$column];
            }
        }
        $stmt = Database::connection()->prepare(
            'UPDATE ext_product_auctions SET ' . implode(', ', $sets)
            . ' WHERE ' . implode(' AND ', $conditions)
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Auction could not be updated');
        }
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * Active product (+variant) inside the scope and currency.
     * Throws when missing/deleted/deactivated or variant mismatched.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>
     */
    private function scopedProduct(array $scopeRow, string $currency, string $productId, ?string $variantId): array
    {
        $sql = 'SELECT p.id AS product_id, p.name AS name, p.slug AS slug, p.type AS type, '
            . 'v.id AS variant_id, v.sku AS sku, v.price_minor AS price_minor '
            . 'FROM products p JOIN product_variants v ON v.product_id = p.id '
            . 'WHERE p.id = ? AND p.store_id = ? AND p.channel_id = ? AND p.currency = ? AND p.status = ?'
            . ($variantId === null ? '' : ' AND v.id = ?')
            . ' ORDER BY v.id ASC LIMIT 1';
        $params = [$productId, $scopeRow['store_id'], $scopeRow['channel_id'], $currency, 'active'];
        if ($variantId !== null) {
            $params[] = $variantId;
        }
        $row = $this->firstRow($sql, $params);
        if ($row === null) {
            throw new \InvalidArgumentException($variantId === null
                ? 'Product not found or not active in this store/channel/currency: ' . $productId
                : 'Variant not found for this product in this store/channel/currency: ' . $variantId);
        }
        return $row;
    }

    /**
     * Display summary that tolerates a deleted product (history rows
     * must still render after the catalog entry is gone).
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array{name: string, slug: string, sku: string}
     */
    private function productSummary(array $scopeRow, string $productId, ?string $variantId): array
    {
        $row = $this->firstRow(
            'SELECT p.name AS name, p.slug AS slug, v.sku AS sku '
            . 'FROM products p LEFT JOIN product_variants v ON v.product_id = p.id'
            . ($variantId === null ? '' : ' AND v.id = ?')
            . ' WHERE p.id = ? AND p.store_id = ? AND p.channel_id = ? '
            . 'ORDER BY v.id ASC LIMIT 1',
            $variantId === null
                ? [$productId, $scopeRow['store_id'], $scopeRow['channel_id']]
                : [$variantId, $productId, $scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($row === null) {
            return ['name' => '', 'slug' => '', 'sku' => ''];
        }
        return [
            'name' => Arr::str($row, 'name'),
            'slug' => Arr::str($row, 'slug'),
            'sku' => Arr::str($row, 'sku'),
        ];
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     */
    private function assertNoOpenAuction(
        array $scopeRow,
        string $productId,
        ?string $variantId,
        ?string $excludeId,
        bool $liveOnly = false
    ): void {
        $statuses = $liveOnly ? ['live'] : ['draft', 'live'];
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        // Overlap, not equality: a null-variant auction sells the whole
        // product (settlement picks a variant), so it blocks every
        // variant auction of the product, and any variant auction
        // blocks a null-variant one. Two different variants of the
        // same product are distinct units and may run side by side.
        $sql = 'SELECT id FROM ext_product_auctions WHERE store_id = ? AND channel_id = ? '
            . 'AND product_id = ? AND status IN (' . $placeholders . ')'
            . ($variantId === null ? '' : ' AND (variant_id IS NULL OR variant_id = ?)')
            . ($excludeId === null ? '' : ' AND id <> ?')
            . ' LIMIT 1';
        $params = [$scopeRow['store_id'], $scopeRow['channel_id'], $productId, ...$statuses];
        if ($variantId !== null) {
            $params[] = $variantId;
        }
        if ($excludeId !== null) {
            $params[] = $excludeId;
        }
        if ($this->firstRow($sql, $params) !== null) {
            throw new \InvalidArgumentException('An open auction already exists for this product/variant');
        }
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return list<array{user_id: int, email: string}>
     */
    private function distinctBidders(array $scopeRow, string $auctionId): array
    {
        $rows = Database::select(
            'SELECT user_id, MAX(bidder_email) AS bidder_email FROM ext_product_auction_bids '
            . 'WHERE store_id = ? AND channel_id = ? AND auction_id = ? GROUP BY user_id',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $auctionId]
        );
        $bidders = [];
        foreach ($rows as $row) {
            $bidders[] = ['user_id' => Arr::int($row, 'user_id'), 'email' => Arr::str($row, 'bidder_email')];
        }
        return $bidders;
    }

    private function userEmail(int $userId): string
    {
        $row = $this->firstRow('SELECT email FROM users WHERE id = ?', [$userId]);
        return $row === null ? '' : Arr::str($row, 'email');
    }

    private function orderState(string $orderId): ?string
    {
        $row = $this->firstRow('SELECT state FROM orders WHERE id = ?', [$orderId]);
        return $row === null ? null : Arr::str($row, 'state');
    }

    /**
     * Notification copy per kind and locale. Title/body are rendered
     * from structured params (never baked English): the stored row
     * keeps params_json so `mine` re-renders in the reader's locale,
     * and money is formatted for locale+currency, never "N minor
     * units". Placeholders: {title} {amount} {order} {deadline}.
     *
     * @var array<string, array<string, array{title: string, body: string}>>
     */
    private const NOTIFICATION_COPY = [
        'en' => [
            'outbid' => ['title' => 'You were outbid: {title}', 'body' => 'Another bidder raised "{title}" above your bid of {amount}. Place a new bid before the auction ends.'],
            'won' => ['title' => 'You won: {title}', 'body' => 'You won "{title}" for {amount}. Order {order} is awaiting payment until {deadline}. Pay from your account orders.'],
            'offer' => ['title' => 'Second chance: {title}', 'body' => 'The winning bid on "{title}" was not paid. You can buy it at your bid of {amount} until {deadline}.'],
            'ended_no_sale' => ['title' => 'Auction ended without a sale: {title}', 'body' => 'The reserve price for "{title}" was not met, so no sale was made and no payment is due.'],
            'cancelled' => ['title' => 'Auction cancelled: {title}', 'body' => 'The auction for "{title}" was cancelled by the merchant. No payment is due.'],
            'settlement_failed' => ['title' => 'Auction result needs attention: {title}', 'body' => 'You placed the winning bid on "{title}", but the order could not be created automatically. The merchant will contact you; no payment is due yet.'],
            'win_expired' => ['title' => 'Payment deadline passed: {title}', 'body' => 'The payment deadline for "{title}" ({amount}, order {order}) has passed, so the win has expired and the order was cancelled.'],
            'offer_expired' => ['title' => 'Second chance offer expired: {title}', 'body' => 'Your second chance offer for "{title}" at {amount} has expired.'],
            'proof_pending' => ['title' => 'Payment proof received: {title}', 'body' => 'Your payment proof for "{title}" ({amount}, order {order}) was received on time and is awaiting merchant verification. Your win will not expire while verification is pending.'],
            'proof_submitted' => ['title' => 'Auction proof to verify: {title}', 'body' => 'The winner of "{title}" submitted bank-transfer proof for {amount} (order {order}). Verify and capture the payment in admin; the win is frozen until you decide.'],
            'proof_rejected' => ['title' => 'Payment proof rejected: {title}', 'body' => 'The merchant could not accept your payment proof for "{title}" ({amount}, order {order}). Submit a new proof before {deadline} or the win expires.'],
        ],
        'vi' => [
            'outbid' => ['title' => 'Bạn đã bị trả giá cao hơn: {title}', 'body' => 'Một người khác đã nâng giá "{title}" vượt mức {amount} của bạn. Hãy đặt giá mới trước khi phiên kết thúc.'],
            'won' => ['title' => 'Bạn đã thắng: {title}', 'body' => 'Bạn thắng "{title}" với giá {amount}. Đơn {order} đang chờ thanh toán đến {deadline}. Thanh toán trong mục đơn hàng của tài khoản.'],
            'offer' => ['title' => 'Cơ hội thứ hai: {title}', 'body' => 'Người thắng "{title}" không thanh toán. Bạn có thể mua với giá đã đặt {amount} đến {deadline}.'],
            'ended_no_sale' => ['title' => 'Phiên kết thúc không bán: {title}', 'body' => 'Giá "{title}" chưa đạt giá sàn nên không bán và bạn không phải thanh toán.'],
            'cancelled' => ['title' => 'Phiên đấu giá đã hủy: {title}', 'body' => 'Người bán đã hủy phiên "{title}". Bạn không phải thanh toán.'],
            'settlement_failed' => ['title' => 'Kết quả cần xử lý: {title}', 'body' => 'Bạn đặt giá thắng "{title}" nhưng đơn hàng không tạo tự động được. Người bán sẽ liên hệ; bạn chưa phải thanh toán.'],
            'win_expired' => ['title' => 'Đã hết hạn thanh toán: {title}', 'body' => 'Hạn thanh toán "{title}" ({amount}, đơn {order}) đã qua nên kết quả thắng đã hết hạn và đơn đã bị hủy.'],
            'offer_expired' => ['title' => 'Đề nghị cơ hội thứ hai đã hết hạn: {title}', 'body' => 'Đề nghị mua "{title}" với giá {amount} dành cho bạn đã hết hạn.'],
            'proof_pending' => ['title' => 'Đã nhận chứng từ thanh toán: {title}', 'body' => 'Chứng từ thanh toán "{title}" ({amount}, đơn {order}) đã được nhận đúng hạn và đang chờ người bán xác minh. Kết quả thắng của bạn sẽ không hết hạn trong lúc chờ xác minh.'],
            'proof_submitted' => ['title' => 'Chứng từ đấu giá cần xác minh: {title}', 'body' => 'Người thắng "{title}" đã nộp chứng từ chuyển khoản {amount} (đơn {order}). Hãy xác minh và ghi nhận thanh toán trong admin; kết quả thắng được đóng băng đến khi bạn quyết định.'],
            'proof_rejected' => ['title' => 'Chứng từ thanh toán bị từ chối: {title}', 'body' => 'Người bán không chấp nhận chứng từ thanh toán "{title}" ({amount}, đơn {order}). Hãy nộp chứng từ mới trước {deadline}, nếu không kết quả thắng sẽ hết hạn.'],
        ],
        'de' => [
            'outbid' => ['title' => 'Sie wurden überboten: {title}', 'body' => 'Ein anderer Bieter hat "{title}" über Ihr Gebot von {amount} erhöht. Geben Sie vor Auktionsende ein neues Gebot ab.'],
            'won' => ['title' => 'Sie haben gewonnen: {title}', 'body' => 'Sie haben "{title}" für {amount} gewonnen. Bestellung {order} wartet bis {deadline} auf Zahlung. Zahlen Sie über Ihre Kontobestellungen.'],
            'offer' => ['title' => 'Zweite Chance: {title}', 'body' => 'Das Höchstgebot für "{title}" wurde nicht bezahlt. Sie können es bis {deadline} zu Ihrem Gebot von {amount} kaufen.'],
            'ended_no_sale' => ['title' => 'Auktion ohne Verkauf beendet: {title}', 'body' => 'Der Mindestpreis für "{title}" wurde nicht erreicht; es kam kein Verkauf zustande und keine Zahlung ist fällig.'],
            'cancelled' => ['title' => 'Auktion abgebrochen: {title}', 'body' => 'Die Auktion für "{title}" wurde vom Händler abgebrochen. Keine Zahlung ist fällig.'],
            'settlement_failed' => ['title' => 'Auktionsergebnis braucht Aufmerksamkeit: {title}', 'body' => 'Sie haben das Höchstgebot für "{title}" abgegeben, aber die Bestellung konnte nicht automatisch erstellt werden. Der Händler meldet sich; noch ist keine Zahlung fällig.'],
            'win_expired' => ['title' => 'Zahlungsfrist abgelaufen: {title}', 'body' => 'Die Zahlungsfrist für "{title}" ({amount}, Bestellung {order}) ist abgelaufen; der Gewinn ist verfallen und die Bestellung wurde storniert.'],
            'offer_expired' => ['title' => 'Angebot der zweiten Chance abgelaufen: {title}', 'body' => 'Ihr Angebot für "{title}" zu {amount} ist abgelaufen.'],
            'proof_pending' => ['title' => 'Zahlungsnachweis erhalten: {title}', 'body' => 'Ihr Zahlungsnachweis für "{title}" ({amount}, Bestellung {order}) wurde fristgerecht erhalten und wartet auf die Prüfung durch den Händler. Ihr Gewinn verfällt während der Prüfung nicht.'],
            'proof_submitted' => ['title' => 'Auktionsnachweis zu prüfen: {title}', 'body' => 'Der Gewinner von "{title}" hat einen Überweisungsnachweis über {amount} eingereicht (Bestellung {order}). Prüfen und erfassen Sie die Zahlung im Admin; der Gewinn ist bis zu Ihrer Entscheidung eingefroren.'],
            'proof_rejected' => ['title' => 'Zahlungsnachweis abgelehnt: {title}', 'body' => 'Der Händler konnte Ihren Zahlungsnachweis für "{title}" ({amount}, Bestellung {order}) nicht akzeptieren. Reichen Sie vor {deadline} einen neuen Nachweis ein, sonst verfällt der Gewinn.'],
        ],
        'ja' => [
            'outbid' => ['title' => '入札を上回られました: {title}', 'body' => '別の入札者が「{title}」をあなたの入札額 {amount} より高くしました。終了前に入札し直してください。'],
            'won' => ['title' => '落札しました: {title}', 'body' => '「{title}」を {amount} で落札しました。注文 {order} は {deadline} まで支払い待ちです。アカウントの注文からお支払いください。'],
            'offer' => ['title' => 'セカンドチャンス: {title}', 'body' => '「{title}」の落札者が支払いませんでした。{deadline} まで、あなたの入札額 {amount} で購入できます。'],
            'ended_no_sale' => ['title' => '不落札で終了: {title}', 'body' => '「{title}」は最低落札価格に達しなかったため販売されず、支払いは不要です。'],
            'cancelled' => ['title' => 'オークション中止: {title}', 'body' => '「{title}」のオークションは販売者により中止されました。支払いは不要です。'],
            'settlement_failed' => ['title' => '落札結果の確認が必要です: {title}', 'body' => '「{title}」で最高額を入札しましたが、注文を自動作成できませんでした。販売者から連絡します。まだ支払いは不要です。'],
            'win_expired' => ['title' => '支払期限切れ: {title}', 'body' => '「{title}」（{amount}、注文 {order}）の支払期限が過ぎたため落札は失効し、注文はキャンセルされました。'],
            'offer_expired' => ['title' => 'セカンドチャンス期限切れ: {title}', 'body' => '「{title}」を {amount} で購入できる提案は期限切れになりました。'],
            'proof_pending' => ['title' => '支払い証明を受け付けました: {title}', 'body' => '「{title}」（{amount}、注文 {order}）の支払い証明を期限内に受け付け、販売者の確認待ちです。確認中は落札が失効しません。'],
            'proof_submitted' => ['title' => '確認が必要な落札証明: {title}', 'body' => '「{title}」の落札者が {amount} の振込証明を提出しました（注文 {order}）。管理画面で確認して入金を記録してください。判断まで落札は凍結されます。'],
            'proof_rejected' => ['title' => '支払い証明が却下されました: {title}', 'body' => '販売者は「{title}」（{amount}、注文 {order}）の支払い証明を受け付けられませんでした。{deadline} までに新しい証明を提出してください。提出がない場合、落札は失効します。'],
        ],
        'zh' => [
            'outbid' => ['title' => '您的出价已被超过：{title}', 'body' => '另一位竞拍者将“{title}”抬高到超过您的出价 {amount}。请在拍卖结束前再次出价。'],
            'won' => ['title' => '您已竞得：{title}', 'body' => '您以 {amount} 竞得“{title}”。订单 {order} 正在等待付款，截止 {deadline}。请在账户订单中付款。'],
            'offer' => ['title' => '第二次机会：{title}', 'body' => '“{title}”的最高出价未付款。您可以在 {deadline} 前以您的出价 {amount} 购买。'],
            'ended_no_sale' => ['title' => '拍卖未成交结束：{title}', 'body' => '“{title}”未达到保留价，因此未成交，您无需付款。'],
            'cancelled' => ['title' => '拍卖已取消：{title}', 'body' => '商家已取消“{title}”的拍卖。您无需付款。'],
            'settlement_failed' => ['title' => '拍卖结果需要处理：{title}', 'body' => '您对“{title}”出价最高，但订单无法自动创建。商家会与您联系；目前无需付款。'],
            'win_expired' => ['title' => '付款期限已过：{title}', 'body' => '“{title}”（{amount}，订单 {order}）的付款期限已过，竞得已失效，订单已取消。'],
            'offer_expired' => ['title' => '第二次机会已过期：{title}', 'body' => '您以 {amount} 购买“{title}”的机会已过期。'],
            'proof_pending' => ['title' => '已收到付款凭证：{title}', 'body' => '您为“{title}”（{amount}，订单 {order}）提交的付款凭证已按时收到，正在等待商家核实。核实期间您的竞得不会失效。'],
            'proof_submitted' => ['title' => '待核实的拍卖付款凭证：{title}', 'body' => '“{title}”的竞得者已提交 {amount} 的转账凭证（订单 {order}）。请在后台核实并确认收款；在您决定之前竞得处于冻结状态。'],
            'proof_rejected' => ['title' => '付款凭证已被拒绝：{title}', 'body' => '商家无法接受您为“{title}”（{amount}，订单 {order}）提交的付款凭证。请在 {deadline} 前提交新凭证，否则竞得将失效。'],
        ],
    ];

    /**
     * @param array<string, mixed> $params
     * @return array{title: string, body: string}|null
     */
    private function renderNotification(string $kind, array $params, string $locale): ?array
    {
        $copy = self::NOTIFICATION_COPY[$locale][$kind] ?? self::NOTIFICATION_COPY['en'][$kind] ?? null;
        if ($copy === null) {
            return null;
        }
        $amount = '';
        if (is_int($params['amount_minor'] ?? null) && is_string($params['currency'] ?? null)) {
            $amount = $this->formatMoney($params['amount_minor'], $params['currency'], $locale);
        }
        $replace = [
            '{title}' => is_string($params['title'] ?? null) ? $params['title'] : '',
            '{amount}' => $amount,
            '{order}' => is_string($params['order_number'] ?? null) ? $params['order_number'] : '',
            '{deadline}' => is_string($params['deadline'] ?? null) ? $params['deadline'] : '',
        ];
        return [
            'title' => strtr($copy['title'], $replace),
            'body' => strtr($copy['body'], $replace),
        ];
    }

    /** Locale-correct display money from integer minor units. */
    private function formatMoney(int $amountMinor, string $currency, string $locale): string
    {
        $intlLocale = ['en' => 'en_US', 'vi' => 'vi_VN', 'de' => 'de_DE', 'ja' => 'ja_JP', 'zh' => 'zh_CN'][$locale] ?? 'en_US';
        $major = $amountMinor / (10 ** Currency::minorUnit($currency));
        if (class_exists(\NumberFormatter::class)) {
            $formatter = new \NumberFormatter($intlLocale, \NumberFormatter::CURRENCY);
            $formatted = $formatter->formatCurrency($major, $currency);
            if (is_string($formatted) && $formatted !== '') {
                return $formatted;
            }
        }
        return number_format($major, Currency::minorUnit($currency)) . ' ' . $currency;
    }

    /**
     * In-app notification row + best-effort email with honest status.
     * The email renders in the triggering scope locale; the stored
     * params let `mine` re-render in the reader's locale.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @param array<string, mixed> $params
     */
    private function notify(
        array $scopeRow,
        string $auctionId,
        int $userId,
        string $email,
        string $kind,
        array $params,
        bool $emailWanted,
        string $locale
    ): void {
        $rendered = $this->renderNotification($kind, $params, $locale)
            ?? ['title' => $kind, 'body' => ''];
        $emailStatus = 'not_requested';
        if ($emailWanted && $email !== '') {
            if (!Mailer::isConfigured()) {
                $emailStatus = 'not_configured';
            } else {
                $emailStatus = Mailer::send($email, $rendered['title'], $rendered['body']) ? 'sent' : 'failed';
            }
        }
        Database::table('ext_product_auction_notifications')->insert([
            'id' => Ids::new(),
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'auction_id' => $auctionId,
            'user_id' => $userId,
            'kind' => $kind,
            'title' => mb_substr($rendered['title'], 0, 191),
            'body' => mb_substr($rendered['body'], 0, 500),
            'params_json' => json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'email_status' => $emailStatus,
            'read_at' => null,
            'created_at' => $this->stamp($this->now()),
        ]);
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params): ?array
    {
        $rows = Database::select($sql, $params);
        foreach ($rows as $row) {
            return $row;
        }
        return null;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['~', '%', '_'], ['~~', '~%', '~_'], $value);
    }

    // ------------------------------------------------------------ field input

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function stringField(array $data, string $key, ?array $current, string $default, int $max): string
    {
        if (array_key_exists($key, $data) && $data[$key] !== null) {
            $value = $data[$key];
            if (!is_string($value)) {
                throw new \InvalidArgumentException($key . ' must be a string');
            }
            $value = trim($value);
            if (mb_strlen($value) > $max) {
                throw new \InvalidArgumentException($key . ' is too long');
            }
            return $value;
        }
        return $current === null ? $default : Arr::str($current, $key, $default);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function nullableStringField(array $data, string $key, ?array $current, int $max): ?string
    {
        if (array_key_exists($key, $data)) {
            $value = $data[$key];
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_string($value) || mb_strlen(trim($value)) > $max) {
                throw new \InvalidArgumentException($key . ' must be a string');
            }
            return trim($value);
        }
        return $current === null ? null : Arr::nullableStr($current, $key);
    }

    /**
     * Integer minor units only — floats and numeric strings that are
     * not plain integers are rejected so money never rounds silently.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function moneyField(array $data, string $key, ?array $current, ?int $default, bool $nullable = false): ?int
    {
        if (array_key_exists($key, $data)) {
            $value = $data[$key];
            if ($value === null || $value === '') {
                if ($nullable) {
                    return null;
                }
                throw new \InvalidArgumentException($key . ' is required');
            }
            if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
                $value = (int) trim($value);
            }
            if (!is_int($value) || $value < 0 || $value > Money::MAX_MINOR) {
                throw new \InvalidArgumentException($key . ' must be an integer amount in minor units');
            }
            return $value;
        }
        if ($current !== null) {
            return $current[$key] === null ? null : Arr::int($current, $key);
        }
        return $default;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function timeField(array $data, string $key, ?array $current): ?int
    {
        if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
            $value = $data[$key];
            if (!is_string($value)) {
                throw new \InvalidArgumentException($key . ' must be a date-time string');
            }
            $parsed = $this->parseTime($value);
            if ($parsed === null) {
                throw new \InvalidArgumentException($key . ' must be a valid date-time');
            }
            return $parsed;
        }
        if ($current !== null) {
            return $this->parseTime(Arr::str($current, $key));
        }
        return null;
    }

    /** @param array<string, mixed> $data */
    private function intField(array $data, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return $default;
        }
        $value = $data[$key];
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($key . ' must be an integer between ' . $min . ' and ' . $max);
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    private function boolField(array $data, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $default;
        }
        $value = $data[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false'], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException($key . ' must be a boolean (true/false)');
    }

    // ----------------------------------------------------------------- ports

    private function orderPort(): OrderPort
    {
        $resolved = Container::getInstance()->make(OrderPort::class);
        if (!$resolved instanceof OrderPort) {
            throw new \RuntimeException('Core order port is unavailable');
        }
        return $resolved;
    }

    private function inventoryPort(): InventoryPort
    {
        $resolved = Container::getInstance()->make(InventoryPort::class);
        if (!$resolved instanceof InventoryPort) {
            throw new \RuntimeException('Core inventory port is unavailable');
        }
        return $resolved;
    }

    private function orderAdminService(): OrderAdminService
    {
        $resolved = Container::getInstance()->make(OrderAdminService::class);
        if (!$resolved instanceof OrderAdminService) {
            throw new \RuntimeException('Core order admin service is unavailable');
        }
        return $resolved;
    }
}
