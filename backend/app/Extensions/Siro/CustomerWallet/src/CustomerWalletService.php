<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CustomerWallet;

use App\Models\Cart;
use App\Models\Extension as ExtensionModel;
use App\Models\Order;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Contracts\CheckoutTender;
use App\Modules\Customer\Application\CustomerCommerceService;
use App\Modules\Customer\Application\CustomerService;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Audit;
use Siro\Core\Container;
use Siro\Core\Database;

/**
 * Customer wallet (siro/customer-wallet): stored-value balance per
 * (store, channel, customer, currency) over an append-only ledger.
 *
 * Money invariants, enforced here and nowhere else:
 * - Integer minor units only; every movement is 1..Money::MAX_MINOR.
 * - Balance is a cached ledger sum. It changes ONLY through one
 *   conditional UPDATE inside the same transaction that appends the
 *   ledger entry, so sum(entries.delta) = balance at all times and a
 *   debit can never drive it negative, including under concurrency
 *   (UPDATE ... WHERE balance_minor >= amount; zero rows = refused).
 * - Every movement carries a globally unique idempotency key. A replay
 *   with the same key and the same movement returns the original
 *   entry; the same key with a different movement is a conflict.
 * - Entries are immutable: no update/delete path exists in this class.
 * - Checkout tender: the shopper selects an amount against their cart;
 *   at place time applyTender() debits min(selected, balance, due)
 *   inside the order transaction (see CheckoutTender). Refunds and
 *   cancellations return wallet money cumulatively and exactly once
 *   (see returnForOrder()).
 * - Wallet balance does not expire in this version.
 *
 * Reads of ext_* tables use Database::select() (never first(), which
 * leaves an active statement that trips SQLITE_LOCKED on uninstall).
 */
final class CustomerWalletService implements CheckoutTender
{
    public const EXTENSION_ID = 'siro/customer-wallet';

    public const KIND_TOPUP_ADMIN = 'topup_admin';
    public const KIND_ADJUSTMENT = 'adjustment';
    public const KIND_ORDER_PAYMENT = 'order_payment';
    public const KIND_REFUND_RETURN = 'refund_return';
    public const KIND_CANCEL_RETURN = 'cancel_return';
    public const KIND_TENDER_ROLLBACK = 'tender_rollback';

    /** Tender selections live two hours; money is only debited at place. */
    private const SELECTION_TTL_SECONDS = 7200;

    public function __construct(
        private readonly ?CustomerEngagementService $engagement = null,
        private readonly ?CustomerCommerceService $customerCommerce = null,
        private readonly ?CartService $cartService = null,
    ) {
    }

    // ------------------------------------------------------------ settings

    /**
     * @return array{enabled: bool, allow_partial: bool, store_id: string, channel_id: string}
     */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return [
            'enabled' => $row !== null && Arr::int($row, 'enabled') === 1,
            'allow_partial' => $row === null || Arr::int($row, 'allow_partial') === 1,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{enabled: bool, allow_partial: bool, store_id: string, channel_id: string}
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $current = $this->settings($scope);
        $enabled = array_key_exists('enabled', $data)
            ? $this->boolValue($data['enabled'], 'enabled')
            : $current['enabled'];
        $allowPartial = array_key_exists('allow_partial', $data)
            ? $this->boolValue($data['allow_partial'], 'allow_partial')
            : $current['allow_partial'];
        $now = date('Y-m-d H:i:s');
        $existing = $this->findSettings($scope);
        if ($existing !== null) {
            $this->execute(
                'UPDATE ext_customer_wallet_settings SET enabled = ?, allow_partial = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ?',
                [$enabled ? 1 : 0, $allowPartial ? 1 : 0, $now, $scope->storeId, $scope->channelId]
            );
        } else {
            try {
                Database::table('ext_customer_wallet_settings')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $enabled ? 1 : 0,
                    'allow_partial' => $allowPartial ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Wallet settings could not be saved', 0, $exception);
                }
                return $this->saveSettings($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Public checkout/account settings; never exposes balances.
     * @return array<string, mixed>
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        return [
            'enabled' => $settings['enabled'] && $this->isLifecycleEnabled(),
            'allow_partial' => $settings['allow_partial'],
            // Honest capability flags for the storefront copy: customer
            // self top-up is not wired to a payment provider yet, and
            // balances do not expire.
            'customer_topup_available' => false,
            'balance_expires' => false,
        ];
    }

    // ------------------------------------------------------------ customer reads

    /**
     * The signed-in customer's wallets in this scope plus recent ledger
     * entries across currencies. Only ever the caller's own rows.
     *
     * @return array<string, mixed>
     */
    public function myWallet(CommerceScope $scope, string $customerId, int $limit = 50, int $offset = 0): array
    {
        $wallets = $this->rows(
            'SELECT * FROM ext_customer_wallets WHERE store_id = ? AND channel_id = ? AND customer_id = ? '
            . 'ORDER BY currency ASC',
            [$scope->storeId, $scope->channelId, $customerId]
        );
        $limit = min(max($limit, 1), 100);
        $offset = max($offset, 0);
        $entries = $this->rows(
            'SELECT * FROM ext_customer_wallet_entries WHERE store_id = ? AND channel_id = ? AND customer_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$scope->storeId, $scope->channelId, $customerId]
        );
        return [
            'settings' => $this->publicSettings($scope),
            'wallets' => array_map(fn (array $row): array => $this->presentWallet($row), $wallets),
            'entries' => array_map(fn (array $row): array => $this->presentEntry($row, true), $entries),
        ];
    }

    /** Balance for one currency (0 when no wallet exists yet). */
    public function balance(CommerceScope $scope, string $customerId, string $currency): int
    {
        $wallet = $this->findWallet($scope, $customerId, $this->currency($currency));
        return $wallet === null ? 0 : Arr::int($wallet, 'balance_minor');
    }

    // ------------------------------------------------------------ money movements

    /**
     * Admin credit (top-up on the customer's behalf). Reason is
     * mandatory: money created by staff must always say why.
     *
     * @return array<string, mixed> the ledger entry (or its replay)
     */
    public function adminCredit(
        CommerceScope $scope,
        string $customerId,
        string $currency,
        int $amountMinor,
        string $idempotencyKey,
        string $actorId,
        string $reason
    ): array {
        $this->requireReason($reason);
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('Credit amount must be positive; use adjust for a debit');
        }
        $customerId = $this->resolveAdminCustomer($customerId);
        $entry = $this->move(
            $scope, $customerId, $currency, $amountMinor, self::KIND_TOPUP_ADMIN,
            $idempotencyKey, 'admin', $actorId, $reason, null, null
        );
        $this->audit('customer_wallet.admin_credit', $entry, $actorId);
        return $entry;
    }

    /**
     * Signed admin adjustment (positive credits, negative debits).
     * A debit adjustment is refused when it would overdraw the wallet;
     * it is never clamped silently.
     *
     * @return array<string, mixed>
     */
    public function adminAdjust(
        CommerceScope $scope,
        string $customerId,
        string $currency,
        int $signedAmountMinor,
        string $idempotencyKey,
        string $actorId,
        string $reason
    ): array {
        $this->requireReason($reason);
        if ($signedAmountMinor === 0) {
            throw new \InvalidArgumentException('Adjustment amount must not be zero');
        }
        $customerId = $this->resolveAdminCustomer($customerId);
        $entry = $this->move(
            $scope, $customerId, $currency, $signedAmountMinor, self::KIND_ADJUSTMENT,
            $idempotencyKey, 'admin', $actorId, $reason, null, null
        );
        $this->audit('customer_wallet.admin_adjust', $entry, $actorId);
        return $entry;
    }

    /**
     * The single money-movement primitive. $deltaMinor is signed:
     * positive credits, negative debits. Returns the presented entry.
     *
     * @return array<string, mixed>
     */
    public function move(
        CommerceScope $scope,
        string $customerId,
        string $currency,
        int $deltaMinor,
        string $kind,
        string $idempotencyKey,
        string $actorType,
        ?string $actorId,
        string $reason,
        ?string $orderId,
        ?string $reference
    ): array {
        $currency = $this->currency($currency);
        if ($customerId === '') {
            throw new \InvalidArgumentException('Customer is required');
        }
        if ($deltaMinor === 0 || abs($deltaMinor) > Money::MAX_MINOR) {
            throw new \InvalidArgumentException('Amount must be a non-zero integer minor amount within limits');
        }
        $key = $this->idempotencyKey($idempotencyKey);

        $replay = $this->entryByKey($key);
        if ($replay !== null) {
            return $this->assertReplayMatches($replay, $scope, $customerId, $currency, $deltaMinor, $kind);
        }

        try {
            /** @var array<string, mixed> $entry */
            $entry = Database::transaction(function () use (
                $scope, $customerId, $currency, $deltaMinor, $kind, $key,
                $actorType, $actorId, $reason, $orderId, $reference
            ): array {
                // Re-check inside the transaction: a concurrent request
                // with the same key may have committed while we waited.
                $inside = $this->entryByKey($key);
                if ($inside !== null) {
                    return $this->assertReplayMatches($inside, $scope, $customerId, $currency, $deltaMinor, $kind);
                }
                $wallet = $this->ensureWallet($scope, $customerId, $currency);
                $walletId = Arr::requiredStr($wallet, 'id');
                $now = date('Y-m-d H:i:s');
                if ($deltaMinor > 0) {
                    // Cumulative cap: a balance may never exceed the
                    // core money ceiling, however many credits land.
                    $changed = $this->execute(
                        'UPDATE ext_customer_wallets SET balance_minor = balance_minor + ?, updated_at = ? '
                        . 'WHERE id = ? AND balance_minor <= ?',
                        [$deltaMinor, $now, $walletId, Money::MAX_MINOR - $deltaMinor]
                    );
                } else {
                    // Atomic anti-overdraft debit: the balance check and
                    // the subtraction are one statement, so two racing
                    // debits cannot both pass against the same funds.
                    $changed = $this->execute(
                        'UPDATE ext_customer_wallets SET balance_minor = balance_minor + ?, updated_at = ? '
                        . 'WHERE id = ? AND balance_minor >= ?',
                        [$deltaMinor, $now, $walletId, -$deltaMinor]
                    );
                }
                if ($changed !== 1) {
                    throw new \RuntimeException($deltaMinor > 0
                        ? 'Wallet balance would exceed the maximum stored-value limit'
                        : 'Insufficient wallet balance');
                }
                // Locking read on MySQL: a plain SELECT inside the
                // transaction can serve the pre-update snapshot
                // (REPEATABLE READ), which would stamp a stale
                // balance_after on the ledger entry.
                $lock = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? ' FOR UPDATE' : '';
                $fresh = $this->row(
                    'SELECT * FROM ext_customer_wallets WHERE id = ?' . $lock,
                    [$walletId]
                );
                if ($fresh === null) {
                    throw new \RuntimeException('Wallet lost during movement');
                }
                $balanceAfter = Arr::int($fresh, 'balance_minor');
                if ($balanceAfter < 0) {
                    throw new \RuntimeException('Wallet balance cannot be negative');
                }
                $row = [
                    'id' => Ids::new(),
                    'wallet_id' => $walletId,
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'customer_id' => $customerId,
                    'currency' => $currency,
                    'kind' => $kind,
                    'delta_minor' => $deltaMinor,
                    'balance_after_minor' => $balanceAfter,
                    'reason' => mb_substr(trim($reason), 0, 255),
                    'actor_type' => $actorType,
                    'actor_id' => $actorId,
                    'order_id' => $orderId,
                    'reference' => $reference,
                    'idempotency_key' => $key,
                    'created_at' => $now,
                ];
                Database::table('ext_customer_wallet_entries')->insert($row);
                return $row;
            });
        } catch (\Throwable $exception) {
            // Unique-key race: the winner committed its entry; our
            // transaction (including the balance update) rolled back.
            // Return the winner when it is the same movement.
            $winner = $this->entryByKey($key);
            if ($winner !== null) {
                return $this->assertReplayMatches($winner, $scope, $customerId, $currency, $deltaMinor, $kind);
            }
            throw $exception;
        }
        return $this->presentEntry($entry);
    }

    // ------------------------------------------------------------ tender selection

    /**
     * Select how much wallet money to apply to a cart at place time.
     * Nothing is debited here; the debit happens inside the order
     * transaction. The cart must be the caller's (claimed cart) or
     * proven by its access token (guest cart claimed at place time,
     * the LoyaltyPoints burn pattern). A cart claimed by another
     * customer is never selectable, token or not.
     *
     * @return array<string, mixed>
     */
    public function selectTender(
        CommerceScope $scope,
        string $customerId,
        string $cartId,
        ?string $cartToken,
        int $amountMinor
    ): array {
        $this->requireEnabled($scope);
        if ($amountMinor <= 0 || $amountMinor > Money::MAX_MINOR) {
            throw new \InvalidArgumentException('Wallet amount must be a positive integer minor amount');
        }
        $cart = $this->ownedCart($customerId, $cartId, $cartToken);
        $currency = $this->currency(Arr::str($cart, 'currency', 'VND'));
        if ($currency !== $this->currency($scope->currency)) {
            throw new \InvalidArgumentException('Cart currency does not match the wallet scope currency');
        }
        $balance = $this->balance($scope, $customerId, $currency);
        if ($balance <= 0) {
            throw new \InvalidArgumentException('Wallet balance is empty for this currency');
        }
        $settings = $this->settings($scope);
        if (!$settings['allow_partial'] && $amountMinor < $balance) {
            // Full-wallet-only shops: the selection is the whole balance
            // (still capped to the amount due at place time).
            $amountMinor = $balance;
        }
        if ($amountMinor > $balance) {
            throw new \InvalidArgumentException('Wallet amount exceeds the available balance');
        }
        $wallet = $this->findWallet($scope, $customerId, $currency);
        if ($wallet === null) {
            throw new \InvalidArgumentException('Wallet balance is empty for this currency');
        }
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + self::SELECTION_TTL_SECONDS);
        $existing = $this->tenderForCart($cartId);
        if ($existing !== null && Arr::str($existing, 'state') === 'applied') {
            throw new \InvalidArgumentException('This cart already paid with the wallet');
        }
        if ($existing !== null) {
            if (Arr::str($existing, 'customer_id') !== $customerId) {
                throw new \InvalidArgumentException('Cart does not belong to this customer');
            }
            $this->execute(
                'UPDATE ext_customer_wallet_tenders SET store_id = ?, channel_id = ?, wallet_id = ?, currency = ?, '
                . 'selected_minor = ?, applied_minor = 0, returned_minor = 0, state = ?, order_id = NULL, '
                . 'expires_at = ?, updated_at = ? WHERE id = ?',
                [
                    $scope->storeId, $scope->channelId, Arr::requiredStr($wallet, 'id'), $currency,
                    $amountMinor, 'selected', $expires, $now, Arr::requiredStr($existing, 'id'),
                ]
            );
        } else {
            try {
                Database::table('ext_customer_wallet_tenders')->insert(ExtensionScope::merge([
                    'id' => Ids::new(),
                    'cart_id' => $cartId,
                    'customer_id' => $customerId,
                    'wallet_id' => Arr::requiredStr($wallet, 'id'),
                    'currency' => $currency,
                    'selected_minor' => $amountMinor,
                    'applied_minor' => 0,
                    'returned_minor' => 0,
                    'state' => 'selected',
                    'order_id' => null,
                    'expires_at' => $expires,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $scope));
            } catch (\Throwable $exception) {
                // Concurrent select for the same cart won; re-read and
                // apply this selection on top of the winner's row.
                if ($this->tenderForCart($cartId) === null) {
                    throw new \RuntimeException('Wallet selection could not be recorded', 0, $exception);
                }
                return $this->selectTender($scope, $customerId, $cartId, $cartToken, $amountMinor);
            }
        }
        $selection = $this->selection($scope, $customerId, $cartId, $cartToken);
        if ($selection === null) {
            throw new \RuntimeException('Wallet selection could not be recorded');
        }
        return $selection;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function selection(CommerceScope $scope, string $customerId, string $cartId, ?string $cartToken): ?array
    {
        $this->ownedCart($customerId, $cartId, $cartToken);
        $tender = $this->tenderForCart($cartId);
        if ($tender === null || Arr::str($tender, 'customer_id') !== $customerId) {
            return null;
        }
        if (Arr::str($tender, 'store_id') !== $scope->storeId || Arr::str($tender, 'channel_id') !== $scope->channelId) {
            return null;
        }
        $currency = Arr::str($tender, 'currency');
        return $this->presentTender($tender) + [
            'balance_minor' => $this->balance($scope, $customerId, $currency),
            'settings' => $this->publicSettings($scope),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function releaseTender(CommerceScope $scope, string $customerId, string $cartId, ?string $cartToken): array
    {
        $this->ownedCart($customerId, $cartId, $cartToken);
        $tender = $this->tenderForCart($cartId);
        if ($tender !== null && Arr::str($tender, 'customer_id') === $customerId
            && Arr::str($tender, 'state') === 'selected') {
            $this->execute(
                'UPDATE ext_customer_wallet_tenders SET state = ?, updated_at = ? WHERE id = ? AND state = ?',
                ['released', date('Y-m-d H:i:s'), Arr::requiredStr($tender, 'id'), 'selected']
            );
        }
        return ['released' => true, 'cart_id' => $cartId];
    }

    // ------------------------------------------------------------ checkout tender

    /**
     * Place-time tender (CheckoutTender contract). Runs inside the
     * order transaction. Applies min(selected, balance, due): the
     * balance may have moved since selection, and capping (the gift
     * tender precedent) keeps the order placeable while the evidence
     * records the exact applied amount. A selection owned by a
     * different customer than the placing member is refused outright.
     *
     * @param array<string, mixed> $context
     * @return list<array{provider: string, amount_minor: int, currency: string, reference: string}>
     */
    public function applyTender(array $context): array
    {
        $cartId = Arr::str($context, 'cart_id');
        $orderId = Arr::str($context, 'order_id');
        $due = Arr::int($context, 'amount_due_minor');
        if ($cartId === '' || $orderId === '' || $due <= 0) {
            return [];
        }
        $tender = $this->tenderForCart($cartId);
        if ($tender === null) {
            return [];
        }
        if (Arr::str($tender, 'state') === 'applied') {
            // Transaction-retry replay: this place already debited.
            if (Arr::str($tender, 'order_id') === $orderId && Arr::int($tender, 'applied_minor') > 0) {
                return [[
                    'provider' => self::EXTENSION_ID,
                    'amount_minor' => Arr::int($tender, 'applied_minor'),
                    'currency' => Arr::str($tender, 'currency'),
                    'reference' => Arr::requiredStr($tender, 'id'),
                ]];
            }
            return [];
        }
        if (Arr::str($tender, 'state') !== 'selected') {
            return [];
        }
        $expires = Arr::nullableStr($tender, 'expires_at');
        if ($expires !== null && strtotime($expires) < time()) {
            $this->execute(
                'UPDATE ext_customer_wallet_tenders SET state = ?, updated_at = ? WHERE id = ? AND state = ?',
                ['expired', date('Y-m-d H:i:s'), Arr::requiredStr($tender, 'id'), 'selected']
            );
            throw new \RuntimeException('Wallet selection expired; please review your wallet amount and try again');
        }
        $scope = $this->scopeFromContext($context, Arr::str($tender, 'currency'));
        if (Arr::str($tender, 'store_id') !== $scope->storeId || Arr::str($tender, 'channel_id') !== $scope->channelId) {
            throw new \RuntimeException('Wallet selection belongs to another store or channel');
        }
        if (!$this->settings($scope)['enabled'] || !$this->isLifecycleEnabled()) {
            throw new \RuntimeException('Customer wallet is not enabled for this store');
        }
        $currency = $this->currency(Arr::str($context, 'currency', 'VND'));
        if (Arr::str($tender, 'currency') !== $currency) {
            throw new \RuntimeException('Wallet currency does not match the order currency');
        }
        $customerId = Arr::requiredStr($tender, 'customer_id');
        $placing = Arr::nullableStr($context, 'customer_id');
        if ($placing === null || $placing === '') {
            $placing = Arr::nullableStr($context, 'cart_customer_id');
        }
        if ($placing === null || $placing === '') {
            throw new \RuntimeException('Wallet payment requires a signed-in customer');
        }
        $resolved = $this->engagement()->resolveCustomerId($placing);
        if ($resolved !== $customerId) {
            throw new \RuntimeException('Wallet selection belongs to another customer');
        }
        $balance = $this->balance($scope, $customerId, $currency);
        $selected = Arr::int($tender, 'selected_minor');
        if ($balance < $selected && $balance < $due) {
            // The balance moved since selection: applying less would
            // silently raise the card/COD remainder above the amount
            // the shopper confirmed. Fail loud, like expiry.
            throw new \RuntimeException('Wallet balance changed since selection; please review your wallet amount and try again');
        }
        $applied = min($selected, $balance, $due);
        if ($applied <= 0) {
            throw new \RuntimeException('Wallet balance no longer covers the selected amount');
        }
        // Order-bound key: the place idempotency key is client-chosen
        // and may be reused across carts/orders; the order id cannot.
        $this->move(
            $scope, $customerId, $currency, -$applied, self::KIND_ORDER_PAYMENT,
            'wallet-tender:' . $orderId, 'customer', $customerId,
            'Wallet payment for order', $orderId, Arr::requiredStr($tender, 'id')
        );
        $changed = $this->execute(
            'UPDATE ext_customer_wallet_tenders SET state = ?, applied_minor = ?, order_id = ?, updated_at = ? '
            . 'WHERE id = ? AND state = ?',
            ['applied', $applied, $orderId, date('Y-m-d H:i:s'), Arr::requiredStr($tender, 'id'), 'selected']
        );
        if ($changed !== 1) {
            throw new \RuntimeException('Wallet selection was already used');
        }
        return [[
            'provider' => self::EXTENSION_ID,
            'amount_minor' => $applied,
            'currency' => $currency,
            'reference' => Arr::requiredStr($tender, 'id'),
        ]];
    }

    /**
     * Authorization failed after the order transaction committed:
     * return the applied wallet money exactly once.
     *
     * @param array<string, mixed> $context
     */
    public function rollbackTender(array $context): void
    {
        $orderId = Arr::str($context, 'order_id');
        if ($orderId === '') {
            return;
        }
        $tender = $this->tenderForOrder($orderId);
        if ($tender === null || Arr::str($tender, 'state') !== 'applied') {
            return;
        }
        $applied = Arr::int($tender, 'applied_minor');
        $returned = Arr::int($tender, 'returned_minor');
        $outstanding = $applied - $returned;
        if ($outstanding <= 0) {
            return;
        }
        $scope = new CommerceScope(
            Arr::requiredStr($tender, 'store_id'),
            Arr::requiredStr($tender, 'channel_id'),
            'en',
            Arr::requiredStr($tender, 'currency')
        );
        Database::transaction(function () use ($tender, $scope, $outstanding, $orderId): void {
            // Claim first: only the rollback that flips applied ->
            // released credits, even if a retry carries a different
            // place idempotency key.
            $claimed = $this->execute(
                'UPDATE ext_customer_wallet_tenders SET state = ?, returned_minor = applied_minor, updated_at = ? '
                . 'WHERE id = ? AND state = ?',
                ['released', date('Y-m-d H:i:s'), Arr::requiredStr($tender, 'id'), 'applied']
            );
            if ($claimed !== 1) {
                return;
            }
            $this->move(
                $scope, Arr::requiredStr($tender, 'customer_id'), Arr::requiredStr($tender, 'currency'),
                $outstanding, self::KIND_TENDER_ROLLBACK,
                'wallet-tender-rollback:' . $orderId, 'system', null,
                'Wallet payment returned: order authorization failed', $orderId,
                Arr::requiredStr($tender, 'id')
            );
        });
    }

    // ------------------------------------------------------------ refund / cancel return

    /**
     * order.refunded listener payload.
     * @param array<string, mixed> $payload
     */
    public function onOrderRefunded(array $payload): void
    {
        $orderId = Arr::str($payload, 'order_id');
        if ($orderId !== '') {
            $this->returnForOrder($orderId, self::KIND_REFUND_RETURN);
        }
    }

    /**
     * order.transitioned listener payload.
     * @param array<string, mixed> $payload
     */
    public function onOrderTransitioned(array $payload): void
    {
        $to = Arr::str($payload, 'to');
        $orderId = Arr::str($payload, 'order_id');
        if ($orderId === '') {
            return;
        }
        if ($to === 'cancelled' || $to === 'failed') {
            $this->returnForOrder($orderId, self::KIND_CANCEL_RETURN);
        } elseif ($to === 'refunded' || $to === 'partially_refunded') {
            // Covers refund-to-credit, which transitions without
            // emitting order.refunded. Cumulative targeting makes the
            // double signal (event + transition) return money once.
            $this->returnForOrder($orderId, self::KIND_REFUND_RETURN);
        }
    }

    /**
     * Return wallet money for an order, cumulatively and exactly once.
     *
     * The wallet tender reduced the order grand total, so core refunds
     * only ever cover the remaining amount due. Policy: the wallet
     * portion returns in the same proportion as the refunded share of
     * the amount due; a full refund, refund-to-credit completion,
     * cancellation or failure returns everything still outstanding.
     * Desired cumulative return is recomputed from core state on every
     * signal and only the delta is credited, keyed by the desired
     * total, so duplicate/replayed signals cannot double-credit.
     *
     * @return array<string, mixed>|null
     */
    public function returnForOrder(string $orderId, string $kind): ?array
    {
        // No lifecycle/settings gate: money already taken must come
        // back even if the merchant disabled the wallet meanwhile.
        // (Listeners unregister on disable; the boot sweep catches up
        // on re-enable, and this stays callable throughout.)
        $tender = $this->tenderForOrder($orderId);
        if ($tender === null || Arr::str($tender, 'state') !== 'applied') {
            return null;
        }
        $applied = Arr::int($tender, 'applied_minor');
        if ($applied <= 0) {
            return null;
        }
        $order = Order::query()->where('id', $orderId)->first();
        if ($order === null) {
            return null;
        }
        $orderData = Arr::row($order);
        $state = Arr::str($orderData, 'state');
        $grandTotal = Arr::int($orderData, 'grand_total_minor');
        if (in_array($state, ['cancelled', 'failed', 'refunded'], true) || $kind === self::KIND_CANCEL_RETURN) {
            $desired = $applied;
        } elseif ($grandTotal > 0) {
            $refunded = $this->refundedTotal($orderId);
            $desired = Money::ratio($applied, min($refunded, $grandTotal), $grandTotal);
        } else {
            // Wallet covered the whole order (grand total 0): any
            // refund signal means the full tender comes back.
            $desired = $applied;
        }
        $desired = min($desired, $applied);
        $already = Arr::int($tender, 'returned_minor');
        if ($desired <= $already) {
            return null;
        }
        $delta = $desired - $already;
        $scope = new CommerceScope(
            Arr::requiredStr($tender, 'store_id'),
            Arr::requiredStr($tender, 'channel_id'),
            'en',
            Arr::requiredStr($tender, 'currency')
        );
        try {
            /** @var array<string, mixed> $entry */
            $entry = Database::transaction(function () use ($tender, $scope, $delta, $desired, $already, $orderId, $kind): array {
            // Claim the cumulative target first, from the exact value
            // the delta was computed against: a concurrent signal that
            // already advanced returned_minor (even to a smaller
            // target) makes this claim fail instead of crediting a
            // stale delta on top of theirs.
            $claimed = $this->execute(
                'UPDATE ext_customer_wallet_tenders SET returned_minor = ?, updated_at = ? '
                . 'WHERE id = ? AND returned_minor = ?',
                [$desired, date('Y-m-d H:i:s'), Arr::requiredStr($tender, 'id'), $already]
            );
            if ($claimed !== 1) {
                throw new \RuntimeException('Wallet return already claimed');
            }
            return $this->move(
                $scope, Arr::requiredStr($tender, 'customer_id'), Arr::requiredStr($tender, 'currency'),
                $delta, $kind,
                'wallet-return:' . $orderId . ':' . $desired, 'system', null,
                $kind === self::KIND_CANCEL_RETURN
                    ? 'Wallet payment returned: order cancelled'
                    : 'Wallet payment returned: order refunded',
                $orderId, Arr::requiredStr($tender, 'id')
                );
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() === 'Wallet return already claimed') {
                // A concurrent signal advanced the cumulative target;
                // it credited its delta, and the next signal recomputes
                // from core state. Never credit a stale delta.
                return null;
            }
            throw $exception;
        }
        return $entry;
    }

    /**
     * credit_memo.issued listener payload: a credit-memo refund is a
     * settled core refund (state done) that never emits
     * order.refunded, so the wallet portion returns here.
     * @param array<string, mixed> $payload
     */
    public function onCreditMemoIssued(array $payload): void
    {
        $orderId = Arr::str($payload, 'order_id');
        if ($orderId !== '') {
            $this->returnForOrder($orderId, self::KIND_REFUND_RETURN);
        }
    }

    /**
     * refund.completed listener payload (RMA approveRefund): the
     * provider refund settled without a core refunds row or order
     * transition, so the proportional wallet share returns against
     * this signal, keyed by the return id exactly once.
     * @param array<string, mixed> $payload
     */
    public function onRefundCompleted(array $payload): void
    {
        $orderId = Arr::str($payload, 'order_id');
        $returnId = Arr::str($payload, 'return_id');
        $amount = Arr::int($payload, 'amount_minor');
        if ($orderId === '' || $returnId === '' || $amount <= 0) {
            return;
        }
        $this->returnForExternalRefund($orderId, $amount, 'wallet-return-rma:' . $returnId);
    }

    /**
     * Proportional return for a settled refund that core does not
     * record in the refunds table (RMA). Idempotent by $sourceKey:
     * a replayed signal credits nothing, and the cumulative claim
     * keeps concurrent signals from over-returning.
     *
     * @return array<string, mixed>|null
     */
    public function returnForExternalRefund(string $orderId, int $amountMinor, string $sourceKey): ?array
    {
        if ($amountMinor <= 0 || $this->entryByKey($sourceKey) !== null) {
            return null;
        }
        $tender = $this->tenderForOrder($orderId);
        if ($tender === null || Arr::str($tender, 'state') !== 'applied') {
            return null;
        }
        $applied = Arr::int($tender, 'applied_minor');
        $already = Arr::int($tender, 'returned_minor');
        if ($applied <= 0 || $already >= $applied) {
            return null;
        }
        $order = Order::query()->where('id', $orderId)->first();
        $grandTotal = $order === null ? 0 : Arr::int(Arr::row($order), 'grand_total_minor');
        $share = $grandTotal > 0
            ? Money::ratio($applied, min($amountMinor, $grandTotal), $grandTotal)
            : $applied - $already;
        $delta = min($share, $applied - $already);
        if ($delta <= 0) {
            return null;
        }
        $desired = $already + $delta;
        $scope = new CommerceScope(
            Arr::requiredStr($tender, 'store_id'),
            Arr::requiredStr($tender, 'channel_id'),
            'en',
            Arr::requiredStr($tender, 'currency')
        );
        try {
            /** @var array<string, mixed> $entry */
            $entry = Database::transaction(function () use ($tender, $scope, $delta, $desired, $already, $orderId, $sourceKey): array {
                $claimed = $this->execute(
                    'UPDATE ext_customer_wallet_tenders SET returned_minor = ?, updated_at = ? '
                    . 'WHERE id = ? AND returned_minor = ?',
                    [$desired, date('Y-m-d H:i:s'), Arr::requiredStr($tender, 'id'), $already]
                );
                if ($claimed !== 1) {
                    throw new \RuntimeException('Wallet return already claimed');
                }
                return $this->move(
                    $scope, Arr::requiredStr($tender, 'customer_id'), Arr::requiredStr($tender, 'currency'),
                    $delta, self::KIND_REFUND_RETURN, $sourceKey, 'system', null,
                    'Wallet payment returned: return refunded',
                    $orderId, Arr::requiredStr($tender, 'id')
                );
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() === 'Wallet return already claimed') {
                return null;
            }
            throw $exception;
        }
        return $entry;
    }

    /**
     * Enable/boot catch-up sweep (GiftCards precedent): refunds,
     * cancellations and RMA returns that settled while the extension
     * was disabled (listeners unregistered) return their wallet money
     * here. Bounded, idempotent via the cumulative claim, best-effort
     * per tender. $force is for boot(), which the lifecycle service
     * calls before flipping the state row to enabled.
     *
     * @return array{checked: int, returned: int}
     */
    public function sweepOutstandingReturns(bool $force = false): array
    {
        if (!$force && !$this->isLifecycleEnabled()) {
            return ['checked' => 0, 'returned' => 0];
        }
        try {
            $candidates = $this->rows(
                'SELECT t.order_id AS order_id, o.state AS order_state '
                . 'FROM ext_customer_wallet_tenders t JOIN orders o ON o.id = t.order_id '
                . "WHERE t.state = 'applied' AND t.returned_minor < t.applied_minor AND t.order_id IS NOT NULL "
                . "AND (o.state IN ('cancelled', 'failed', 'refunded', 'partially_refunded') "
                . "OR EXISTS (SELECT 1 FROM refunds r WHERE r.order_id = t.order_id AND r.state = 'done')) "
                . 'ORDER BY t.updated_at ASC LIMIT 50'
            );
        } catch (\Throwable) {
            return ['checked' => 0, 'returned' => 0];
        }
        $returned = 0;
        foreach ($candidates as $candidate) {
            $orderId = Arr::str($candidate, 'order_id');
            if ($orderId === '') {
                continue;
            }
            try {
                $kind = in_array(Arr::str($candidate, 'order_state'), ['cancelled', 'failed'], true)
                    ? self::KIND_CANCEL_RETURN : self::KIND_REFUND_RETURN;
                if ($this->returnForOrder($orderId, $kind) !== null) {
                    $returned++;
                }
            } catch (\Throwable $exception) {
                error_log('[customer-wallet] return sweep failed for order ' . $orderId . ': ' . $exception->getMessage());
            }
        }
        // RMA refunds settled while disabled: durable in return_requests.
        try {
            $rma = $this->rows(
                'SELECT rr.id AS return_id, rr.order_id AS order_id, rr.refund_amount_minor AS amount_minor '
                . 'FROM return_requests rr '
                . 'JOIN ext_customer_wallet_tenders t ON t.order_id = rr.order_id '
                . "WHERE rr.refund_state = 'succeeded' AND t.state = 'applied' "
                . 'AND t.returned_minor < t.applied_minor ORDER BY rr.id ASC LIMIT 50'
            );
        } catch (\Throwable) {
            $rma = [];
        }
        foreach ($rma as $row) {
            try {
                $entry = $this->returnForExternalRefund(
                    Arr::str($row, 'order_id'),
                    Arr::int($row, 'amount_minor'),
                    'wallet-return-rma:' . Arr::str($row, 'return_id')
                );
                if ($entry !== null) {
                    $returned++;
                }
            } catch (\Throwable $exception) {
                error_log('[customer-wallet] RMA return sweep failed: ' . $exception->getMessage());
            }
        }
        return ['checked' => count($candidates) + count($rma), 'returned' => $returned];
    }

    // ------------------------------------------------------------ admin reads

    /**
     * @return array<string, mixed>
     */
    public function overview(CommerceScope $scope): array
    {
        $totals = $this->rows(
            'SELECT currency, COUNT(*) AS wallets, COALESCE(SUM(balance_minor), 0) AS liability_minor '
            . 'FROM ext_customer_wallets WHERE store_id = ? AND channel_id = ? GROUP BY currency ORDER BY currency ASC',
            [$scope->storeId, $scope->channelId]
        );
        $recent = $this->rows(
            'SELECT * FROM ext_customer_wallet_entries WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT 20',
            [$scope->storeId, $scope->channelId]
        );
        return [
            'settings' => $this->settings($scope),
            'totals' => array_map(static fn (array $row): array => [
                'currency' => Arr::str($row, 'currency'),
                'wallets' => Arr::int($row, 'wallets'),
                'liability_minor' => Arr::int($row, 'liability_minor'),
            ], $totals),
            'recent_entries' => array_map(fn (array $row): array => $this->presentEntry($row), $recent),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function adminWallets(CommerceScope $scope, string $search = '', int $limit = 50, int $offset = 0): array
    {
        $limit = min(max($limit, 1), 100);
        $offset = max($offset, 0);
        $params = [$scope->storeId, $scope->channelId];
        $where = 'w.store_id = ? AND w.channel_id = ?';
        $search = trim($search);
        if ($search !== '') {
            $where .= " AND (w.customer_id LIKE ? ESCAPE '!' OR c.email LIKE ? ESCAPE '!' OR c.name LIKE ? ESCAPE '!')";
            $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $from = 'FROM ext_customer_wallets w LEFT JOIN customers c ON c.id = w.customer_id WHERE ' . $where;
        $count = $this->row('SELECT COUNT(*) AS total ' . $from, $params);
        $wallets = $this->rows(
            'SELECT w.*, c.email AS customer_email, c.name AS customer_name ' . $from
            . ' ORDER BY w.updated_at DESC, w.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );
        return [
            'wallets' => array_map(fn (array $row): array => $this->presentWallet($row), $wallets),
            'total' => $count === null ? 0 : Arr::int($count, 'total'),
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function adminWallet(CommerceScope $scope, string $walletId, int $limit = 50, int $offset = 0): array
    {
        $wallet = $this->row(
            'SELECT * FROM ext_customer_wallets WHERE id = ? AND store_id = ? AND channel_id = ?',
            [$walletId, $scope->storeId, $scope->channelId]
        );
        if ($wallet === null) {
            throw new \RuntimeException('Wallet not found');
        }
        $limit = min(max($limit, 1), 100);
        $offset = max($offset, 0);
        $entries = $this->rows(
            'SELECT * FROM ext_customer_wallet_entries WHERE wallet_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$walletId]
        );
        $sum = $this->row(
            'SELECT COALESCE(SUM(delta_minor), 0) AS ledger_sum FROM ext_customer_wallet_entries WHERE wallet_id = ?',
            [$walletId]
        );
        return [
            'wallet' => $this->presentWallet($wallet),
            'entries' => array_map(fn (array $row): array => $this->presentEntry($row), $entries),
            // Reconciliation proof for the admin: ledger sum must equal
            // the cached balance; the UI surfaces any drift loudly.
            'ledger_sum_minor' => $sum === null ? 0 : Arr::int($sum, 'ledger_sum'),
            'balanced' => $sum !== null && Arr::int($sum, 'ledger_sum') === Arr::int($wallet, 'balance_minor'),
        ];
    }

    // ------------------------------------------------------------ identity

    /**
     * Resolve the signed-in customer for a request (LoyaltyPoints
     * pattern: email from the auth user, self-healing registration).
     *
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>|null
     */
    public function customerForUser(?array $user): ?array
    {
        $email = is_string($user['email'] ?? null) ? (string) $user['email'] : '';
        if ($email === '') {
            return null;
        }
        $customer = $this->customerCommerce()->customerForEmail($email);
        if ($customer !== null) {
            return $customer;
        }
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

    public function isLifecycleEnabled(): bool
    {
        try {
            $row = ExtensionModel::query()->where('id', self::EXTENSION_ID)->first();
            if ($row === null) {
                return false;
            }
            return Arr::str(Arr::row($row), 'state') === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }

    // ------------------------------------------------------------ internals

    /**
     * Staff movements must land on a real customer: accept the
     * customer-profile id or the customer's email (the admin UI
     * offers both), refuse anything else instead of creating a
     * ghost liability no shopper can ever spend.
     */
    private function resolveAdminCustomer(string $customerId): string
    {
        $customerId = trim($customerId);
        if ($customerId === '') {
            throw new \InvalidArgumentException('Customer is required');
        }
        if (str_contains($customerId, '@')) {
            $row = $this->row(
                'SELECT id FROM customers WHERE LOWER(email) = ?',
                [strtolower($customerId)]
            );
            if ($row === null) {
                throw new \InvalidArgumentException('Customer not found for that email');
            }
            return Arr::requiredStr($row, 'id');
        }
        $row = $this->row('SELECT id FROM customers WHERE id = ?', [$customerId]);
        if ($row === null) {
            throw new \InvalidArgumentException('Customer not found');
        }
        return $customerId;
    }

    private function requireEnabled(CommerceScope $scope): void
    {
        if (!$this->isLifecycleEnabled() || !$this->settings($scope)['enabled']) {
            throw new \InvalidArgumentException('Customer wallet is not enabled for this store');
        }
    }

    private function requireReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A reason is required for wallet money movements by staff');
        }
    }

    private function currency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('Currency is invalid');
        }
        return $currency;
    }

    private function idempotencyKey(string $key): string
    {
        $key = trim($key);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$/', $key) !== 1) {
            throw new \InvalidArgumentException('A valid Idempotency-Key is required');
        }
        return $key;
    }

    private function boolValue(mixed $value, string $key): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }
        throw new \InvalidArgumentException($key . ' must be a boolean');
    }

    /**
     * @param array<string, mixed> $replay
     * @return array<string, mixed>
     */
    private function assertReplayMatches(
        array $replay,
        CommerceScope $scope,
        string $customerId,
        string $currency,
        int $deltaMinor,
        string $kind
    ): array {
        if (Arr::str($replay, 'store_id') !== $scope->storeId
            || Arr::str($replay, 'channel_id') !== $scope->channelId
            || Arr::str($replay, 'customer_id') !== $customerId
            || Arr::str($replay, 'currency') !== $currency
            || Arr::int($replay, 'delta_minor') !== $deltaMinor
            || Arr::str($replay, 'kind') !== $kind) {
            throw new \InvalidArgumentException('Idempotency key was already used for a different wallet movement');
        }
        return $this->presentEntry($replay);
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureWallet(CommerceScope $scope, string $customerId, string $currency): array
    {
        $wallet = $this->findWallet($scope, $customerId, $currency);
        if ($wallet !== null) {
            return $wallet;
        }
        $now = date('Y-m-d H:i:s');
        try {
            Database::table('ext_customer_wallets')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'customer_id' => $customerId,
                'currency' => $currency,
                'balance_minor' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            $wallet = $this->findWallet($scope, $customerId, $currency);
            if ($wallet === null) {
                throw new \RuntimeException('Wallet could not be created', 0, $exception);
            }
            return $wallet;
        }
        $wallet = $this->findWallet($scope, $customerId, $currency);
        if ($wallet === null) {
            throw new \RuntimeException('Wallet could not be created');
        }
        return $wallet;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findWallet(CommerceScope $scope, string $customerId, string $currency): ?array
    {
        return $this->row(
            'SELECT * FROM ext_customer_wallets WHERE store_id = ? AND channel_id = ? AND customer_id = ? AND currency = ?',
            [$scope->storeId, $scope->channelId, $customerId, $currency]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSettings(CommerceScope $scope): ?array
    {
        try {
            return $this->row(
                'SELECT * FROM ext_customer_wallet_settings WHERE store_id = ? AND channel_id = ?',
                [$scope->storeId, $scope->channelId]
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entryByKey(string $key): ?array
    {
        return $this->row(
            'SELECT * FROM ext_customer_wallet_entries WHERE idempotency_key = ?',
            [$key]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tenderForCart(string $cartId): ?array
    {
        return $this->row('SELECT * FROM ext_customer_wallet_tenders WHERE cart_id = ?', [$cartId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tenderForOrder(string $orderId): ?array
    {
        return $this->row('SELECT * FROM ext_customer_wallet_tenders WHERE order_id = ?', [$orderId]);
    }

    /**
     * Cart ownership gate shared by select/selection/release.
     *
     * @return array<string, mixed> cart row
     */
    private function ownedCart(string $customerId, string $cartId, ?string $cartToken): array
    {
        $cart = Cart::query()->where('id', $cartId)->first();
        if ($cart === null) {
            throw new \InvalidArgumentException('Cart not found');
        }
        $data = Arr::row($cart);
        $owner = Arr::str($data, 'customer_id');
        if ($owner !== $customerId) {
            // Claimed carts may carry the auth user id instead of the
            // customer-profile id (member attribution); resolve both
            // identities to the profile before refusing.
            $resolvedOwner = null;
            if ($owner !== '') {
                try {
                    $resolvedOwner = $this->engagement()->resolveCustomerId($owner);
                } catch (\Throwable) {
                    $resolvedOwner = null;
                }
            }
            if ($resolvedOwner !== $customerId
                && ($owner !== '' || $cartToken === null || $cartToken === ''
                    || !$this->carts()->owns($cartId, $cartToken))) {
                throw new \InvalidArgumentException('Cart does not belong to this customer');
            }
        }
        if (Arr::str($data, 'state') !== 'open') {
            throw new \InvalidArgumentException('Cart is no longer open');
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function scopeFromContext(array $context, string $fallbackCurrency): CommerceScope
    {
        $scope = is_array($context['scope'] ?? null) ? Arr::row($context['scope']) : [];
        $store = Arr::str($scope, 'store_id');
        $channel = Arr::str($scope, 'channel_id');
        return new CommerceScope(
            $store !== '' ? $store : CommerceScope::DEFAULT_STORE_ID,
            $channel !== '' ? $channel : CommerceScope::DEFAULT_CHANNEL_ID,
            'en',
            $fallbackCurrency !== '' ? $fallbackCurrency : 'VND'
        );
    }

    private function refundedTotal(string $orderId): int
    {
        $row = $this->row(
            // Only settled refunds count: credit-memo refunds sit in
            // pending/failed states that must never return wallet money.
            'SELECT COALESCE(SUM(amount_minor), 0) AS total FROM refunds WHERE order_id = ? AND state = ?',
            [$orderId, 'done']
        );
        return $row === null ? 0 : Arr::int($row, 'total');
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function audit(string $action, array $entry, string $actorId): void
    {
        try {
            Audit::log($action, [
                'entry_id' => Arr::str($entry, 'id'),
                'customer_id' => Arr::str($entry, 'customer_id'),
                'currency' => Arr::str($entry, 'currency'),
                'delta_minor' => Arr::int($entry, 'delta_minor'),
                'actor_id' => $actorId,
                'reason' => Arr::str($entry, 'reason'),
            ]);
        } catch (\Throwable) {
            // The ledger entry itself is the audit trail; the core audit
            // log is a second copy and must not fail the money movement
            // after it committed.
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentWallet(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'customer_id' => Arr::str($row, 'customer_id'),
            'customer_email' => Arr::nullableStr($row, 'customer_email'),
            'customer_name' => Arr::nullableStr($row, 'customer_name'),
            'currency' => Arr::str($row, 'currency'),
            'balance_minor' => Arr::int($row, 'balance_minor'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentEntry(array $row, bool $forCustomer = false): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'wallet_id' => Arr::str($row, 'wallet_id'),
            'customer_id' => Arr::str($row, 'customer_id'),
            'currency' => Arr::str($row, 'currency'),
            'kind' => Arr::str($row, 'kind'),
            'delta_minor' => Arr::int($row, 'delta_minor'),
            'balance_after_minor' => Arr::int($row, 'balance_after_minor'),
            'reason' => Arr::str($row, 'reason'),
            'actor_type' => Arr::str($row, 'actor_type'),
            // Staff identity (email) is never exposed to the customer.
            'actor_id' => $forCustomer ? null : Arr::nullableStr($row, 'actor_id'),
            'order_id' => Arr::nullableStr($row, 'order_id'),
            'reference' => $forCustomer ? null : Arr::nullableStr($row, 'reference'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentTender(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'cart_id' => Arr::str($row, 'cart_id'),
            'customer_id' => Arr::str($row, 'customer_id'),
            'currency' => Arr::str($row, 'currency'),
            'selected_minor' => Arr::int($row, 'selected_minor'),
            'applied_minor' => Arr::int($row, 'applied_minor'),
            'returned_minor' => Arr::int($row, 'returned_minor'),
            'state' => Arr::str($row, 'state'),
            'order_id' => Arr::nullableStr($row, 'order_id'),
            'expires_at' => Arr::nullableStr($row, 'expires_at'),
        ];
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $result = [];
        foreach (Database::select($sql, $params) as $row) {
            $result[] = Arr::row($row);
        }
        return $result;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    /**
     * @param list<mixed> $params
     */
    private function execute(string $sql, array $params): int
    {
        $statement = Database::connection()->prepare($sql);
        if (!$statement instanceof \PDOStatement) {
            throw new \RuntimeException('Wallet statement could not be prepared');
        }
        $statement->execute($params);
        return $statement->rowCount();
    }

    private function engagement(): CustomerEngagementService
    {
        if ($this->engagement !== null) {
            return $this->engagement;
        }
        $resolved = Container::getInstance()->make(CustomerEngagementService::class);
        if (!$resolved instanceof CustomerEngagementService) {
            throw new \RuntimeException('Customer engagement service is unavailable');
        }
        return $resolved;
    }

    private function customerCommerce(): CustomerCommerceService
    {
        if ($this->customerCommerce !== null) {
            return $this->customerCommerce;
        }
        $resolved = Container::getInstance()->make(CustomerCommerceService::class);
        if (!$resolved instanceof CustomerCommerceService) {
            throw new \RuntimeException('Customer commerce service is unavailable');
        }
        return $resolved;
    }

    private function carts(): CartService
    {
        if ($this->cartService !== null) {
            return $this->cartService;
        }
        $resolved = Container::getInstance()->make(CartService::class);
        if (!$resolved instanceof CartService) {
            throw new \RuntimeException('Cart service is unavailable');
        }
        return $resolved;
    }
}
