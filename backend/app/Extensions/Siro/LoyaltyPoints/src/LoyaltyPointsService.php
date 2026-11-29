<?php

declare(strict_types=1);

namespace App\Extensions\Siro\LoyaltyPoints;

use App\Models\Cart;
use App\Models\CartLine;
use App\Models\Extension as ExtensionModel;
use App\Models\Order;
use App\Modules\Cart\Application\CartService;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Customer\Application\CustomerCommerceService;
use App\Modules\Customer\Application\CustomerService;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;

/**
 * Free Loyalty Points (siro/loyalty-points) — integration + UI over the
 * core loyalty engine. Core owns the balance, the ledger, the earn math,
 * tiers and refund reversal; this service only wires accrual (listener on
 * `payment.captured` -> core `earn()`), coupon-mediated burn
 * (reserve -> consume, redeem-on-consume) and the admin/customer reads.
 *
 * HARD RULES (spec §1): no second ledger, no own balance, no own tiers,
 * no direct SQL into core tables (loyalty reads/writes go through the
 * published `CustomerEngagementService` contract; orders are read through
 * the `Order` model, Affiliate pattern). All reads of this service's own
 * `ext_*` tables use `Database::select()` — never `Database::first()`
 * (PLATFORM-BUG-1: `first()` leaves an active statement and trips
 * SQLITE_LOCKED on a later DROP TABLE during uninstall-with-remove-data).
 */
final class LoyaltyPointsService
{
    public const SCOPE_STORE_ID = 'default';
    public const SCOPE_CHANNEL_ID = 'web';

    public const DEFAULT_POINTS_VALUE_MINOR = 10;
    public const DEFAULT_MIN_BURN_POINTS = 100;
    public const DEFAULT_MAX_BURN_POINTS_PER_ORDER = 0;
    public const DEFAULT_BURN_COUPON_VALID_DAYS = 7;

    /** @var list<string> Settings keys an admin may write. The earn rate is NOT one of them (core-owned, §11). */
    private const WRITABLE_SETTINGS = [
        'points_value_minor',
        'min_burn_points',
        'max_burn_points_per_order',
        'burn_coupon_valid_days',
        'auto_accrual_enabled',
        'burn_enabled',
        'active',
    ];

    public function __construct(
        private readonly ?CustomerEngagementService $engagement = null,
        private readonly ?CouponService $coupons = null,
        private readonly ?CustomerCommerceService $customerCommerce = null,
        private readonly ?CartService $carts = null,
    ) {
    }

    // ------------------------------------------------------------ settings

    /** @return array<string, int> Defaults merged over the stored row (a missing row reads as defaults — Sticky ATC pattern). */
    public function settings(CommerceScope $scope): array
    {
        $defaults = $this->defaultSettings();
        $row = $this->firstRow(
            'SELECT * FROM ext_loyalty_settings WHERE store_id = ? AND channel_id = ? LIMIT 1',
            [ExtensionScope::fromScope($scope)['store_id'], ExtensionScope::fromScope($scope)['channel_id']]
        );
        if ($row === null) return $defaults;
        foreach (array_keys($defaults) as $key) {
            if (isset($row[$key]) && is_numeric($row[$key])) $defaults[$key] = (int) $row[$key];
        }
        return $defaults;
    }

    /** @return array<string, int> */
    public function defaultSettings(): array
    {
        return [
            'points_value_minor' => self::DEFAULT_POINTS_VALUE_MINOR,
            'min_burn_points' => self::DEFAULT_MIN_BURN_POINTS,
            'max_burn_points_per_order' => self::DEFAULT_MAX_BURN_POINTS_PER_ORDER,
            'burn_coupon_valid_days' => self::DEFAULT_BURN_COUPON_VALID_DAYS,
            'auto_accrual_enabled' => 1,
            'burn_enabled' => 1,
            'active' => 1,
        ];
    }

    /**
     * Public (unauthenticated) settings for PDP/cart display: no secrets,
     * no customer data. Reports burn as disabled when the extension itself
     * is not enabled.
     * @return array{points_value_minor: int, min_burn_points: int, burn_enabled: bool}
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        return [
            'points_value_minor' => $settings['points_value_minor'],
            'min_burn_points' => $settings['min_burn_points'],
            'burn_enabled' => $this->isEnabled() && $settings['burn_enabled'] === 1 && $settings['active'] === 1,
        ];
    }

    /**
     * Validate + upsert admin settings for a scope. Unknown keys (including
     * any earn-rate key) are rejected — a stored-but-ignored value is a bug
     * (spec §11). Throws InvalidArgumentException on any violation.
     * @param array<string, mixed> $data
     * @return array<string, int>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::WRITABLE_SETTINGS, true)) {
                throw new \InvalidArgumentException("Unknown loyalty setting: {$key}");
            }
        }
        $current = $this->settings($scope);
        $merged = $current;
        foreach ($data as $key => $value) {
            $merged[$key] = $this->validatedSetting((string) $key, $value);
        }
        $now = date('Y-m-d H:i:s');
        $scoped = ExtensionScope::fromScope($scope);
        $existing = $this->firstRow(
            'SELECT id FROM ext_loyalty_settings WHERE store_id = ? AND channel_id = ? LIMIT 1',
            [$scoped['store_id'], $scoped['channel_id']]
        );
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_loyalty_settings SET points_value_minor = ?, min_burn_points = ?, max_burn_points_per_order = ?, burn_coupon_valid_days = ?, auto_accrual_enabled = ?, burn_enabled = ?, active = ?, updated_at = ? WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) throw new \RuntimeException('Loyalty settings could not be saved');
            $stmt->execute([
                $merged['points_value_minor'], $merged['min_burn_points'], $merged['max_burn_points_per_order'],
                $merged['burn_coupon_valid_days'], $merged['auto_accrual_enabled'], $merged['burn_enabled'],
                $merged['active'], $now, $scoped['store_id'], $scoped['channel_id'],
            ]);
        } else {
            Database::table('ext_loyalty_settings')->insert(ExtensionScope::merge([
                'id' => Ids::new(),
                'points_value_minor' => $merged['points_value_minor'],
                'min_burn_points' => $merged['min_burn_points'],
                'max_burn_points_per_order' => $merged['max_burn_points_per_order'],
                'burn_coupon_valid_days' => $merged['burn_coupon_valid_days'],
                'auto_accrual_enabled' => $merged['auto_accrual_enabled'],
                'burn_enabled' => $merged['burn_enabled'],
                'active' => $merged['active'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $scope));
        }
        return $merged;
    }

    private function validatedSetting(string $key, mixed $value): int
    {
        if (!is_int($value) && !is_numeric($value)) throw new \InvalidArgumentException("Loyalty setting {$key} must be an integer");
        $int = (int) $value;
        $ok = match ($key) {
            'points_value_minor' => $int >= 1 && $int <= 10000,
            'min_burn_points' => $int >= 0,
            'max_burn_points_per_order' => $int >= 0,
            'burn_coupon_valid_days' => $int >= 1 && $int <= 30,
            'auto_accrual_enabled', 'burn_enabled', 'active' => $int === 0 || $int === 1,
            default => false,
        };
        if (!$ok) throw new \InvalidArgumentException("Loyalty setting {$key} is out of range");
        return $int;
    }

    // ------------------------------------------------------------ accrual

    /**
     * Handle one `payment.captured` payload. Never throws: a failed accrual
     * must never break checkout, capture or refund (spec §1 rule 5,
     * Affiliate pattern).
     */
    public function onPaymentCaptured(mixed $payload): void
    {
        try {
            $this->accrueFromOrder($this->payloadArray($payload));
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] accrue failed: ' . $exception->getMessage());
        }
    }

    /**
     * Accrue points for a settled order through the published core contract.
     * Returns the core ledger row, or null when there is nothing to accrue
     * (guest order, unknown order, disabled, gate not met — all silent).
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function accrueFromOrder(array $payload): ?array
    {
        $orderId = Arr::str($payload, 'order_id');
        if ($orderId === '') return null;
        $order = Order::query()->where('id', $orderId)->first();
        if ($order === null) return null;
        $data = Arr::row($order);
        $customerId = Arr::str($data, 'customer_id');
        if ($customerId === '') return null; // Guest order: no accrual, no error (§8.4).
        if (!$this->isEnabled()) return null; // Belt-and-braces: listeners are unregistered on disable.
        $scope = $this->scopeForOrder($data);
        $settings = $this->settings($scope);
        if ($settings['auto_accrual_enabled'] !== 1 || $settings['active'] !== 1) return null;
        try {
            return $this->engagement()->earn($customerId, $orderId, 'loyalty-earn:' . $orderId);
        } catch (\Throwable $exception) {
            // Core gate not met (unsettled order, no captured payment, total
            // too small, inactive account): log at info level and return.
            // The order earns nothing, which is core's rule, not a plugin
            // bug. Never retry in a loop, never call earn() elsewhere.
            error_log('[loyalty-points] accrue skipped for order ' . $orderId . ': ' . $exception->getMessage());
            return null;
        }
    }

    // ------------------------------------------------------------ burn: reserve

    /**
     * Reserve a burn: mint a single-use fixed-amount points coupon for the
     * cart and record the redemption intent. The core balance is UNTOUCHED
     * here (redeem-on-consume, §1 rule 6). One open reservation per cart:
     * a second burn on the same cart returns the existing code.
     * Throws InvalidArgumentException (mapped to 422) on any violation.
     * @return array<string, mixed>
     */
    public function burn(CommerceScope $scope, string $customerId, string $cartId, int $points, ?string $cartToken = null): array
    {
        if (!$this->isEnabled()) throw new \InvalidArgumentException('burn_disabled');
        $settings = $this->settings($scope);
        if ($settings['burn_enabled'] !== 1 || $settings['active'] !== 1) {
            throw new \InvalidArgumentException('burn_disabled');
        }
        if ($points < 1) throw new \InvalidArgumentException('Points must be positive');
        if ($points < $settings['min_burn_points']) {
            throw new \InvalidArgumentException('Burn is below the minimum of ' . $settings['min_burn_points'] . ' points');
        }
        if ($settings['max_burn_points_per_order'] > 0 && $points > $settings['max_burn_points_per_order']) {
            throw new \InvalidArgumentException('Burn exceeds the per-order maximum of ' . $settings['max_burn_points_per_order'] . ' points');
        }
        $balance = Arr::int($this->engagement()->loyalty($customerId), 'balance_points');
        if ($points > $balance) throw new \InvalidArgumentException('Insufficient points');

        $cart = Cart::query()->where('id', $cartId)->first();
        if ($cart === null) throw new \InvalidArgumentException('Cart not found');
        $cartData = Arr::row($cart);
        $cartOwner = Arr::str($cartData, 'customer_id');
        if ($cartOwner !== $customerId) {
            // Guest (unclaimed) carts carry no customer_id until place time
            // (PlaceOrderService member attribution stamps the auth user id
            // on the order, not the cart), so the cart access token is the
            // ownership proof for an unclaimed cart. A cart claimed by
            // another customer is never burnable, token or not.
            if ($cartOwner !== '' || $cartToken === null || $cartToken === '' || !$this->carts()->owns($cartId, $cartToken)) {
                throw new \InvalidArgumentException('Cart does not belong to this customer');
            }
        }
        if (Arr::str($cartData, 'state') !== 'open') throw new \InvalidArgumentException('Cart is no longer open');
        $currency = strtoupper(Arr::str($cartData, 'currency', 'VND'));
        if ($currency === '') $currency = 'VND';
        $subtotal = $this->cartSubtotal($cartId);
        if ($subtotal < 1) throw new \InvalidArgumentException('Cart is empty');

        $existing = $this->reservedRedemption($scope, $customerId, $cartId);
        if ($existing !== null) {
            $existing = $this->expireIfCouponExpired($scope, $existing);
            if ($existing !== null) return $this->redemptionResponse($existing, $settings);
        }

        $value = min($points * $settings['points_value_minor'], $subtotal);
        if ($value < 1) throw new \InvalidArgumentException('Points are worth nothing at this cart size');

        $code = $this->newCouponCode();
        $endsAt = date('Y-m-d H:i:s', time() + $settings['burn_coupon_valid_days'] * 86400);
        try {
            $coupon = $this->coupons()->create([
                'code' => $code,
                'rules' => [
                    'type' => 'fixed',
                    'value' => $value,
                    'scope' => 'cart',
                    'currency' => $currency,
                    'min_spend_minor' => 0,
                    'usage_limit' => 1,
                    'ends_at' => $endsAt,
                ],
                'state' => 'active',
            ]);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('Points coupon could not be created: ' . $exception->getMessage());
        }
        $couponId = Arr::str($coupon, 'id');
        $couponCode = strtoupper(Arr::str($coupon, 'code', $code));
        $now = date('Y-m-d H:i:s');
        $row = ExtensionScope::merge([
            'id' => Ids::new(),
            'customer_id' => $customerId,
            'cart_id' => $cartId,
            'coupon_id' => $couponId !== '' ? $couponId : null,
            'coupon_code' => $couponCode,
            'points' => $points,
            'value_minor' => $value,
            'currency' => $currency,
            'state' => 'reserved',
            'order_id' => null,
            'core_redeem_key' => 'loyalty-redeem:' . $couponCode,
            'created_at' => $now,
            'consumed_at' => null,
        ], $scope);
        try {
            Database::table('ext_loyalty_redemptions')->insert($row);
        } catch (\Throwable) {
            // Concurrent reserve won the race: return the winner's row.
            $winner = $this->reservedRedemption($scope, $customerId, $cartId);
            if ($winner !== null) return $this->redemptionResponse($winner, $settings);
            throw new \RuntimeException('Points burn could not be recorded');
        }
        error_log('[loyalty-points] burn reserved customer=' . $customerId . ' cart=' . $cartId . ' code=' . $couponCode . ' points=' . $points . ' value_minor=' . $value);
        return $this->redemptionResponse($row, $settings);
    }

    // ------------------------------------------------------------ burn: void

    /**
     * Void a reservation and disable its coupon. Points are never touched
     * (nothing was debited). Throws InvalidArgumentException when there is
     * no open reservation for the code.
     * @return array<string, mixed>
     */
    public function voidBurn(CommerceScope $scope, string $customerId, string $couponCode): array
    {
        $couponCode = strtoupper(trim($couponCode));
        if ($couponCode === '') throw new \InvalidArgumentException('Coupon code is required');
        $row = $this->redemptionByCode($scope, $customerId, $couponCode);
        if ($row === null) throw new \InvalidArgumentException('Burn reservation not found');
        if (Arr::str($row, 'state') !== 'reserved') {
            throw new \InvalidArgumentException('Burn reservation is no longer open');
        }
        $this->transitionRedemption($scope, Arr::str($row, 'id'), 'voided');
        $couponId = Arr::nullableStr($row, 'coupon_id');
        if ($couponId !== null && $couponId !== '') {
            try {
                $this->coupons()->disable($couponId);
            } catch (\Throwable $exception) {
                error_log('[loyalty-points] coupon disable failed for ' . $couponCode . ': ' . $exception->getMessage());
            }
        }
        error_log('[loyalty-points] burn voided customer=' . $customerId . ' code=' . $couponCode);
        $row['state'] = 'voided';
        return $this->redemptionResponse($row, $this->settings($scope));
    }

    // ------------------------------------------------------------ burn: consume

    /**
     * Handle one `order.placed` payload (primary consume path). Never
     * throws. Consumes the cart's reserved redemption only when the placed
     * order actually used the points coupon (verified against the order's
     * `promotion_evidence_json` — see `orderUsedCoupon()`).
     */
    public function onOrderPlaced(mixed $payload): void
    {
        try {
            $this->consumeForOrder($this->payloadArray($payload));
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] consume failed: ' . $exception->getMessage());
        }
    }

    /**
     * Primary consume: find the reserved redemption for (customer, cart)
     * and debit the points exactly once. Returns the consumed row, or null
     * when there is no burn to consume for this order. The order's
     * `customer_id` stamp is resolved to the canonical profile id first:
     * member-placed orders are stamped with the auth user id while burn
     * reservations are keyed to the profile id, so looking the reservation
     * up by the raw stamp silently misses and the burn is never consumed.
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function consumeForOrder(array $payload): ?array
    {
        $orderId = Arr::str($payload, 'order_id');
        $cartId = Arr::str($payload, 'cart_id');
        if ($orderId === '' || $cartId === '') return null;
        $order = Order::query()->where('id', $orderId)->first();
        if ($order === null) return null;
        $orderData = Arr::row($order);
        $customerId = Arr::str($orderData, 'customer_id');
        if ($customerId === '') return null;
        if (!$this->isEnabled()) return null; // Belt-and-braces: listeners are unregistered on disable.
        $scope = $this->scopeForOrder($orderData);
        try {
            $customerId = $this->engagement()->resolveCustomerId($customerId);
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] consume skipped for order ' . $orderId . ': ' . $exception->getMessage());
            return null;
        }
        $row = $this->reservedRedemption($scope, $customerId, $cartId);
        if ($row === null) return null;
        if (!$this->orderUsedCoupon($orderData, Arr::str($row, 'coupon_id'), Arr::str($row, 'coupon_code'))) return null;
        if (strtoupper(Arr::str($orderData, 'currency', 'VND')) !== strtoupper(Arr::str($row, 'currency'))) {
            error_log('[loyalty-points] consume skipped: currency mismatch for order ' . $orderId);
            return null;
        }
        return $this->consumeRedemption($scope, $row, $orderId);
    }

    /**
     * Fallback consume (order-result page): the shopper's code was used in
     * a different cart than the one it was reserved against. Verifies
     * ownership, reservation state, order linkage and that the order
     * actually used the coupon before debiting. The order's `customer_id`
     * stamp is resolved to the canonical profile id before the ownership
     * check, so a member-placed order (stamped with the user id) is
     * recognised as the caller's own order.
     * Throws InvalidArgumentException (422) / RuntimeException (404) on
     * any failed check.
     * @return array<string, mixed>
     */
    public function consume(CommerceScope $scope, string $customerId, string $orderId, string $couponCode): array
    {
        if (!$this->isEnabled()) throw new \InvalidArgumentException('burn_disabled');
        $couponCode = strtoupper(trim($couponCode));
        if ($orderId === '' || $couponCode === '') throw new \InvalidArgumentException('Order id and coupon code are required');
        $order = Order::query()->where('id', $orderId)->first();
        if ($order === null) throw new \RuntimeException('Order not found');
        $orderData = Arr::row($order);
        // The order's stamp is the auth user id for member-placed orders;
        // the caller's id is the profile id. Resolve both to the canonical
        // profile id before comparing, or a member's own order is rejected
        // as belonging to someone else.
        try {
            $orderCustomerId = $this->engagement()->resolveCustomerId(Arr::str($orderData, 'customer_id'));
            $customerId = $this->engagement()->resolveCustomerId($customerId);
        } catch (\RuntimeException $exception) {
            throw new \InvalidArgumentException('Order does not belong to this customer');
        }
        if ($orderCustomerId !== $customerId) {
            throw new \InvalidArgumentException('Order does not belong to this customer');
        }
        $row = $this->redemptionByCode($scope, $customerId, $couponCode);
        if ($row === null) throw new \InvalidArgumentException('Burn reservation not found');
        $state = Arr::str($row, 'state');
        if ($state === 'consumed') {
            if (Arr::nullableStr($row, 'order_id') === $orderId) return $this->redemptionResponse($row, $this->settings($scope));
            throw new \InvalidArgumentException('Burn was already consumed by another order');
        }
        if ($state !== 'reserved') throw new \InvalidArgumentException('Burn reservation is no longer open');
        $linkedOrder = Arr::nullableStr($row, 'order_id');
        if ($linkedOrder !== null && $linkedOrder !== $orderId) {
            throw new \InvalidArgumentException('Burn reservation belongs to another order');
        }
        if (!$this->orderUsedCoupon($orderData, Arr::str($row, 'coupon_id'), Arr::str($row, 'coupon_code'))) {
            throw new \InvalidArgumentException('Coupon was not used by this order');
        }
        if (strtoupper(Arr::str($orderData, 'currency', 'VND')) !== strtoupper(Arr::str($row, 'currency'))) {
            throw new \InvalidArgumentException('Coupon currency does not match this order');
        }
        return $this->consumeRedemption($scope, $row, $orderId);
    }

    /**
     * Shared consume: compare-and-swap the redemption row to `consumed`,
     * then debit core exactly once via `redeem()` with the idempotency key
     * `loyalty-redeem:{coupon_code}`. A concurrent consume loses the CAS
     * and re-reads: same order → no-op success; another order → 422.
     * If core `redeem()` throws (e.g. insufficient balance), the row is
     * rolled back to `reserved` and the failure is logged for manual
     * review — never a silent double debit, never an unrecorded debit.
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function consumeRedemption(CommerceScope $scope, array $row, string $orderId): array
    {
        $id = Arr::str($row, 'id');
        $now = date('Y-m-d H:i:s');
        $scoped = ExtensionScope::fromScope($scope);
        $stmt = Database::connection()->prepare(
            "UPDATE ext_loyalty_redemptions SET state = 'consumed', order_id = ?, consumed_at = ? WHERE id = ? AND state = 'reserved' AND store_id = ? AND channel_id = ?"
        );
        if (!$stmt instanceof \PDOStatement) throw new \RuntimeException('Burn could not be consumed');
        $stmt->execute([$orderId, $now, $id, $scoped['store_id'], $scoped['channel_id']]);
        if ($stmt->rowCount() === 0) {
            $current = $this->redemptionById($scope, $id);
            if ($current !== null && Arr::str($current, 'state') === 'consumed' && Arr::nullableStr($current, 'order_id') === $orderId) {
                return $this->redemptionResponse($current, $this->settings($scope));
            }
            throw new \InvalidArgumentException('Burn was already consumed');
        }
        $row['state'] = 'consumed';
        $row['order_id'] = $orderId;
        $row['consumed_at'] = $now;
        try {
            $this->engagement()->redeem(
                Arr::str($row, 'customer_id'),
                Arr::int($row, 'points'),
                Arr::str($row, 'core_redeem_key')
            );
        } catch (\Throwable $exception) {
            $rollback = Database::connection()->prepare(
                "UPDATE ext_loyalty_redemptions SET state = 'reserved', order_id = NULL, consumed_at = NULL WHERE id = ? AND state = 'consumed' AND store_id = ? AND channel_id = ?"
            );
            if ($rollback instanceof \PDOStatement) {
                $rollback->execute([$id, $scoped['store_id'], $scoped['channel_id']]);
            }
            error_log('[loyalty-points] redeem failed for code ' . Arr::str($row, 'coupon_code') . ' order ' . $orderId . ': ' . $exception->getMessage() . ' — redemption rolled back to reserved for manual review');
            throw new \InvalidArgumentException('Points could not be debited: ' . $exception->getMessage());
        }
        error_log('[loyalty-points] burn consumed customer=' . Arr::str($row, 'customer_id') . ' code=' . Arr::str($row, 'coupon_code') . ' order=' . $orderId . ' points=' . Arr::int($row, 'points'));
        return $this->redemptionResponse($row, $this->settings($scope));
    }

    // ------------------------------------------------------------ reads

    /** @return array<string, mixed> Core loyalty account for the customer (balance, state). */
    public function balance(string $customerId): array
    {
        return $this->engagement()->loyalty($customerId);
    }

    /**
     * Customer's own ledger history via the published contract.
     * @return list<array<string, mixed>>
     */
    public function history(string $customerId, int $limit = 50, int $offset = 0): array
    {
        if (!$this->isEnabled()) throw new \InvalidArgumentException('loyalty_points_disabled');
        return array_values($this->engagement()->history($customerId, $limit, $offset));
    }

    /**
     * Admin overview stats. Ledger totals come from the RV-12 aggregate
     * contract (`loyaltyTotals()`); reservation counts come from this
     * plugin's own redemptions table. Every number is labelled with its
     * source — no number is invented from a partial source.
     *
     * OWNER-ONLY (route `auth:owner`, PR #6 review finding 2): the core
     * `loyalty_ledger` / `loyalty_accounts` tables carry no store_id or
     * channel column (migration 20260920000030) and customers are global
     * too, so the ledger/account totals are platform-global and cannot be
     * scoped by the request CommerceScope — only the redemption counts
     * below are scope-aware. The overview therefore stays behind the
     * owner role instead of `cap:loyalty-points:manage` (which owner and
     * admin both hold). Scoping the totals would need a core schema
     * change; do not fake it by filtering on the caller-supplied scope
     * headers.
     * @return array{stats: list<array{label: string, value: int|string}>}
     */
    public function overview(CommerceScope $scope): array
    {
        $totals = $this->engagement()->loyaltyTotals();
        $counts = $this->redemptionCounts($scope);
        return ['stats' => [
            ['label' => 'Points issued (core ledger)', 'value' => $totals['issued']],
            ['label' => 'Points redeemed (core ledger)', 'value' => abs($totals['redeemed'])],
            ['label' => 'Points expired (core ledger)', 'value' => abs($totals['expired'])],
            ['label' => 'Points refunded (core ledger)', 'value' => abs($totals['refunded'])],
            ['label' => 'Outstanding balance (core accounts)', 'value' => $totals['outstanding_balance']],
            ['label' => 'Loyalty accounts (core)', 'value' => $totals['accounts']],
            ['label' => 'Open burn reservations (plugin redemptions)', 'value' => $counts['reserved']],
            ['label' => 'Burns consumed (plugin redemptions)', 'value' => $counts['consumed']],
            ['label' => 'Burns voided (plugin redemptions)', 'value' => $counts['voided']],
            ['label' => 'Burns expired (plugin redemptions)', 'value' => $counts['expired']],
        ]];
    }

    /**
     * Admin redemptions table (newest first, max 50 rows). A `reserved`
     * row whose coupon has passed `ends_at` is lazily flipped to `expired`
     * on read (no cron in v1); a `reserved` row older than the coupon
     * validity is shown as stale.
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function redemptionsTable(CommerceScope $scope, ?string $state = null): array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $sql = 'SELECT * FROM ext_loyalty_redemptions WHERE ' . $where;
        if ($state !== null && $state !== '') {
            $sql .= ' AND state = ?';
            $params[] = $state;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT 50';
        $rows = $this->rows($sql, $params);
        $settings = $this->settings($scope);
        $couponsByCode = [];
        foreach ($this->coupons()->all() as $coupon) {
            $code = strtoupper(Arr::str($coupon, 'code'));
            if ($code !== '') $couponsByCode[$code] = $coupon;
        }
        $out = [];
        foreach ($rows as $row) {
            $row = $this->expireIfCouponExpired($scope, $row, $couponsByCode);
            if ($row === null) continue;
            $displayState = Arr::str($row, 'state');
            if ($displayState === 'reserved') {
                $createdAt = Arr::nullableStr($row, 'created_at');
                if ($createdAt !== null && strtotime($createdAt) !== false && strtotime($createdAt) + $settings['burn_coupon_valid_days'] * 86400 < time()) {
                    $displayState = 'reserved (stale — check expiry)';
                }
            }
            $out[] = [
                'customer_id' => Arr::str($row, 'customer_id'),
                'coupon_code' => Arr::str($row, 'coupon_code'),
                'points' => (string) Arr::int($row, 'points'),
                'value_minor' => (string) Arr::int($row, 'value_minor'),
                'currency' => Arr::str($row, 'currency'),
                'state' => $displayState,
                'order_id' => Arr::nullableStr($row, 'order_id') ?? '',
                'created_at' => Arr::nullableStr($row, 'created_at') ?? '',
                'consumed_at' => Arr::nullableStr($row, 'consumed_at') ?? '',
            ];
        }
        return ['table' => ['columns' => [
            ['key' => 'customer_id', 'label' => 'Customer'],
            ['key' => 'coupon_code', 'label' => 'Coupon code'],
            ['key' => 'points', 'label' => 'Points'],
            ['key' => 'value_minor', 'label' => 'Value (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'order_id', 'label' => 'Order'],
            ['key' => 'created_at', 'label' => 'Created at'],
            ['key' => 'consumed_at', 'label' => 'Consumed at'],
        ], 'rows' => $out]];
    }

    // ------------------------------------------------------------ disable cleanup

    /**
     * Disable/uninstall cleanup (§13): void every open `reserved`
     * redemption across all scopes and disable its coupon, so a shopper
     * cannot use a points coupon while the consume listener is off and
     * receive a discount whose points are never debited. Core points are
     * untouched. Best-effort: never throws.
     */
    public function voidAllReserved(): int
    {
        try {
            $rows = $this->rows("SELECT * FROM ext_loyalty_redemptions WHERE state = 'reserved'");
        } catch (\Throwable) {
            return 0;
        }
        $voided = 0;
        foreach ($rows as $row) {
            try {
                $scope = new CommerceScope(
                    Arr::str($row, 'store_id', self::SCOPE_STORE_ID),
                    Arr::str($row, 'channel_id', self::SCOPE_CHANNEL_ID),
                    'en',
                    Arr::str($row, 'currency', 'VND')
                );
                $this->transitionRedemption($scope, Arr::str($row, 'id'), 'voided');
                $couponId = Arr::nullableStr($row, 'coupon_id');
                if ($couponId !== null && $couponId !== '') $this->coupons()->disable($couponId);
                $voided++;
            } catch (\Throwable $exception) {
                error_log('[loyalty-points] disable void failed for ' . Arr::str($row, 'coupon_code') . ': ' . $exception->getMessage());
            }
        }
        if ($voided > 0) error_log('[loyalty-points] disable voided ' . $voided . ' reserved burn(s)');
        return $voided;
    }

    // ------------------------------------------------------------ customer resolution

    /**
     * Resolve the signed-in customer for a request, mirroring
     * `CustomerController::accountCustomer()` (email from the auth user,
     * self-healing registration for accounts created before customer
     * provisioning). Returns null when the request carries no user email.
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>|null
     */
    public function customerForUser(?array $user): ?array
    {
        $email = is_string($user['email'] ?? null) ? (string) $user['email'] : '';
        if ($email === '') return null;
        $customer = $this->customerCommerce()->customerForEmail($email);
        if ($customer !== null) return $customer;
        try {
            $customers = Container::getInstance()->make(CustomerService::class);
            if ($customers instanceof CustomerService) {
                $customers->register($email, is_string($user['name'] ?? null) ? (string) $user['name'] : '');
                return $this->customerCommerce()->customerForEmail($email);
            }
        } catch (\Throwable) {
            // Fall through to null: the endpoint reports not found.
        }
        return null;
    }

    // ------------------------------------------------------------ internals

    /**
     * Is this extension currently enabled? Second lock behind route
     * mounting (production re-mounts routes per request, so a disabled
     * extension's routes are gone; this also fails closed for a stale
     * listener or a stale mounted route in a long-lived runtime). When the
     * state cannot be read at all, the route mounting is trusted instead.
     */
    private function isEnabled(): bool
    {
        try {
            $row = ExtensionModel::query()->where('id', 'siro/loyalty-points')->first();
            if ($row === null) return false;
            return Arr::str(Arr::row($row), 'state') === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Resolve the persistence scope for an event-driven flow. The order is
     * authoritative; orders that predate scoping (or were placed without
     * one) fall back to the platform default scope (the same fallback
     * Abandoned Cart uses for scope-less carts).
     * @param array<string, mixed> $order
     */
    private function scopeForOrder(array $order): CommerceScope
    {
        $store = Arr::nullableStr($order, 'store_id');
        $channel = Arr::nullableStr($order, 'channel_id');
        return new CommerceScope(
            $store !== null && $store !== '' ? $store : self::SCOPE_STORE_ID,
            $channel !== null && $channel !== '' ? $channel : self::SCOPE_CHANNEL_ID,
            'en',
            strtoupper(Arr::str($order, 'currency', 'VND')) !== '' ? strtoupper(Arr::str($order, 'currency', 'VND')) : 'VND'
        );
    }

    private function cartSubtotal(string $cartId): int
    {
        $subtotal = 0;
        foreach (CartLine::query()->where('cart_id', $cartId)->get() as $line) {
            $row = Arr::row($line);
            $subtotal += Arr::int($row, 'unit_price_minor') * Arr::int($row, 'qty');
        }
        return $subtotal;
    }

    /** @return array<string, mixed>|null */
    private function reservedRedemption(CommerceScope $scope, string $customerId, string $cartId): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT * FROM ext_loyalty_redemptions WHERE ' . $where . " AND customer_id = ? AND cart_id = ? AND state = 'reserved' ORDER BY created_at DESC LIMIT 1",
            array_merge($params, [$customerId, $cartId])
        );
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    private function redemptionByCode(CommerceScope $scope, string $customerId, string $couponCode): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT * FROM ext_loyalty_redemptions WHERE ' . $where . ' AND customer_id = ? AND coupon_code = ? ORDER BY created_at DESC LIMIT 1',
            array_merge($params, [$customerId, strtoupper($couponCode)])
        );
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    private function redemptionById(CommerceScope $scope, string $id): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT * FROM ext_loyalty_redemptions WHERE ' . $where . ' AND id = ? LIMIT 1',
            array_merge($params, [$id])
        );
        return $rows[0] ?? null;
    }

    /** @return array{reserved: int, consumed: int, voided: int, expired: int} */
    private function redemptionCounts(CommerceScope $scope): array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $counts = ['reserved' => 0, 'consumed' => 0, 'voided' => 0, 'expired' => 0];
        foreach ($this->rows('SELECT state, COUNT(*) AS n FROM ext_loyalty_redemptions WHERE ' . $where . ' GROUP BY state', $params) as $row) {
            $state = Arr::str($row, 'state');
            if (array_key_exists($state, $counts)) $counts[$state] = Arr::int($row, 'n');
        }
        return $counts;
    }

    private function transitionRedemption(CommerceScope $scope, string $id, string $to): void
    {
        $scoped = ExtensionScope::fromScope($scope);
        $stmt = Database::connection()->prepare(
            'UPDATE ext_loyalty_redemptions SET state = ? WHERE id = ? AND store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) throw new \RuntimeException('Redemption could not be updated');
        $stmt->execute([$to, $id, $scoped['store_id'], $scoped['channel_id']]);
    }

    /**
     * Lazy expiry flip (no cron in v1): a `reserved` row whose coupon has
     * passed `ends_at` becomes `expired`. Returns the row, or null when it
     * was flipped (callers then treat it as gone and mint anew).
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>>|null $couponsByCode pre-fetched coupon index (avoids one `all()` per row in listings)
     * @return array<string, mixed>|null
     */
    private function expireIfCouponExpired(CommerceScope $scope, array $row, ?array $couponsByCode = null): ?array
    {
        if (Arr::str($row, 'state') !== 'reserved') return $row;
        $code = strtoupper(Arr::str($row, 'coupon_code'));
        $coupon = $couponsByCode !== null ? ($couponsByCode[$code] ?? null) : null;
        if ($coupon === null) {
            foreach ($this->coupons()->all() as $candidate) {
                $candidateRow = $this->payloadArray($candidate);
                if (strtoupper(Arr::str($candidateRow, 'code')) === $code) {
                    $coupon = $candidateRow;
                    break;
                }
            }
        }
        if ($coupon === null) return $row; // Coupon gone: leave the row for the admin panel, do not guess.
        $rules = json_decode(Arr::str($coupon, 'rules', '{}'), true);
        $endsAt = is_array($rules) ? Arr::str($this->payloadArray($rules), 'ends_at') : '';
        if ($endsAt === '' || strtotime($endsAt) === false || strtotime($endsAt) >= time()) return $row;
        $this->transitionRedemption($scope, Arr::str($row, 'id'), 'expired');
        return null;
    }

    /**
     * Did the placed order actually use this points coupon? The coupon
     * preview core stores in the order's `promotion_evidence_json` always
     * carries `coupon_id` (and `code` when the place context is present,
     * which it always is). Without this check, an order placed WITHOUT the
     * code would still debit the points — violating §1 rule 6 and the
     * spec's own test 20. Fail-closed: no evidence, no debit.
     * @param array<string, mixed> $orderData
     */
    private function orderUsedCoupon(array $orderData, string $couponId, string $couponCode): bool
    {
        $raw = Arr::str($orderData, 'promotion_evidence_json', '[]');
        $evidence = json_decode($raw, true);
        if (!is_array($evidence)) return false;
        $needleId = strtoupper($couponId);
        $needleCode = strtoupper($couponCode);
        $walk = static function (mixed $node) use (&$walk, $needleId, $needleCode): bool {
            if (!is_array($node)) return false;
            foreach ($node as $key => $value) {
                if (is_string($value)) {
                    if (($key === 'coupon_id' && $needleId !== '' && strtoupper($value) === $needleId)
                        || ($key === 'code' && $needleCode !== '' && strtoupper($value) === $needleCode)) {
                        return true;
                    }
                }
                if (is_array($value) && $walk($value)) return true;
            }
            return false;
        };
        return $walk($evidence);
    }

    private function newCouponCode(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $code = 'PTS-';
        for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, 35)];
        return $code;
    }

    /**
     * Public redemption shape for API responses.
     * @param array<string, mixed> $row
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function redemptionResponse(array $row, array $settings): array
    {
        $createdAt = Arr::nullableStr($row, 'created_at');
        $validDays = Arr::int($settings, 'burn_coupon_valid_days', 7);
        $expiresAt = $createdAt !== null && strtotime($createdAt) !== false
            ? date('Y-m-d H:i:s', strtotime($createdAt) + $validDays * 86400)
            : null;
        return [
            'id' => Arr::str($row, 'id'),
            'coupon_code' => Arr::str($row, 'coupon_code'),
            'points' => Arr::int($row, 'points'),
            'value_minor' => Arr::int($row, 'value_minor'),
            'currency' => Arr::str($row, 'currency'),
            'state' => Arr::str($row, 'state'),
            'order_id' => Arr::nullableStr($row, 'order_id'),
            'expires_at' => $expiresAt,
            'created_at' => $createdAt,
            'consumed_at' => Arr::nullableStr($row, 'consumed_at'),
        ];
    }

    /**
     * Read helper (PLATFORM-BUG-1): `Database::select()` only — never
     * `Database::first()`, which leaves an active statement behind and
     * trips SQLITE_LOCKED on a later DROP TABLE.
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params = []): ?array
    {
        return $this->rows($sql, $params)[0] ?? null;
    }

    /**
     * Normalise an untyped payload (event payload, coupon row) to a
     * string-keyed array so PHPStan level max stays happy downstream.
     * @return array<string, mixed>
     */
    private function payloadArray(mixed $payload): array
    {
        if (!is_array($payload)) return [];
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_string($key)) $out[$key] = $value;
        }
        return $out;
    }

    private function engagement(): CustomerEngagementService
    {
        if ($this->engagement !== null) return $this->engagement;
        $resolved = Container::getInstance()->make(CustomerEngagementService::class);
        if (!$resolved instanceof CustomerEngagementService) throw new \RuntimeException('Customer engagement service is unavailable');
        return $resolved;
    }

    private function coupons(): CouponService
    {
        if ($this->coupons !== null) return $this->coupons;
        $resolved = Container::getInstance()->make(CouponService::class);
        if (!$resolved instanceof CouponService) throw new \RuntimeException('Coupon service is unavailable');
        return $resolved;
    }

    private function customerCommerce(): CustomerCommerceService
    {
        if ($this->customerCommerce !== null) return $this->customerCommerce;
        $resolved = Container::getInstance()->make(CustomerCommerceService::class);
        if (!$resolved instanceof CustomerCommerceService) throw new \RuntimeException('Customer commerce service is unavailable');
        return $resolved;
    }

    private function carts(): CartService
    {
        if ($this->carts !== null) return $this->carts;
        $resolved = Container::getInstance()->make(CartService::class);
        if (!$resolved instanceof CartService) throw new \RuntimeException('Cart service is unavailable');
        return $resolved;
    }
}
