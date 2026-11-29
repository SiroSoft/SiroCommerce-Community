<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Models\Customer;
use App\Models\CustomerNotificationPreference;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Order;
use App\Models\User;
use App\Support\Arr;
use App\Support\Ids;
use Siro\Core\Database;
use App\Models\ConsentAuditEvent;

/**
 * Customer-owned preferences and the bounded, order-backed points ledger.
 *
 * Published extension contract (Batch 2 Wave-0 W0-3a, documented in
 * `docs/contracts/07_EXTENSION_SDK.md` §6). Extensions resolve this service
 * from the container and call `loyalty()`, `earn()`, `redeem()`,
 * `history()` and `loyaltyTotals()` — never SQL into `loyalty_accounts` /
 * `loyalty_ledger` directly.
 *
 * Idempotency rules (all mutating methods): the caller supplies a
 * non-empty `Idempotency-Key` (max 128 chars). Replaying a key returns the
 * original ledger row when the request fingerprint matches; a key reused
 * for a different request throws `InvalidArgumentException`, and a key
 * belonging to another customer throws `RuntimeException`.
 *
 * Exception mapping for extension controllers:
 * - `InvalidArgumentException` -> 422 (bad key, gate not met — unsettled
 *   order, no captured payment, total too small, insufficient points,
 *   points overflow, key reused for a different request).
 * - `RuntimeException` with "not found" -> 404 (unknown customer/order).
 * - Other `RuntimeException` -> 422 (key belongs to another customer,
 *   loyalty account inactive).
 * Accrual listeners must swallow every exception (best-effort, Affiliate
 * pattern): a failed accrual never breaks checkout, capture or refund.
 *
 * Identity resolution (PLATFORM-BUG-2 fix): every method that takes a
 * `$customerId` accepts either the customer profile id or the auth user
 * id. Member-placed orders are stamped with the auth user id
 * (`PlaceOrderService` member attribution), while the loyalty balance the
 * account endpoints read is keyed on the customer profile id — so a user
 * id is resolved to its profile via `users.email` -> `customers.email`
 * and all ledger/account writes use the canonical profile id. The
 * `earn()` order-ownership check accepts any of the customer's
 * identities (profile id or user id), mirroring
 * `CustomerCommerceService::orderIdentities()`. An id that matches
 * neither a profile nor a user with a profile still throws
 * `RuntimeException('Customer not found')`. The resolver itself is public
 * (`resolveCustomerId()`) so extensions can reuse the same resolution for
 * their own lookups instead of re-implementing the email mapping.
 */
final class CustomerEngagementService
{
    private const MAX_POINTS = 2147483647;

    /** @return array<string, mixed> */
    public function preferences(string $customerId): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $this->assertCustomer($customerId);
        $row = CustomerNotificationPreference::query()->where('customer_id', $customerId)->first();
        return $row === null ? $this->defaultPreferences() : Arr::row($row);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updatePreferences(string $customerId, array $data, string $key = ''): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $key = trim($key);
        if (strlen($key) > 128) throw new \InvalidArgumentException('Idempotency-Key is too long');
        $fingerprint = $this->fingerprint(['operation' => 'preferences', 'customer_id' => $customerId, 'data' => $data]);
        return $this->transactionArray(function () use ($customerId, $data, $key, $fingerprint): array {
            $this->assertCustomer($customerId);
            if ($key !== '') {
                /** @var CustomerNotificationPreference|null $keyRow */
                $keyRow = CustomerNotificationPreference::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($keyRow !== null) {
                    $keyData = Arr::row($keyRow);
                    if (Arr::str($keyData, 'customer_id') !== $customerId) throw new \RuntimeException('Idempotency key belongs to another customer');
                    if (Arr::str($keyData, 'request_fingerprint') !== $fingerprint) throw new \InvalidArgumentException('Idempotency key was reused for a different request');
                    return $keyData;
                }
            }
            /** @var CustomerNotificationPreference|null $row */
            $row = CustomerNotificationPreference::query()->where('customer_id', $customerId)->lockForUpdate()->first();
            $current = $row === null ? $this->defaultPreferences() : Arr::row($row);
            $values = [
                'transactional_email' => $this->flag($data, 'transactional_email', Arr::int($current, 'transactional_email', 1)),
                'marketing_email' => $this->flag($data, 'marketing_email', Arr::int($current, 'marketing_email', 0)),
                'idempotency_key' => $key === '' ? null : $key,
                'request_fingerprint' => $key === '' ? null : $fingerprint,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($row === null) {
                $row = new CustomerNotificationPreference();
                $row->fill(['customer_id' => $customerId] + $values);
                $row->save();
            } else {
                $row->fill($values);
                $row->save();
            }
            foreach (['transactional_email' => 'transactional_email', 'marketing_email' => 'marketing_email'] as $purpose => $field) {
                if (array_key_exists($field, $data) && Arr::int($current, $field) !== $values[$field]) {
                    $consent = new ConsentAuditEvent();
                    $consent->fill(['id' => Ids::new(), 'customer_id' => $customerId, 'purpose' => $purpose, 'granted' => $values[$field], 'version' => 'notification-preferences-v1', 'source' => 'account', 'occurred_at' => date('Y-m-d H:i:s')]);
                    $consent->save();
                }
            }
            return Arr::row($row);
        });
    }

    /**
     * Published extension contract (W0-3a): read the customer's loyalty
     * account. Returns `id, balance_points, state, created_at, updated_at`;
     * a customer with no account yet reads as `balance_points: 0,
     * state: active` (no row is created by a read). Accepts a profile id
     * or a user id (resolved to the profile — see the class docblock).
     * @return array<string, mixed>
     */
    public function loyalty(string $customerId): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $this->assertCustomer($customerId);
        $account = LoyaltyAccount::query()->where('customer_id', $customerId)->first();
        return $account === null ? ['id' => null, 'balance_points' => 0, 'state' => 'active'] : Arr::row($account);
    }

    /**
     * Published extension contract (W0-3a): the customer's ledger history,
     * newest first, scoped to the calling customer. Each row carries
     * `id, operation, points, order_id, expires_at, expired_at, created_at`
     * (`operation` is one of `earn|redeem|expire|refund`; `points` is
     * negative for `redeem|expire|refund` rows). `$limit` is clamped to
     * 1..100, `$offset` to >= 0. Throws `RuntimeException` for an unknown
     * customer. Never returns another customer's rows. Accepts a profile
     * id or a user id (resolved to the profile — see the class docblock).
     * @return array<int, array<string, mixed>>
     */
    public function history(string $customerId, int $limit = 50, int $offset = 0): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $this->assertCustomer($customerId);
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $rows = [];
        foreach (LoyaltyLedger::query()->where('customer_id', $customerId)->orderBy('created_at', 'desc')->orderBy('id', 'desc')->limit($limit)->offset($offset)->get() as $row) {
            $data = Arr::row($row);
            $rows[] = [
                'id' => Arr::str($data, 'id'),
                'operation' => Arr::str($data, 'operation'),
                'points' => Arr::int($data, 'points'),
                'order_id' => Arr::nullableStr($data, 'order_id'),
                'expires_at' => Arr::nullableStr($data, 'expires_at'),
                'expired_at' => Arr::nullableStr($data, 'expired_at'),
                'created_at' => Arr::nullableStr($data, 'created_at'),
            ];
        }
        return $rows;
    }

    /**
     * Published extension contract (W0-3a, RV-12 decision: BUILD): admin
     * aggregate for the loyalty overview. Returns the sums of the core
     * ledger by operation plus the current outstanding balance:
     * `issued` (sum of `earn` rows, >= 0), `redeemed` (sum of `redeem`
     * rows, <= 0 as stored), `expired` (sum of `expire` rows, <= 0 as
     * stored), `refunded` (sum of `refund` rows, <= 0 as stored),
     * `outstanding_balance` (sum of `loyalty_accounts.balance_points`),
     * `accounts` (number of loyalty accounts). All sums are 0 on an
     * empty ledger. Display layers show magnitudes; the stored sign is
     * preserved here so the numbers reconcile with the ledger.
     * @return array{issued: int, redeemed: int, expired: int, refunded: int, outstanding_balance: int, accounts: int}
     */
    public function loyaltyTotals(): array
    {
        $connection = Database::connection();
        $totals = ['issued' => 0, 'redeemed' => 0, 'expired' => 0, 'refunded' => 0];
        $query = $connection->prepare('SELECT operation, COALESCE(SUM(points), 0) AS total FROM loyalty_ledger GROUP BY operation');
        $query->execute();
        foreach ($query->fetchAll() as $row) {
            if (!is_array($row)) continue;
            $operation = is_string($row['operation'] ?? null) ? (string) $row['operation'] : '';
            $key = match ($operation) {
                'earn' => 'issued',
                'redeem' => 'redeemed',
                'expire' => 'expired',
                'refund' => 'refunded',
                default => null,
            };
            if ($key !== null) $totals[$key] = self::intOrZero($row['total'] ?? 0);
        }
        $balanceQuery = $connection->prepare('SELECT COALESCE(SUM(balance_points), 0) AS total, COUNT(*) AS accounts FROM loyalty_accounts');
        $balanceQuery->execute();
        $balanceRow = $balanceQuery->fetch();
        $balance = is_array($balanceRow) ? $balanceRow : [];
        return $totals + ['outstanding_balance' => self::intOrZero($balance['total'] ?? 0), 'accounts' => self::intOrZero($balance['accounts'] ?? 0)];
    }

    private static function intOrZero(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Published extension contract (W0-3a): earn points for a settled
     * order — `floor(grand_total_minor / 100)`, 1 point per 100 minor,
     * expiring one year after earn. The order must belong to the customer,
     * be in `paid|processing|fulfilled|completed|delivered`, and have a
     * payment in `captured|settled`; otherwise `InvalidArgumentException`.
     * Idempotent on `$key`: replaying the same key for the same order
     * returns the original row. The conventional key is
     * `loyalty-earn:{order_id}`. `$customerId` may be a profile id or a
     * user id (resolved to the profile — see the class docblock); the
     * order-ownership check accepts any of the customer's identities, so
     * a member-placed order stamped with the auth user id earns onto the
     * profile's balance.
     * @return array<string, mixed>
     */
    public function earn(string $customerId, string $orderId, string $key): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $key = $this->key($key);
        $fingerprint = $this->fingerprint(['operation' => 'earn', 'order_id' => $orderId]);
        return $this->transactionArray(function () use ($customerId, $orderId, $key, $fingerprint): array {
            $this->assertCustomer($customerId, true);
            $existing = LoyaltyLedger::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) return $this->ownedLedger($existing, $customerId, $this->fingerprint(['operation' => 'earn', 'order_id' => $orderId]));
            $order = Order::query()->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null || !in_array(Arr::str(Arr::row($order), 'customer_id'), $this->orderIdentities($customerId), true)) throw new \RuntimeException('Order not found');
            $orderData = Arr::row($order);
            if (!in_array(Arr::str($orderData, 'state'), ['paid', 'processing', 'fulfilled', 'completed', 'delivered'], true)) throw new \InvalidArgumentException('Points are earned only for settled orders');
            $payment = \App\Models\Payment::query()->where('order_id', $orderId)->whereIn('state', ['captured', 'settled'])->first();
            if ($payment === null) throw new \InvalidArgumentException('Points are earned only after payment settlement');
            $points = intdiv(max(0, Arr::int($orderData, 'grand_total_minor')), 100);
            if ($points < 1) throw new \InvalidArgumentException('Order total does not support points');
            if ($points > self::MAX_POINTS) throw new \InvalidArgumentException('Order total produces too many points');
            $account = $this->accountForUpdate($customerId);
            if (Arr::int(Arr::row($account), 'balance_points') > self::MAX_POINTS - $points) throw new \InvalidArgumentException('Points balance overflow');
            $ledger = new LoyaltyLedger();
            $ledger->fill([
                'id' => Ids::new(), 'account_id' => Arr::requiredStr(Arr::row($account), 'id'), 'customer_id' => $customerId,
                'operation' => 'earn', 'points' => $points, 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint, 'order_id' => $orderId,
                'expires_at' => date('Y-m-d H:i:s', time() + 31536000), 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $ledger->save();
            LoyaltyAccount::query()->where('id', Arr::requiredStr(Arr::row($account), 'id'))->update([
                'balance_points' => Arr::int(Arr::row($account), 'balance_points') + $points,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return Arr::row($ledger);
        });
    }

    /** Reverse earned points proportionally when a settled order is refunded.
     * `$customerId` may be a profile id or a user id (resolved to the
     * profile — see the class docblock); the refund path passes the order's
     * raw `customer_id` stamp, which for member orders is the user id. */
    public function reverseForRefund(string $customerId, string $orderId, int $refundMinor, int $orderTotalMinor, string $key): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $key = $this->key($key);
        if ($refundMinor < 1 || $orderTotalMinor < 1 || $refundMinor > $orderTotalMinor) throw new \InvalidArgumentException('Invalid loyalty refund amount');
        $fingerprint = $this->fingerprint(['operation' => 'refund', 'order_id' => $orderId, 'refund_minor' => $refundMinor, 'order_total_minor' => $orderTotalMinor]);
        return $this->transactionArray(function () use ($customerId, $orderId, $refundMinor, $orderTotalMinor, $key, $fingerprint): array {
            $this->assertCustomer($customerId, true);
            $existing = LoyaltyLedger::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) return $this->ownedLedger($existing, $customerId, $fingerprint);
            $earned = LoyaltyLedger::query()->where('customer_id', $customerId)->where('order_id', $orderId)->where('operation', 'earn')->first();
            if ($earned === null) return ['customer_id' => $customerId, 'order_id' => $orderId, 'points' => 0, 'idempotency_key' => $key];
            $earnedData = Arr::row($earned);
            $account = $this->accountForUpdate($customerId);
            $reversal = LoyaltyLedger::query()->where('customer_id', $customerId)->where('order_id', $orderId)->where('operation', 'refund')->lockForUpdate()->first();
            $alreadyReversed = $reversal === null ? 0 : max(0, -Arr::int(Arr::row($reversal), 'points'));
            $target = intdiv(max(0, Arr::int($earnedData, 'points')) * $refundMinor, $orderTotalMinor);
            $delta = max(0, $target - $alreadyReversed);
            if ($delta === 0) return $reversal === null ? ['customer_id' => $customerId, 'order_id' => $orderId, 'points' => 0, 'idempotency_key' => $key] : Arr::row($reversal);
            $balance = Arr::int(Arr::row($account), 'balance_points');
            $delta = min($delta, $balance);
            if ($reversal === null) {
                $reversal = new LoyaltyLedger();
                $reversal->fill(['id' => Ids::new(), 'account_id' => Arr::requiredStr(Arr::row($account), 'id'), 'customer_id' => $customerId, 'operation' => 'refund', 'points' => -$delta, 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint, 'order_id' => $orderId, 'created_at' => date('Y-m-d H:i:s')]);
            } else {
                $reversal->fill(['points' => -($alreadyReversed + $delta)]);
            }
            $reversal->save();
            LoyaltyAccount::query()->where('id', Arr::requiredStr(Arr::row($account), 'id'))->update(['balance_points' => $balance - $delta, 'updated_at' => date('Y-m-d H:i:s')]);
            return Arr::row($reversal);
        });
    }

    /**
     * Published extension contract (W0-3a): debit points from the
     * customer's balance. Throws `InvalidArgumentException` when the
     * balance is insufficient (`Insufficient points`). Idempotent on
     * `$key`: replaying the same key for the same points returns the
     * original row. The conventional key for a burn is
     * `loyalty-redeem:{coupon_code}`. The `redeem` ledger row carries no
     * order link — the caller records the order linkage itself.
     * `$customerId` may be a profile id or a user id (resolved to the
     * profile — see the class docblock).
     * @return array<string, mixed>
     */
    public function redeem(string $customerId, int $points, string $key): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $key = $this->key($key);
        if ($points < 1) throw new \InvalidArgumentException('Points must be positive');
        if ($points > self::MAX_POINTS) throw new \InvalidArgumentException('Points exceed the supported maximum');
        $fingerprint = $this->fingerprint(['operation' => 'redeem', 'points' => $points]);
        return $this->transactionArray(function () use ($customerId, $points, $key, $fingerprint): array {
            $this->assertCustomer($customerId, true);
            $existing = LoyaltyLedger::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) return $this->ownedLedger($existing, $customerId, $this->fingerprint(['operation' => 'redeem', 'points' => $points]));
            $account = $this->accountForUpdate($customerId);
            $balance = Arr::int(Arr::row($account), 'balance_points');
            if ($balance < $points) throw new \InvalidArgumentException('Insufficient points');
            $ledger = $this->ledger($account, $customerId, 'redeem', -$points, $key, null, $fingerprint);
            LoyaltyAccount::query()->where('id', Arr::requiredStr(Arr::row($account), 'id'))->update([
                'balance_points' => $balance - $points,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return $ledger;
        });
    }

    /** @return array<string, mixed> */
    public function expire(string $customerId, string $before, string $key): array
    {
        $customerId = $this->resolveCustomerId($customerId);
        $key = $this->key($key);
        $cutoff = strtotime($before);
        if ($cutoff === false) throw new \InvalidArgumentException('A valid expiry cutoff is required');
        // Idempotency is based on the effective cutoff, not timestamp formatting.
        $fingerprint = $this->fingerprint(['operation' => 'expire', 'cutoff' => $cutoff]);
        return $this->transactionArray(function () use ($customerId, $before, $cutoff, $key, $fingerprint): array {
            $this->assertCustomer($customerId, true);
            $existing = LoyaltyLedger::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) return $this->ownedLedger($existing, $customerId, $fingerprint);
            $account = $this->accountForUpdate($customerId);
            $balance = Arr::int(Arr::row($account), 'balance_points');
            $expired = 0;
            /** @var array<int, LoyaltyLedger> $entries */
            $entries = LoyaltyLedger::query()->where('customer_id', $customerId)->where('operation', 'earn')->whereNull('expired_at')->get();
            /** Negative ledger entries consume earned lots oldest-first. */
            $debit = 0;
            foreach (LoyaltyLedger::query()->where('customer_id', $customerId)->whereIn('operation', ['redeem', 'expire'])->orderBy('created_at', 'asc')->get() as $debitRow) {
                $debit += max(0, -Arr::int(Arr::row($debitRow), 'points'));
            }
            foreach ($entries as $row) {
                $data = Arr::row($row);
                $expiresAt = Arr::nullableStr($data, 'expires_at');
                $earned = max(0, Arr::int($data, 'points'));
                $consumed = min($earned, $debit);
                $debit -= $consumed;
                $available = $earned - $consumed;
                if ($expiresAt === null || strtotime($expiresAt) === false || strtotime($expiresAt) > $cutoff || $available < 1) continue;
                $row->setAttribute('expired_at', date('Y-m-d H:i:s'));
                $row->save();
                $expired += $available;
            }
            $expired = min($expired, $balance);
            if ($expired < 1) throw new \InvalidArgumentException('No points are eligible to expire');
            $ledger = $this->ledger($account, $customerId, 'expire', -$expired, $key, null, $fingerprint);
            LoyaltyAccount::query()->where('id', Arr::requiredStr(Arr::row($account), 'id'))->update([
                'balance_points' => $balance - $expired,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return $ledger + ['expires_before' => $before];
        });
    }

    /** @return array<string, mixed> */
    private function defaultPreferences(): array { return ['transactional_email' => 1, 'marketing_email' => 0, 'updated_at' => null]; }

    private function assertCustomer(string $customerId, bool $lock = false): void
    {
        $query = Customer::query()->where('id', $customerId);
        if ($lock) $query->lockForUpdate();
        if ($query->first() === null) throw new \RuntimeException('Customer not found');
    }

    /**
     * Resolve a caller-supplied customer identity to the canonical
     * customer profile id. A profile id passes through unchanged; an auth
     * user id maps to its profile via `users.email` -> `customers.email`
     * (both sides are stored lowercased/trimmed — the `AuthService` /
     * `CustomerService` convention). An id that matches neither a profile
     * nor a user with a profile throws `RuntimeException('Customer not
     * found')`, preserving the pre-fix behaviour for unknown ids.
     *
     * Public (not private) so extensions can reuse the same resolution
     * for their own lookups: the loyalty-points extension resolves the
     * order's raw `customer_id` stamp (the user id for member-placed
     * orders) to the profile id before its redemption lookup, so a burn
     * reserved against the profile is consumed by the member's order
     * (C1 burn/consume fix, 28 Nov 2026). Pure lookup — no behaviour
     * change to any existing method.
     */
    public function resolveCustomerId(string $customerId): string
    {
        if (Customer::query()->where('id', $customerId)->first() !== null) return $customerId;
        $user = User::query()->where('id', $customerId)->first();
        if ($user === null) throw new \RuntimeException('Customer not found');
        $email = strtolower(trim(Arr::str(Arr::row($user), 'email')));
        if ($email === '') throw new \RuntimeException('Customer not found');
        $profile = Customer::query()->where('email', $email)->first();
        if ($profile === null) throw new \RuntimeException('Customer not found');
        return Arr::requiredStr(Arr::row($profile), 'id');
    }

    /**
     * Every order id the canonical profile may own, mirroring
     * `CustomerCommerceService::orderIdentities()`: the profile id itself
     * plus the auth user id linked by the same email (member-placed
     * orders are stamped with the user id). `Arr::int` is used for the
     * user id because `users.id` is an auto-increment INT, which
     * `Arr::str` would narrow to ''.
     * @return list<string>
     */
    private function orderIdentities(string $profileId): array
    {
        $ids = [$profileId];
        $profile = Customer::query()->where('id', $profileId)->first();
        $email = $profile === null ? '' : strtolower(trim(Arr::str(Arr::row($profile), 'email')));
        if ($email === '') return $ids;
        $user = User::query()->where('email', $email)->first();
        $userId = $user === null ? '' : (string) Arr::int(Arr::row($user), 'id');
        if ($userId !== '' && $userId !== '0' && !in_array($userId, $ids, true)) $ids[] = $userId;
        return $ids;
    }

    /** @param array<string, mixed> $data */
    private function flag(array $data, string $key, int $default): int
    {
        if (!array_key_exists($key, $data)) return $default;
        $value = $data[$key];
        if (is_bool($value)) return $value ? 1 : 0;
        if ($value === 0 || $value === 1) return $value;
        throw new \InvalidArgumentException("{$key} must be boolean");
    }

    private function accountForUpdate(string $customerId): LoyaltyAccount
    {
        /** @var LoyaltyAccount|null $account */
        $account = LoyaltyAccount::query()->where('customer_id', $customerId)->lockForUpdate()->first();
        if ($account !== null) {
            if (Arr::str(Arr::row($account), 'state') !== 'active') throw new \RuntimeException('Loyalty account is inactive');
            return $account;
        }
        $account = new LoyaltyAccount();
        $id = Ids::new();
        $account->fill(['id' => $id, 'customer_id' => $customerId, 'balance_points' => 0, 'state' => 'active', 'created_at' => date('Y-m-d H:i:s')]);
        $account->save();
        $account->setAttribute('id', $id);
        return $account;
    }

    /** @return array<string, mixed> */
    private function ledger(LoyaltyAccount $account, string $customerId, string $operation, int $points, string $key, ?string $orderId, string $fingerprint): array
    {
        $ledger = new LoyaltyLedger();
        $id = Ids::new();
        $ledger->fill(['id' => $id, 'account_id' => Arr::requiredStr(Arr::row($account), 'id'), 'customer_id' => $customerId, 'operation' => $operation, 'points' => $points, 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint, 'order_id' => $orderId, 'created_at' => date('Y-m-d H:i:s')]);
        $ledger->save();
        $ledger->setAttribute('id', $id);
        return Arr::row($ledger);
    }

    /** @return array<string, mixed> */
    private function ownedLedger(mixed $row, string $customerId, string $fingerprint): array
    {
        $data = Arr::row($row);
        if (Arr::str($data, 'customer_id') !== $customerId) throw new \RuntimeException('Idempotency key belongs to another customer');
        if (Arr::str($data, 'request_fingerprint') !== $fingerprint) throw new \InvalidArgumentException('Idempotency key was reused for a different request');
        return $data;
    }

    private function key(string $key): string
    {
        $key = trim($key);
        if ($key === '') throw new \InvalidArgumentException('Idempotency-Key is required');
        if (strlen($key) > 128) throw new \InvalidArgumentException('Idempotency-Key is too long');
        return $key;
    }

    /** @param array<string, mixed> $data */
    private function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @param callable(): array<string, mixed> $callback
     * @return array<string, mixed>
     */
    private function transactionArray(callable $callback): array
    {
        $result = Database::transaction($callback);
        if (!is_array($result)) throw new \RuntimeException('Customer mutation did not return a result');
        return Arr::row($result);
    }
}
