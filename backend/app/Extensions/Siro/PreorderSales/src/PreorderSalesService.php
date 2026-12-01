<?php

declare(strict_types=1);

namespace App\Extensions\Siro\PreorderSales;

use App\Modules\Cart\Application\CartService;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Preorder\Application\PreorderQueueSequence;
use App\Modules\Preorder\Application\PreorderScheduledScan;
use App\Modules\Shared\Hooks\HookDecision;
use App\Repositories\CartRepository;
use App\Repositories\OrderRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Schema;

/**
 * Free Pre-order Sales (siro/preorder-sales).
 *
 * Preorder-only: a shopper pays full price today for a future-stock
 * product with a merchant-stated expected date. A preorder line is a
 * normal order line (D1) plus a queue claim in `ext_preorder_queue`;
 * there is never a core `reservations` row for a preorder line (D2),
 * allocation is strict FIFO, whole-line, no skipping (D3), and the
 * expected date is merchant-entered, never derived (D4). Money moves
 * only through the one core payment path (D5); mixed carts ship when
 * whole (D6); a line converts to normal when stock arrives mid-cart (D7).
 *
 * Reads use `Database::select()` (never `Database::first()` — the
 * platform PLATFORM-BUG-1: a leftover active statement breaks
 * SQLITE_LOCKED on DROP TABLE during uninstall-with-remove-data).
 */
final class PreorderSalesService
{
    public const EXTENSION_ID = 'siro/preorder-sales';

    public const SCOPE_STORE_ID = 'default';
    public const SCOPE_CHANNEL_ID = 'web';

    /** @var array<string, array<string, mixed>|null> Per-request window cache, keyed store|channel|variant. */
    private static array $windowCache = [];

    private ?CustomerEngagementService $engagement = null;

    public static function clearWindowCache(): void
    {
        self::$windowCache = [];
    }

    public static function storefrontBaseUrl(): string
    {
        $url = trim((string) (Env::get('STOREFRONT_URL', '') !== '' ? Env::get('STOREFRONT_URL', '') : Env::get('APP_URL', 'https://ecommerce.sirophp.com')));
        return rtrim($url, '/') ?: 'https://ecommerce.sirophp.com';
    }

    public static function orderUrl(string $orderId, ?string $guestToken): string
    {
        $url = self::storefrontBaseUrl() . '/order-result?order=' . rawurlencode($orderId);
        if ($guestToken !== null && $guestToken !== '') $url .= '&guest_token=' . rawurlencode($guestToken);
        return $url;
    }

    /**
     * Order URL for a LATER (post-placement) preorder mail
     * (`preorder.date_changed`, `preorder.ready`, `preorder.cancelled`).
     * Guest orders get a token minted through core's recovery flow
     * (OrderRepository::recoverGuestAccess): the raw token is never
     * stored — core keeps only a sha256 hash in `guest_order_access`
     * — so the token from the place response cannot be recovered
     * later, and the `orders.guest_access_token` column is always NULL
     * (core strips it on create). Minting APPENDS a row — it never
     * rotates: the place-response token and every older mailed token
     * keep working until they expire (7 days, same as the place
     * token), so the link in an old mail no longer dies. Member orders
     * need no token (session auth) and never mint one.
     *
     * The mint runs in the ORDER's own scope (store/channel/tenant/
     * seller/site read off the order row): an admin-scope mint returns
     * null whenever the admin scope differs from the order scope
     * (multi-tenant), and that used to degrade to a bare token-less
     * URL — a link that always 403s for a guest. A mint failure now
     * retries once and then returns '' (the mail templates omit the
     * link line entirely for an empty order_url), so a mail NEVER
     * carries a bare URL. The failure is logged.
     *
     * Deliberately NOT used for `preorder.confirmed`: that mail is built
     * inside the synchronous `order.placed` listener, before the place
     * response hands the buyer the original token (PlaceOrderService
     * emits, then returns `guest_access_token`) — minting there would
     * invalidate the token the storefront is about to use. The confirmed
     * mail therefore keeps the plain URL; the buyer is in-session with
     * the working token at that moment.
     * @param array<string, mixed> $order
     */
    private function guestOrderUrl(array $order): string
    {
        $orderId = Arr::str($order, 'id');
        if ($orderId === '') return '';
        $customerId = Arr::nullableStr($order, 'customer_id');
        if ($customerId !== null && $customerId !== '') return self::orderUrl($orderId, null);
        $email = Arr::nullableStr($order, 'guest_email');
        $number = Arr::nullableStr($order, 'number');
        if ($email === null || $email === '' || $number === null || $number === '') {
            error_log('[preorder-sales] guest order link skipped for order ' . $orderId . ': guest email/number missing');
            return '';
        }
        $mintScope = new CommerceScope(
            Arr::str($order, 'store_id', 'default') !== '' ? Arr::str($order, 'store_id', 'default') : 'default',
            Arr::str($order, 'channel_id', 'web') !== '' ? Arr::str($order, 'channel_id', 'web') : 'web',
            'en',
            'VND',
            Arr::nullableStr($order, 'tenant_id'),
            Arr::nullableStr($order, 'seller_id'),
            Arr::nullableStr($order, 'site_id')
        );
        $access = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $access = (new OrderRepository())->recoverGuestAccess($number, $email, $mintScope);
                break;
            } catch (\Throwable $exception) {
                error_log('[preorder-sales] guest order link mint failed for order ' . $orderId . ' (attempt ' . ($attempt + 1) . ' of 2): ' . $exception->getMessage());
            }
        }
        if ($access === null) {
            error_log('[preorder-sales] guest order link skipped for order ' . $orderId . ': token mint returned no access');
            return '';
        }
        return self::orderUrl($orderId, Arr::str($access, 'token'));
    }

    // ------------------------------------------------------------ scope

    public function tablesPresent(): bool
    {
        foreach (['ext_preorder_windows', 'ext_preorder_cart_intents', 'ext_preorder_queue', 'ext_preorder_date_history', 'ext_preorder_allocation_log', 'ext_preorder_settings'] as $table) {
            if (!Schema::hasTable($table)) return false;
        }
        return true;
    }

    /** @return array{store_id: string, channel_id: string} */
    public static function defaultScope(): array
    {
        return ['store_id' => self::SCOPE_STORE_ID, 'channel_id' => self::SCOPE_CHANNEL_ID];
    }

    /**
     * @return array{enabled: int, allow_mixed_cart: int, notify_on_date_change: int}
     */
    public function settings(CommerceScope $scope): array
    {
        $defaults = ['enabled' => 1, 'allow_mixed_cart' => 1, 'notify_on_date_change' => 1];
        if (!$this->tablesPresent()) return $defaults;
        $row = $this->firstRow(
            'SELECT enabled, allow_mixed_cart, notify_on_date_change FROM ext_preorder_settings WHERE store_id = ? AND channel_id = ?',
            [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')]
        );
        if ($row === null) return $defaults;
        return [
            'enabled' => Arr::int($row, 'enabled', 1) === 1 ? 1 : 0,
            'allow_mixed_cart' => Arr::int($row, 'allow_mixed_cart', 1) === 1 ? 1 : 0,
            'notify_on_date_change' => Arr::int($row, 'notify_on_date_change', 1) === 1 ? 1 : 0,
        ];
    }

    public function isEnabled(CommerceScope $scope): bool
    {
        // Both gates: the lifecycle state (install/enable/disable) AND
        // the merchant settings flag. A disabled lifecycle must read as
        // disabled everywhere (PDP, cart add, place veto) — T16.
        return self::isLifecycleEnabled() && $this->settings($scope)['enabled'] === 1;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{enabled: int, allow_mixed_cart: int, notify_on_date_change: int}
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $current = $this->settings($scope);
        $next = [
            'enabled' => $this->asFlag($data['enabled'] ?? $current['enabled'], 'enabled'),
            'allow_mixed_cart' => $this->asFlag($data['allow_mixed_cart'] ?? $current['allow_mixed_cart'], 'allow_mixed_cart'),
            'notify_on_date_change' => $this->asFlag($data['notify_on_date_change'] ?? $current['notify_on_date_change'], 'notify_on_date_change'),
        ];
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $now = $this->now();
        $existing = $this->firstRow(
            'SELECT id FROM ext_preorder_settings WHERE store_id = ? AND channel_id = ?',
            [$storeId, $channelId]
        );
        if ($existing === null) {
            Database::table('ext_preorder_settings')->insert([
                'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId,
                'enabled' => $next['enabled'], 'allow_mixed_cart' => $next['allow_mixed_cart'],
                'notify_on_date_change' => $next['notify_on_date_change'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            Database::table('ext_preorder_settings')->where('id', Arr::str($existing, 'id'))->update([
                'enabled' => $next['enabled'], 'allow_mixed_cart' => $next['allow_mixed_cart'],
                'notify_on_date_change' => $next['notify_on_date_change'], 'updated_at' => $now,
            ]);
        }
        return $next;
    }

    public function seedSettings(CommerceScope $scope): void
    {
        if (!$this->tablesPresent()) return;
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $existing = $this->firstRow(
            'SELECT id FROM ext_preorder_settings WHERE store_id = ? AND channel_id = ?',
            [$storeId, $channelId]
        );
        if ($existing !== null) return;
        $now = $this->now();
        try {
            Database::table('ext_preorder_settings')->insert([
                'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId,
                'enabled' => 1, 'allow_mixed_cart' => 1, 'notify_on_date_change' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\Throwable) {
            // Concurrent seed race: the winner's row stands.
        }
    }

    /** @param mixed $value */
    private function asFlag(mixed $value, string $key): int
    {
        if (is_bool($value)) return $value ? 1 : 0;
        if (is_int($value)) {
            if ($value === 0 || $value === 1) return $value;
            throw new \InvalidArgumentException('Setting ' . $key . ' must be 0 or 1');
        }
        if (is_string($value) && ($value === '0' || $value === '1')) return (int) $value;
        throw new \InvalidArgumentException('Setting ' . $key . ' must be 0 or 1');
    }

    // ------------------------------------------------------------ reads

    /** Available qty (RV-22): SUM(MAX(0, on_hand - reserved)) over ACTIVE sources. */
    public function availableQty(string $variantId): int
    {
        return (new PreorderScheduledScan())->availableQty($variantId);
    }

    /** Paid + queued qty for the cap gate (§3.1c): queued + allocated rows. */
    public function soldQty(string $storeId, string $channelId, string $variantId): int
    {
        $row = $this->firstRow(
            "SELECT COALESCE(SUM(qty), 0) AS sold FROM ext_preorder_queue WHERE store_id = ? AND channel_id = ? AND variant_id = ? AND state IN ('queued', 'allocated')",
            [$storeId, $channelId, $variantId]
        );
        return $row === null ? 0 : Arr::int($row, 'sold');
    }

    /**
     * Public PDP read: open windows for a product's variants, each with its
     * purchasability verdict. The PDP renders the preorder CTA only for a
     * purchasable variant; backorder products render nothing (T14) and
     * in-stock variants render nothing.
     * @return array{product_id: string, is_preorder: bool, allow_backorder: bool, windows: list<array<string, mixed>>}
     */
    public function windowsForProduct(CommerceScope $scope, string $productId): array
    {
        $product = $this->productRow($productId);
        $isPreorder = $product !== null && Arr::int($product, 'is_preorder', 0) === 1;
        $allowBackorder = $product !== null && Arr::int($product, 'allow_backorder', 0) === 1;
        $out = ['product_id' => $productId, 'is_preorder' => $isPreorder, 'allow_backorder' => $allowBackorder, 'windows' => []];
        if (!$this->tablesPresent() || $product === null) return $out;
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $enabled = $this->isEnabled($scope);
        foreach ($this->rows(
            'SELECT * FROM ext_preorder_windows WHERE store_id = ? AND channel_id = ? AND product_id = ? ORDER BY variant_id ASC',
            [$storeId, $channelId, $productId]
        ) as $window) {
            $variantId = Arr::str($window, 'variant_id');
            $variant = $this->variantRow($variantId);
            $available = $this->availableQty($variantId);
            $maxQty = $window['max_qty'] === null ? null : Arr::int($window, 'max_qty');
            $sold = $this->soldQty($storeId, $channelId, $variantId);
            $remainingCap = $maxQty === null ? null : max(0, $maxQty - $sold);
            $purchasable = $enabled
                && $isPreorder
                && Arr::str($window, 'status') === 'open'
                && $available === 0
                && !$allowBackorder
                && ($remainingCap === null || $remainingCap > 0);
            $reason = '';
            if (!$enabled) $reason = 'Pre-order sales are disabled.';
            elseif (!$isPreorder) $reason = 'This product is not flagged for pre-order.';
            elseif (Arr::str($window, 'status') !== 'open') $reason = 'Pre-orders are closed for this item.';
            elseif ($available > 0) $reason = 'This item is in stock.';
            elseif ($allowBackorder) $reason = 'This item is available on backorder.';
            elseif ($remainingCap !== null && $remainingCap <= 0) $reason = 'Pre-orders have reached the maximum quantity.';
            $out['windows'][] = [
                'id' => Arr::str($window, 'id'),
                'variant_id' => $variantId,
                'variant_sku' => $variant === null ? '' : Arr::str($variant, 'sku'),
                'expected_date' => Arr::nullableStr($window, 'expected_date'),
                'expected_note' => Arr::nullableStr($window, 'expected_note'),
                'max_qty' => $maxQty,
                'sold_qty' => $sold,
                'remaining_cap' => $remainingCap,
                'status' => Arr::str($window, 'status'),
                'version' => Arr::int($window, 'version', 1),
                'available_qty' => $available,
                'purchasable' => $purchasable,
                'reason' => $reason,
            ];
        }
        return $out;
    }

    /**
     * The cart-stage read for the cart/checkout pages: preorder lines in
     * this cart with their live expected dates, plus the ship-when-whole
     * flag (D6). Token-gated by the cart access token (spec §2.1).
     * @return array{cart_id: string, has_preorder: bool, ship_when_whole: bool, lines: list<array<string, mixed>>}
     */
    public function cartPreorders(string $cartId, ?string $token): array
    {
        if ($cartId === '' || $token === null || $token === '') throw new \RuntimeException('Cart access is not authorized');
        $repo = new CartRepository();
        if (!$repo->accessTokenIsValid($cartId, $token)) throw new \RuntimeException('Cart access is not authorized');
        $lines = [];
        $hasPreorder = false;
        $hasNormal = false;
        foreach ($repo->lines($cartId) as $line) {
            $isPreorder = Arr::int($line, 'is_preorder', 0) === 1;
            if ($isPreorder) $hasPreorder = true;
            else $hasNormal = true;
            if (!$isPreorder) continue;
            $intent = $this->firstRow(
                'SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ? AND variant_id = ?',
                [$cartId, Arr::str($line, 'variant_id')]
            );
            $window = $intent === null ? null : $this->windowRowById(Arr::str($intent, 'window_id'));
            $lines[] = [
                'cart_line_id' => Arr::str($line, 'id'),
                'variant_id' => Arr::str($line, 'variant_id'),
                'name' => Arr::str($line, 'name'),
                'sku' => Arr::str($line, 'sku'),
                'qty' => Arr::int($line, 'qty'),
                'unit_price_minor' => Arr::int($line, 'unit_price_minor'),
                'expected_date' => $window === null ? ($intent === null ? null : Arr::nullableStr($intent, 'expected_date_at_add')) : Arr::nullableStr($window, 'expected_date'),
                'expected_note' => $window === null ? null : Arr::nullableStr($window, 'expected_note'),
            ];
        }
        return [
            'cart_id' => $cartId,
            'has_preorder' => $hasPreorder,
            'ship_when_whole' => $hasPreorder && $hasNormal,
            'lines' => $lines,
        ];
    }

    /**
     * Buyer's own preorder list (my-account slot). Authenticated customers
     * only; a signed-in account with no customer row yet sees an empty
     * list (reads never provision a customer).
     * @return array{preorders: list<array<string, mixed>>}
     */
    public function myPreorders(string $customerId): array
    {
        $rows = [];
        foreach ($this->rows(
            "SELECT q.*, o.number AS order_number FROM ext_preorder_queue q JOIN orders o ON o.id = q.order_id WHERE q.customer_id = ? ORDER BY q.created_at DESC LIMIT 100",
            [$customerId]
        ) as $row) {
            $rows[] = $this->enrichQueueRow($row);
        }
        return ['preorders' => $rows];
    }

    /**
     * Preorder panel for one order (order-status slot). Guest-visible via
     * the order's guest token (`X-Order-Token` header or `guest_token`
     * query — the storefront guest order-link pattern), or by the owning
     * customer. Anything else is a 404 (no existence leak).
     * @return array{order_id: string, order_number: string, preorders: list<array<string, mixed>>}
     */
    public function orderPreorders(string $orderId, ?string $orderToken, ?string $customerId): array
    {
        $order = $this->orderRow($orderId);
        if ($order === null) throw new \InvalidArgumentException('Order not found');
        $allowed = false;
        // Guest auth is core's hashed token (`guest_order_access`), NOT
        // the `orders.guest_access_token` column — core strips that value
        // on create and stores only a sha256 hash. Comparing against the
        // orders row always fails; validate through the repository.
        if ($orderToken !== null && $orderToken !== '' && (new OrderRepository())->guestTokenIsValid($orderId, $orderToken)) $allowed = true;
        if ($customerId !== null && $customerId !== '' && Arr::str($order, 'customer_id') === $customerId) $allowed = true;
        // B-02: the orders row keeps the raw stamp (auth user id for
        // member-placed orders) while the caller id is the profile id.
        // Compare the resolved identities too — the direct comparison
        // above covers profile-stamped rows; without this, a member's
        // own order 404s here even though the queue row (canonicalized
        // at write time in handleOrderPlaced) belongs to them.
        if (!$allowed && $customerId !== null && $customerId !== '') {
            $resolvedOrder = $this->resolveProfileId(Arr::str($order, 'customer_id'));
            $resolvedCaller = $this->resolveProfileId($customerId);
            if ($resolvedOrder !== null && $resolvedOrder === $resolvedCaller) $allowed = true;
        }
        if (!$allowed) throw new \InvalidArgumentException('Order not found');
        $rows = [];
        foreach ($this->rows(
            'SELECT q.*, o.number AS order_number FROM ext_preorder_queue q JOIN orders o ON o.id = q.order_id WHERE q.order_id = ? ORDER BY q.queue_seq ASC',
            [$orderId]
        ) as $row) {
            $rows[] = $this->enrichQueueRow($row);
        }
        return ['order_id' => $orderId, 'order_number' => Arr::str($order, 'number'), 'preorders' => $rows];
    }

    // ------------------------------------------------------------ cart add

    /**
     * Preorder add (POST /api/ext/siro/preorder-sales/cart, `'public'`).
     * Validates the §3.1 gate server-side, writes the core cart line via
     * the sanctioned `CartService::addLine(..., $isPreorder = true)` path
     * (W0-5a) and the intent row in one transaction. Never trusts the PDP
     * render. Throws InvalidArgumentException (→ 422) on any gate failure.
     * @param array<string, mixed> $data
     * @return array{cart_id: string, access_token: string, variant_id: string, qty: int, expected_date: string|null}
     */
    public function addToCart(CommerceScope $scope, array $data): array
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Pre-order sales are not installed.');
        if (!$this->isEnabled($scope)) throw new \InvalidArgumentException('Pre-order sales are disabled.');
        $variantId = Arr::str($data, 'variant_id');
        if ($variantId === '') throw new \InvalidArgumentException('variant_id is required');
        $qty = $data['qty'] ?? 1;
        if (!is_int($qty) && !(is_string($qty) && ctype_digit($qty))) throw new \InvalidArgumentException('qty must be a positive integer');
        $qty = (int) $qty;
        if ($qty < 1) throw new \InvalidArgumentException('qty must be a positive integer');

        $variant = $this->variantRow($variantId);
        if ($variant === null) throw new \InvalidArgumentException('Variant not found');
        $productId = Arr::str($variant, 'product_id');
        $product = $this->productRow($productId);
        if ($product === null) throw new \InvalidArgumentException('Product not found');
        if (Arr::int($product, 'is_preorder', 0) !== 1) {
            throw new \InvalidArgumentException('This product is not flagged for pre-order.');
        }

        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $window = $this->windowRowForVariant($storeId, $channelId, $variantId);
        if ($window === null) throw new \InvalidArgumentException('There is no pre-order window for this item.');
        if (Arr::str($window, 'status') !== 'open') throw new \InvalidArgumentException('Pre-orders are closed for this item.');
        $available = $this->availableQty($variantId);
        if ($available > 0) throw new \InvalidArgumentException('This item is in stock — add it to the cart normally.');
        if (Arr::int($product, 'allow_backorder', 0) === 1) {
            throw new \InvalidArgumentException('This item is available on backorder — pre-order does not apply.');
        }
        $maxQty = $window['max_qty'] === null ? null : Arr::int($window, 'max_qty');
        if ($maxQty !== null && $this->soldQty($storeId, $channelId, $variantId) + $qty > $maxQty) {
            throw new \InvalidArgumentException('Pre-orders for this item have reached the maximum quantity.');
        }

        $repo = new CartRepository();
        $cartId = Arr::str($data, 'cart_id');
        $cartToken = Arr::nullableStr($data, 'cart_token');
        $accessToken = '';
        $newCart = false;
        if ($cartId !== '') {
            if ($cartToken === null || $cartToken === '' || !$repo->accessTokenIsValid($cartId, $cartToken)) {
                throw new \RuntimeException('Cart access is not authorized');
            }
            $cart = $repo->findCart($cartId);
            if ($cart === null || Arr::str($cart, 'state') !== 'open') throw new \InvalidArgumentException('Cart is not available');
            $accessToken = $cartToken;
        } else {
            $customerId = Arr::nullableStr($data, 'customer_id');
            $opened = $this->cartService()->open($customerId, $scope->currency);
            $cartId = Arr::str($opened, 'id');
            $accessToken = Arr::str($opened, 'access_token');
            if ($cartId === '' || $accessToken === '') throw new \RuntimeException('Cart could not be created');
            $newCart = true;
        }

        try {
            $lineQty = $this->addLineWithIntent($repo, $scope, $cartId, $variantId, $qty, $storeId, $channelId, $window);
        } catch (\Throwable $exception) {
            // L8: a failed add must not leave behind the empty cart this
            // call just opened. Only a cart created here is removed, and
            // only while it is still empty — a pre-existing cart (or a
            // cart that somehow gained a line) is left alone.
            if ($newCart) $this->deleteCartIfEmpty($cartId);
            throw $exception;
        }
        return [
            'cart_id' => $cartId,
            'access_token' => $accessToken,
            'variant_id' => $variantId,
            'qty' => $lineQty,
            'expected_date' => Arr::nullableStr($window, 'expected_date'),
        ];
    }

    /**
     * The mixed-cart gate (D6) plus the line + intent write. Extracted
     * from addToCart so the caller can clean up a just-opened cart when
     * any of it fails.
     * @param array<string, mixed> $window
     */
    private function addLineWithIntent(CartRepository $repo, CommerceScope $scope, string $cartId, string $variantId, int $qty, string $storeId, string $channelId, array $window): int
    {
        // Mixed-cart setting (D6): when off, a preorder intent cannot join
        // a cart that already holds in-stock lines.
        $settings = $this->settings($scope);
        if ($settings['allow_mixed_cart'] === 0) {
            foreach ($repo->lines($cartId) as $line) {
                if (Arr::int($line, 'is_preorder', 0) === 0) {
                    throw new \InvalidArgumentException('This store does not allow mixing pre-order items with in-stock items.');
                }
            }
        }

        // The cart line and the intent row are one unit: a failed intent
        // write must roll the line back too, or the cart holds a flagged
        // preorder line with no intent — it would place without preorder
        // validation and no queue row (the healing scan is a backstop,
        // not the contract). Database::transaction nests via savepoints,
        // so this is safe even when an outer transaction is already open.
        /** @var int $lineQty The closure declares `: int`; the cast is avoided (PHPStan max forbids casting mixed). */
        $lineQty = Database::transaction(function () use ($repo, $cartId, $variantId, $qty, $storeId, $channelId, $window): int {
            $this->cartService()->addLine($cartId, $variantId, $qty, null, true);
            // The merged line qty is the truth (a second add merges into the
            // existing preorder line); the intent mirrors it.
            $lineQty = $qty;
            foreach ($repo->lines($cartId) as $line) {
                if (Arr::str($line, 'variant_id') === $variantId && Arr::int($line, 'is_preorder', 0) === 1) {
                    $lineQty = Arr::int($line, 'qty');
                }
            }
            $now = $this->now();
            $existing = $this->firstRow(
                'SELECT id FROM ext_preorder_cart_intents WHERE store_id = ? AND channel_id = ? AND cart_id = ? AND variant_id = ?',
                [$storeId, $channelId, $cartId, $variantId]
            );
            if ($existing === null) {
                Database::table('ext_preorder_cart_intents')->insert([
                    'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId,
                    'cart_id' => $cartId, 'variant_id' => $variantId, 'qty' => $lineQty,
                    'window_id' => Arr::str($window, 'id'),
                    'expected_date_at_add' => Arr::nullableStr($window, 'expected_date'),
                    'created_at' => $now,
                ]);
            } else {
                Database::table('ext_preorder_cart_intents')->where('id', Arr::str($existing, 'id'))->update([
                    'qty' => $lineQty, 'window_id' => Arr::str($window, 'id'),
                    'expected_date_at_add' => Arr::nullableStr($window, 'expected_date'),
                ]);
            }
            return $lineQty;
        });
        return $lineQty;
    }

    /**
     * L8: remove a cart this call just opened when the add failed and the
     * cart is still empty. Best-effort: a cleanup failure is logged,
     * never thrown (the original add error is the one the caller must
     * see).
     */
    private function deleteCartIfEmpty(string $cartId): void
    {
        try {
            if ($cartId === '') return;
            if ((new CartRepository())->lines($cartId) !== []) return;
            Database::table('carts')->where('id', $cartId)->delete();
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] failed to clean up empty cart ' . $cartId . ' after failed add: ' . $exception->getMessage());
        }
    }

    private function cartService(): CartService
    {
        $service = Container::getInstance()->make(CartService::class);
        if (!$service instanceof CartService) throw new \RuntimeException('Cart service is unavailable');
        return $service;
    }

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

    // ------------------------------------------------------------ hooks

    /**
     * Whether the extension may act: the lifecycle row says `enabled`, or
     * there is no row (booted directly, e.g. in a test — treat as
     * enabled). HookBus has no unregister API, so the handler itself gates
     * (C6 precedent). Used for the veto path; the `order.delivered`
     * handler does not gate (marking a delivered order fulfilled is just
     * bookkeeping, correct whether or not the plugin is enabled).
     */
    public static function isLifecycleEnabled(): bool
    {
        try {
            $row = \App\Models\Extension::find(self::EXTENSION_ID);
            if ($row === null) return true;
            return ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * `checkout.before_place` (veto-capable, SPEC §2.1): window open, cap
     * not reached, date not withdrawn — else reject with a human-readable
     * reason (surfaces as 422, before any reservation/payment/order row).
     * D7: a variant with stock now available converts to a normal line
     * (intent deleted, cart line re-added without the flag via sanctioned
     * paths only). A disabled plugin vetoes any intent still present (§8).
     * Never throws: an unexpected failure rejects fail-closed when the
     * plugin tables exist (a crashed validator must not let a bad place
     * through); a missing table set means the plugin is not installed and
     * no intent can exist, so it continues.
     * @param array<string, mixed> $payload
     */
    public function beforePlace(array $payload): HookDecision
    {
        $cartId = Arr::str($payload, 'cart_id');
        if ($cartId === '') return HookDecision::continue();
        try {
            if (!$this->tablesPresent()) return HookDecision::continue();
            $intents = $this->rows(
                'SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ? ORDER BY created_at ASC',
                [$cartId]
            );
            if ($intents === []) return HookDecision::continue();
            if (!self::isLifecycleEnabled()) {
                return HookDecision::reject('Pre-order sales are disabled: the pre-order items in this cart cannot be placed while the plugin is disabled.');
            }
            $first = $intents[0];
            $storeId = Arr::str($first, 'store_id');
            $channelId = Arr::str($first, 'channel_id');
            $scope = new CommerceScope($storeId, $channelId, 'en', 'VND');
            $settings = $this->settings($scope);
            if ($settings['enabled'] === 0) {
                return HookDecision::reject('Pre-order sales are disabled: the pre-order items in this cart cannot be placed while the plugin is disabled.');
            }
            $repo = new CartRepository();
            $cartLines = $repo->lines($cartId);
            foreach ($intents as $intent) {
                $variantId = Arr::str($intent, 'variant_id');
                $window = $this->windowRowForVariant($storeId, $channelId, $variantId);
                if ($window === null) {
                    return HookDecision::reject('The pre-order window for this item was withdrawn. Remove the pre-order item from the cart to continue.');
                }
                if (Arr::str($window, 'status') !== 'open') {
                    return HookDecision::reject('Pre-orders are closed for this item. Remove the pre-order item from the cart to continue.');
                }
                // D7: stock arrived while the line sat in the cart — the
                // line places as a normal in-stock line. The snapshot
                // mismatch this causes only invalidates the price snapshot
                // (place re-prices from the live cart); it never throws.
                if ($this->availableQty($variantId) > 0) {
                    $this->convertIntentToNormal($cartId, $intent, $cartLines);
                    continue;
                }
                $maxQty = $window['max_qty'] === null ? null : Arr::int($window, 'max_qty');
                if ($maxQty !== null && $this->soldQty($storeId, $channelId, $variantId) + Arr::int($intent, 'qty') > $maxQty) {
                    return HookDecision::reject('Pre-orders for this item have reached the maximum quantity.');
                }
            }
            if ($settings['allow_mixed_cart'] === 0) {
                $lines = $repo->lines($cartId);
                $hasPreorder = false;
                $hasNormal = false;
                foreach ($lines as $line) {
                    if (Arr::int($line, 'is_preorder', 0) === 1) $hasPreorder = true;
                    else $hasNormal = true;
                }
                if ($hasPreorder && $hasNormal) {
                    return HookDecision::reject('This store does not allow mixing pre-order items with in-stock items in one order.');
                }
            }
            return HookDecision::continue();
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] before_place validation failed: ' . $exception->getMessage());
            return HookDecision::reject('Pre-order validation is unavailable; please try again.');
        }
    }

    /**
     * D7 conversion via sanctioned paths only: remove the flagged cart
     * line, re-add it as a normal line (merging into an existing normal
     * line for the same variant when one is present), delete the intent.
     * @param array<string, mixed> $intent
     * @param array<int, array<string, mixed>> $cartLines
     */
    private function convertIntentToNormal(string $cartId, array $intent, array $cartLines): void
    {
        $variantId = Arr::str($intent, 'variant_id');
        $qty = Arr::int($intent, 'qty');
        $repo = new CartRepository();
        foreach ($cartLines as $line) {
            if (Arr::str($line, 'variant_id') === $variantId && Arr::int($line, 'is_preorder', 0) === 1) {
                $repo->removeLine($cartId, Arr::str($line, 'id'));
            }
        }
        if ($qty > 0) $this->cartService()->addLine($cartId, $variantId, $qty);
        Database::table('ext_preorder_cart_intents')->where('id', Arr::str($intent, 'id'))->delete();
        self::clearWindowCache();
    }

    /**
     * `order.placed` (SPEC §2.1): create one queue row per preorder line,
     * joining cart intents → the order's lines by variant. Idempotent on
     * (order_id, order_line_id) — a unique-violation race is logged and
     * the healing scan recovers the row. Sends `preorder_confirmed`.
     * Never throws (a listener failure must not break the core place flow).
     * @param array<string, mixed> $payload
     */
    public function onOrderPlaced(array $payload): void
    {
        try {
            $this->handleOrderPlaced($payload);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] order.placed listener failed: ' . $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $payload */
    private function handleOrderPlaced(array $payload): void
    {
        $orderId = Arr::str($payload, 'order_id');
        $cartId = Arr::str($payload, 'cart_id');
        if ($orderId === '' || $cartId === '') return;
        if (!$this->tablesPresent()) return;
        if (!self::isLifecycleEnabled()) return;
        $intents = $this->rows(
            'SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ? ORDER BY created_at ASC',
            [$cartId]
        );
        if ($intents === []) return;
        $order = $this->orderRow($orderId);
        if ($order === null) return;
        $storeId = Arr::str($order, 'store_id', 'default') !== '' ? Arr::str($order, 'store_id', 'default') : 'default';
        $channelId = Arr::str($order, 'channel_id', 'web') !== '' ? Arr::str($order, 'channel_id', 'web') : 'web';
        /** @var array<string, array<string, mixed>> $linesByVariant */
        $linesByVariant = [];
        foreach ($this->orderLineRows($orderId) as $line) {
            $linesByVariant[Arr::str($line, 'variant_id')] = $line;
        }
        // B-02: member-placed orders are stamped with the auth user id.
        // Canonicalize to the profile id before the buyer lookup and the
        // queue insert, so myPreorders() (which queries by profile id)
        // and the buyer mail read the same identity (C1 precedent
        // eb99b35). An unresolvable stamp becomes null: the row is still
        // created (the admin side works) but matches no member account —
        // the same as a guest row.
        $customerId = $this->resolveProfileId(Arr::nullableStr($order, 'customer_id'));
        $guestEmail = Arr::nullableStr($order, 'guest_email');
        $buyerEmail = $guestEmail;
        $buyerName = 'there';
        if ($buyerEmail === null && $customerId !== null && $customerId !== '') {
            $customer = $this->customerRow($customerId);
            if ($customer !== null) {
                $buyerEmail = Arr::nullableStr($customer, 'email');
                $buyerName = Arr::str($customer, 'name', 'there') !== '' ? Arr::str($customer, 'name', 'there') : 'there';
            }
        } elseif ($customerId !== null && $customerId !== '') {
            $customer = $this->customerRow($customerId);
            if ($customer !== null) $buyerName = Arr::str($customer, 'name', 'there') !== '' ? Arr::str($customer, 'name', 'there') : 'there';
        }
        foreach ($intents as $intent) {
            $variantId = Arr::str($intent, 'variant_id');
            $line = $linesByVariant[$variantId] ?? null;
            // No order line, or the line placed normally (D7 conversion):
            // there is no preorder claim to create.
            if ($line === null || Arr::int($line, 'is_preorder', 0) !== 1) continue;
            $qty = Arr::int($line, 'qty');
            if ($qty <= 0) continue;
            $window = $this->windowRowForVariant($storeId, $channelId, $variantId);
            $variant = $this->variantRow($variantId);
            $now = $this->now();
            try {
                Database::table('ext_preorder_queue')->insert([
                    'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId,
                    'order_id' => $orderId, 'order_line_id' => Arr::str($line, 'id'),
                    'product_id' => $variant === null ? null : Arr::str($variant, 'product_id'),
                    'variant_id' => $variantId, 'customer_id' => $customerId, 'guest_email' => $guestEmail,
                    'qty' => $qty, 'qty_allocated' => 0,
                    'queue_seq' => PreorderQueueSequence::next($storeId, $channelId, $variantId),
                    'expected_date_at_order' => Arr::nullableStr($intent, 'expected_date_at_add'),
                    'expected_date_current' => $window === null ? null : Arr::nullableStr($window, 'expected_date'),
                    'state' => 'queued', 'allocated_at' => null, 'fulfilled_at' => null,
                    'cancelled_at' => null, 'cancel_reason' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                // Unique-violation race: another writer claimed this line;
                // the healing scan recovers any row that is still missing.
                error_log('[preorder-sales] queue insert failed for order ' . $orderId . ': ' . $exception->getMessage());
                continue;
            }
            Database::table('ext_preorder_cart_intents')->where('id', Arr::str($intent, 'id'))->delete();
            if ($buyerEmail !== null && $buyerEmail !== '') {
                $this->sendMail('preorder.confirmed', $buyerEmail, [
                    'customer_name' => $buyerName,
                    'product_name' => Arr::str($line, 'name', 'your item'),
                    'expected_date' => $window === null || Arr::nullableStr($window, 'expected_date') === null ? 'to be confirmed' : (string) Arr::nullableStr($window, 'expected_date'),
                    'order_number' => Arr::str($order, 'number'),
                    // Plain URL on purpose: this mail is built inside the
                    // synchronous order.placed listener, before the place
                    // response hands the buyer the original guest token —
                    // minting here would invalidate that token. The buyer
                    // is in-session with the working token at this point.
                    // (The orders.guest_access_token column is always NULL
                    // — core strips it on create — so reading it here
                    // would only pretend to attach a token.)
                    'order_url' => self::orderUrl($orderId, null),
                ]);
            }
        }
    }

    /**
     * `order.delivered` (notify-style, SPEC §4): the order reached
     * delivered/picked_up through the normal core flow, so every open
     * claim on it is discharged — `allocated` rows become `fulfilled`,
     * and so do `queued` rows (a merchant who ships a queued line has
     * still satisfied the debt; leaving it queued would let it keep
     * consuming FIFO priority forever). Never throws.
     * @param array<string, mixed> $payload
     */
    public function onOrderDelivered(array $payload): void
    {
        try {
            $orderId = Arr::str($payload, 'order_id');
            if ($orderId === '' || !$this->tablesPresent()) return;
            $now = $this->now();
            Database::table('ext_preorder_queue')
                ->where('order_id', $orderId)
                ->where('state', 'allocated')
                ->update(['state' => 'fulfilled', 'fulfilled_at' => $now, 'updated_at' => $now]);
            Database::table('ext_preorder_queue')
                ->where('order_id', $orderId)
                ->where('state', 'queued')
                ->update(['state' => 'fulfilled', 'fulfilled_at' => $now, 'updated_at' => $now]);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] order.delivered listener failed: ' . $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $variables */
    private function sendMail(string $event, string $to, array $variables): bool
    {
        try {
            return MailTemplateRegistry::send($event, $to, $variables);
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------ admin

    /** @return array{stats: list<array{label: string, value: int|string}>} */
    public function overview(CommerceScope $scope): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $open = $this->firstRow(
            "SELECT COUNT(*) AS n, COALESCE(SUM(qty), 0) AS qty FROM ext_preorder_queue WHERE store_id = ? AND channel_id = ? AND state = 'queued'",
            [$storeId, $channelId]
        );
        $allocated = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_preorder_queue WHERE store_id = ? AND channel_id = ? AND state = 'allocated'",
            [$storeId, $channelId]
        );
        $slipped = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_preorder_date_history WHERE store_id = ? AND channel_id = ? AND created_at >= ?',
            [$storeId, $channelId, date('Y-m-d H:i:s', time() - 30 * 86400)]
        );
        $windowsOpen = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_preorder_windows WHERE store_id = ? AND channel_id = ? AND status = 'open'",
            [$storeId, $channelId]
        );
        // Healing signal (§2.1/T13): paid preorder lines with no queue row
        // right now. A healed row stops being unmatched, so this is the
        // live "needs recovery" count rather than a historical counter —
        // the frozen schema (§4) has no healed-marker column.
        $unmatched = $this->firstRow(
            'SELECT COUNT(*) AS n FROM order_lines ol LEFT JOIN ext_preorder_queue q ON q.order_id = ol.order_id AND q.order_line_id = ol.id WHERE ol.is_preorder = 1 AND q.id IS NULL',
            []
        );
        $healedFlag = $unmatched !== null && Arr::int($unmatched, 'n') > 0
            ? Arr::int($unmatched, 'n') . ' paid preorder(s) have no queue row — the next scheduled scan heals them'
            : 'No paid preorder is missing its queue row';
        return ['stats' => [
            ['label' => 'Open preorders', 'value' => Arr::int($open ?? [], 'n')],
            ['label' => 'Open preorder qty', 'value' => Arr::int($open ?? [], 'qty')],
            ['label' => 'Allocated awaiting fulfilment', 'value' => Arr::int($allocated ?? [], 'n')],
            ['label' => 'Slipped windows (30 days)', 'value' => Arr::int($slipped ?? [], 'n')],
            ['label' => 'Windows open', 'value' => Arr::int($windowsOpen ?? [], 'n')],
            ['label' => 'Unmatched paid preorders', 'value' => $healedFlag],
        ]];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function queueTable(CommerceScope $scope, array $filters = []): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $where = 'q.store_id = ? AND q.channel_id = ?';
        $params = [$storeId, $channelId];
        $state = Arr::str($filters, 'state');
        if ($state !== '' && in_array($state, ['queued', 'allocated', 'fulfilled', 'cancelled'], true)) {
            $where .= ' AND q.state = ?';
            $params[] = $state;
        }
        $variant = Arr::str($filters, 'variant_id');
        if ($variant !== '') {
            $where .= ' AND q.variant_id = ?';
            $params[] = $variant;
        }
        $columns = [
            ['key' => 'id', 'label' => 'Queue id'],
            ['key' => 'buyer', 'label' => 'Buyer'],
            ['key' => 'product', 'label' => 'Product'],
            ['key' => 'variant_id', 'label' => 'Variant'],
            ['key' => 'qty', 'label' => 'Qty'],
            ['key' => 'order_number', 'label' => 'Order'],
            ['key' => 'order_id', 'label' => 'Order id'],
            ['key' => 'expected_date_current', 'label' => 'Expected date (live)'],
            ['key' => 'expected_date_at_order', 'label' => 'Expected date (at order)'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'queue_position', 'label' => 'Queue position'],
            ['key' => 'allocated_at', 'label' => 'Allocated at'],
            ['key' => 'fulfilled_at', 'label' => 'Fulfilled at'],
            ['key' => 'cancelled_at', 'label' => 'Cancelled at'],
        ];
        $rows = [];
        foreach ($this->rows(
            'SELECT q.*, o.number AS order_number, ol.name AS line_name FROM ext_preorder_queue q JOIN orders o ON o.id = q.order_id JOIN order_lines ol ON ol.id = q.order_line_id WHERE ' . $where . ' ORDER BY q.variant_id ASC, q.queue_seq ASC LIMIT 100',
            $params
        ) as $row) {
            $rows[] = $this->enrichQueueRow($row);
        }
        return ['table' => ['columns' => $columns, 'rows' => $rows]];
    }

    /** @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}} */
    public function windowsTable(CommerceScope $scope): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $columns = [
            ['key' => 'id', 'label' => 'Window id'],
            ['key' => 'product_id', 'label' => 'Product'],
            ['key' => 'variant_id', 'label' => 'Variant'],
            ['key' => 'expected_date', 'label' => 'Expected date'],
            ['key' => 'expected_note', 'label' => 'Note'],
            ['key' => 'max_qty', 'label' => 'Max qty'],
            ['key' => 'sold_qty', 'label' => 'Sold'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'version', 'label' => 'Version'],
        ];
        $rows = [];
        foreach ($this->rows(
            'SELECT * FROM ext_preorder_windows WHERE store_id = ? AND channel_id = ? ORDER BY created_at DESC LIMIT 100',
            [$storeId, $channelId]
        ) as $window) {
            $rows[] = [
                'id' => Arr::str($window, 'id'),
                'product_id' => Arr::str($window, 'product_id'),
                'variant_id' => Arr::str($window, 'variant_id'),
                'expected_date' => Arr::nullableStr($window, 'expected_date') ?? 'to be confirmed',
                'expected_note' => Arr::nullableStr($window, 'expected_note') ?? '',
                'max_qty' => $window['max_qty'] === null ? '' : (string) Arr::int($window, 'max_qty'),
                'sold_qty' => (string) $this->soldQty($storeId, $channelId, Arr::str($window, 'variant_id')),
                'status' => Arr::str($window, 'status'),
                'version' => (string) Arr::int($window, 'version', 1),
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $rows]];
    }

    /** @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}} */
    public function dateHistoryTable(CommerceScope $scope): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $columns = [
            ['key' => 'window_id', 'label' => 'Window'],
            ['key' => 'variant_id', 'label' => 'Variant'],
            ['key' => 'old_date', 'label' => 'Old date'],
            ['key' => 'new_date', 'label' => 'New date'],
            ['key' => 'actor', 'label' => 'Actor'],
            ['key' => 'notified_count', 'label' => 'Buyers notified'],
            ['key' => 'created_at', 'label' => 'Changed at'],
        ];
        $rows = [];
        foreach ($this->rows(
            'SELECT * FROM ext_preorder_date_history WHERE store_id = ? AND channel_id = ? ORDER BY created_at DESC LIMIT 100',
            [$storeId, $channelId]
        ) as $row) {
            $rows[] = [
                'window_id' => Arr::str($row, 'window_id'),
                'variant_id' => Arr::str($row, 'variant_id'),
                'old_date' => Arr::nullableStr($row, 'old_date') ?? 'to be confirmed',
                'new_date' => Arr::nullableStr($row, 'new_date') ?? 'to be confirmed',
                'actor' => Arr::str($row, 'actor'),
                'notified_count' => (string) Arr::int($row, 'notified_count'),
                'created_at' => Arr::str($row, 'created_at'),
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $rows]];
    }

    /** @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}} */
    public function allocationLogTable(CommerceScope $scope): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $columns = [
            ['key' => 'action', 'label' => 'Action'],
            ['key' => 'queue_id', 'label' => 'Queue id'],
            ['key' => 'order_id', 'label' => 'Order'],
            ['key' => 'variant_id', 'label' => 'Variant'],
            ['key' => 'qty', 'label' => 'Qty'],
            ['key' => 'run_id', 'label' => 'Run'],
            ['key' => 'stock_before', 'label' => 'Stock before'],
            ['key' => 'stock_after', 'label' => 'Stock after'],
            ['key' => 'actor', 'label' => 'Actor'],
            ['key' => 'reason', 'label' => 'Reason'],
            ['key' => 'created_at', 'label' => 'At'],
        ];
        $rows = [];
        foreach ($this->rows(
            'SELECT * FROM ext_preorder_allocation_log WHERE store_id = ? AND channel_id = ? ORDER BY created_at DESC LIMIT 100',
            [$storeId, $channelId]
        ) as $row) {
            $rows[] = [
                'action' => Arr::str($row, 'action'),
                'queue_id' => Arr::str($row, 'queue_id'),
                'order_id' => Arr::str($row, 'order_id'),
                'variant_id' => Arr::str($row, 'variant_id'),
                'qty' => (string) Arr::int($row, 'qty'),
                'run_id' => Arr::str($row, 'run_id'),
                'stock_before' => (string) Arr::int($row, 'stock_before'),
                'stock_after' => (string) Arr::int($row, 'stock_after'),
                'actor' => Arr::nullableStr($row, 'actor') ?? '',
                'reason' => Arr::nullableStr($row, 'reason') ?? '',
                'created_at' => Arr::str($row, 'created_at'),
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $rows]];
    }

    /**
     * Create a window (§6.1). The product picker only lists
     * `is_preorder = 1` products; the server re-checks. One window per
     * variant (unique key). Terms are stated in the window form, not here.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createWindow(CommerceScope $scope, array $data, string $actor): array
    {
        $productId = Arr::str($data, 'product_id');
        $variantId = Arr::str($data, 'variant_id');
        if ($productId === '' || $variantId === '') throw new \InvalidArgumentException('product_id and variant_id are required');
        $product = $this->productRow($productId);
        if ($product === null) throw new \InvalidArgumentException('Product not found');
        if (Arr::int($product, 'is_preorder', 0) !== 1) {
            throw new \InvalidArgumentException('Product must be flagged for pre-order first (set it in the product edit screen).');
        }
        $variant = $this->variantRow($variantId);
        if ($variant === null || Arr::str($variant, 'product_id') !== $productId) {
            throw new \InvalidArgumentException('Variant does not belong to this product');
        }
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $existing = $this->windowRowForVariant($storeId, $channelId, $variantId);
        if ($existing !== null) throw new \InvalidArgumentException('A pre-order window already exists for this variant');
        $expectedDate = $this->validateDate(Arr::nullableStr($data, 'expected_date'));
        $maxQty = $data['max_qty'] ?? null;
        if ($maxQty !== null) {
            if (!is_int($maxQty) && !(is_string($maxQty) && ctype_digit((string) $maxQty))) throw new \InvalidArgumentException('max_qty must be a positive integer');
            $maxQty = (int) $maxQty;
            if ($maxQty < 1) throw new \InvalidArgumentException('max_qty must be a positive integer');
        }
        $now = $this->now();
        $id = Ids::new();
        Database::table('ext_preorder_windows')->insert([
            'id' => $id, 'store_id' => $storeId, 'channel_id' => $channelId,
            'product_id' => $productId, 'variant_id' => $variantId,
            'expected_date' => $expectedDate,
            'expected_note' => Arr::nullableStr($data, 'expected_note'),
            'max_qty' => $maxQty, 'status' => 'open', 'version' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        self::clearWindowCache();
        $row = $this->windowRowById($id);
        if ($row === null) throw new \RuntimeException('Pre-order window could not be created');
        return $row;
    }

    /**
     * Edit note / max qty only. The expected date goes through the
     * §6.3 change-date flow (version bump + history + buyer mail), and
     * status goes through close/reopen — both are rejected here with a
     * pointer so a silent edit can never slip a date.
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateWindow(CommerceScope $scope, string $id, array $data, string $actor): array
    {
        if (array_key_exists('expected_date', $data)) {
            throw new \InvalidArgumentException('Change the expected date via the date-change flow, not by editing the window.');
        }
        if (array_key_exists('status', $data)) {
            throw new \InvalidArgumentException('Close or reopen the window via its own action, not by editing it.');
        }
        $window = $this->windowRowById($id);
        if ($window === null) throw new \InvalidArgumentException('Pre-order window not found');
        ExtensionScope::assertScoped($window, $scope);
        $updates = ['updated_at' => $this->now()];
        if (array_key_exists('expected_note', $data)) $updates['expected_note'] = Arr::nullableStr($data, 'expected_note');
        if (array_key_exists('max_qty', $data)) {
            $maxQty = $data['max_qty'];
            if ($maxQty !== null) {
                if (!is_int($maxQty) && !(is_string($maxQty) && ctype_digit((string) $maxQty))) throw new \InvalidArgumentException('max_qty must be a positive integer');
                $maxQty = (int) $maxQty;
                if ($maxQty < 1) throw new \InvalidArgumentException('max_qty must be a positive integer');
            }
            $updates['max_qty'] = $maxQty;
        }
        Database::table('ext_preorder_windows')->where('id', $id)->update($updates);
        self::clearWindowCache();
        $row = $this->windowRowById($id);
        if ($row === null) throw new \RuntimeException('Pre-order window could not be updated');
        return $row;
    }

    /**
     * Date-change preview (§6.3 step 2): old → new date and the affected
     * buyer count, before the merchant confirms.
     * @return array{window_id: string, variant_id: string, old_date: string|null, new_date: string|null, affected_buyers: int, affected_orders: list<string>}
     */
    public function changeDatePreview(CommerceScope $scope, string $id, ?string $newDate): array
    {
        $window = $this->windowRowById($id);
        if ($window === null) throw new \InvalidArgumentException('Pre-order window not found');
        ExtensionScope::assertScoped($window, $scope);
        $new = $this->validateDate($newDate);
        $affected = $this->affectedQueueRows(Arr::str($window, 'store_id'), Arr::str($window, 'channel_id'), Arr::str($window, 'variant_id'));
        $orders = [];
        foreach ($affected as $row) $orders[] = Arr::str($row, 'order_id');
        return [
            'window_id' => $id,
            'variant_id' => Arr::str($window, 'variant_id'),
            'old_date' => Arr::nullableStr($window, 'expected_date'),
            'new_date' => $new,
            'affected_buyers' => count($affected),
            'affected_orders' => array_values(array_unique($orders)),
        ];
    }

    /**
     * Date-change confirm (§6.3 step 3): version bumps, affected queue
     * rows take the live date, a history row is written atomically with
     * the change, and every affected buyer gets `preorder_date_changed`
     * (unless `notify_on_date_change` is off — still writes history).
     * `expected_date_at_order` is never rewritten. Clearing the date
     * (→ TBC) runs the same flow with new date = TBC.
     * @return array<string, mixed>
     */
    public function changeDate(CommerceScope $scope, string $id, ?string $newDate, string $actor): array
    {
        $window = $this->windowRowById($id);
        if ($window === null) throw new \InvalidArgumentException('Pre-order window not found');
        ExtensionScope::assertScoped($window, $scope);
        $new = $this->validateDate($newDate);
        $old = Arr::nullableStr($window, 'expected_date');
        $storeId = Arr::str($window, 'store_id');
        $channelId = Arr::str($window, 'channel_id');
        $variantId = Arr::str($window, 'variant_id');
        $affected = $this->affectedQueueRows($storeId, $channelId, $variantId);
        $notify = $this->settings($scope)['notify_on_date_change'] === 1;
        $now = $this->now();
        $historyId = Ids::new();
        Database::transaction(function () use ($id, $new, $old, $storeId, $channelId, $variantId, $actor, $now, $historyId, $window): void {
            Database::table('ext_preorder_windows')->where('id', $id)->update([
                'expected_date' => $new,
                'version' => Arr::int($window, 'version', 1) + 1,
                'updated_at' => $now,
            ]);
            Database::table('ext_preorder_queue')
                ->where('store_id', $storeId)->where('channel_id', $channelId)->where('variant_id', $variantId)
                ->where('state', 'queued')
                ->update(['expected_date_current' => $new, 'updated_at' => $now]);
            Database::table('ext_preorder_queue')
                ->where('store_id', $storeId)->where('channel_id', $channelId)->where('variant_id', $variantId)
                ->where('state', 'allocated')
                ->update(['expected_date_current' => $new, 'updated_at' => $now]);
            Database::table('ext_preorder_date_history')->insert([
                'id' => $historyId, 'store_id' => $storeId, 'channel_id' => $channelId,
                'window_id' => $id, 'variant_id' => $variantId,
                'old_date' => $old, 'new_date' => $new, 'actor' => $actor,
                'notified_count' => 0, 'created_at' => $now,
            ]);
        });
        $notified = 0;
        if ($notify) {
            foreach ($affected as $row) {
                if ($this->sendDateChangedMail($row, $old, $new)) $notified++;
            }
            Database::table('ext_preorder_date_history')->where('id', $historyId)->update(['notified_count' => $notified]);
        }
        self::clearWindowCache();
        $updated = $this->windowRowById($id);
        if ($updated === null) throw new \RuntimeException('Pre-order window could not be updated');
        return $updated + ['notified_count' => $notified, 'affected_buyers' => count($affected)];
    }

    /** @param array<string, mixed> $queueRow */
    private function sendDateChangedMail(array $queueRow, ?string $oldDate, ?string $newDate): bool
    {
        $order = $this->orderRow(Arr::str($queueRow, 'order_id'));
        $email = $this->buyerEmail($queueRow, $order);
        if ($email === null) return false;
        $line = $this->orderLineRow(Arr::str($queueRow, 'order_line_id'));
        return $this->sendMail('preorder.date_changed', $email, [
            'customer_name' => $this->buyerName($queueRow, $order),
            'product_name' => $line === null ? 'your item' : Arr::str($line, 'name', 'your item'),
            'old_date' => $oldDate ?? 'to be confirmed',
            'new_date' => $newDate ?? 'to be confirmed',
            'order_number' => $order === null ? '' : Arr::str($order, 'number'),
            'order_url' => $order === null ? '' : $this->guestOrderUrl($order),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function affectedQueueRows(string $storeId, string $channelId, string $variantId): array
    {
        return $this->rows(
            "SELECT * FROM ext_preorder_queue WHERE store_id = ? AND channel_id = ? AND variant_id = ? AND state IN ('queued', 'allocated') ORDER BY queue_seq ASC",
            [$storeId, $channelId, $variantId]
        );
    }

    /** @return array<string, mixed> */
    public function closeWindow(CommerceScope $scope, string $id, string $actor): array
    {
        return $this->setWindowStatus($scope, $id, 'closed');
    }

    /** @return array<string, mixed> */
    public function reopenWindow(CommerceScope $scope, string $id, string $actor): array
    {
        return $this->setWindowStatus($scope, $id, 'open');
    }

    /** @return array<string, mixed> */
    private function setWindowStatus(CommerceScope $scope, string $id, string $status): array
    {
        $window = $this->windowRowById($id);
        if ($window === null) throw new \InvalidArgumentException('Pre-order window not found');
        ExtensionScope::assertScoped($window, $scope);
        Database::table('ext_preorder_windows')->where('id', $id)->update(['status' => $status, 'updated_at' => $this->now()]);
        self::clearWindowCache();
        $row = $this->windowRowById($id);
        if ($row === null) throw new \RuntimeException('Pre-order window could not be updated');
        return $row;
    }

    /**
     * Manual allocate (§6.2 / T5): whole line only, actor + reason are
     * mandatory and land in the allocation log. The queue order never
     * changes — `queue_seq` is untouched, so A stays ahead of B.
     * @return array<string, mixed>
     */
    public function manualAllocate(CommerceScope $scope, string $queueId, string $actor, string $reason): array
    {
        if (trim($reason) === '') throw new \InvalidArgumentException('A reason is required to manually allocate a pre-order');
        $row = $this->queueRowById($queueId);
        if ($row === null) throw new \InvalidArgumentException('Pre-order not found');
        ExtensionScope::assertScoped($row, $scope);
        if (Arr::str($row, 'state') !== 'queued') {
            throw new \InvalidArgumentException('Only queued pre-orders can be allocated (state: ' . Arr::str($row, 'state') . ')');
        }
        $qty = Arr::int($row, 'qty');
        $variantId = Arr::str($row, 'variant_id');
        $stockBefore = $this->availableQty($variantId);
        $now = $this->now();
        // State + log are one unit: a failed log insert must not leave an
        // allocated row with no audit trail (the mail below stays outside
        // the transaction — it is a side effect, not state).
        Database::transaction(function () use ($queueId, $row, $qty, $variantId, $stockBefore, $actor, $reason, $now): void {
            $updated = Database::table('ext_preorder_queue')
                ->where('id', $queueId)->where('state', 'queued')
                ->update(['state' => 'allocated', 'qty_allocated' => $qty, 'allocated_at' => $now, 'updated_at' => $now]);
            if ($updated !== 1) throw new \RuntimeException('Pre-order changed while allocating; please retry');
            Database::table('ext_preorder_allocation_log')->insert([
                'id' => Ids::new(), 'store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id'),
                'queue_id' => $queueId, 'order_id' => Arr::str($row, 'order_id'), 'variant_id' => $variantId,
                'qty' => $qty, 'action' => 'manual', 'run_id' => 'manual-' . Ids::new(),
                'stock_before' => $stockBefore, 'stock_after' => max(0, $stockBefore - $qty),
                'actor' => $actor, 'reason' => $reason, 'created_at' => $now,
            ]);
        });
        $order = $this->orderRow(Arr::str($row, 'order_id'));
        $email = $this->buyerEmail($row, $order);
        if ($email !== null) {
            $line = $this->orderLineRow(Arr::str($row, 'order_line_id'));
            $this->sendMail('preorder.ready', $email, [
                'customer_name' => $this->buyerName($row, $order),
                'product_name' => $line === null ? 'your item' : Arr::str($line, 'name', 'your item'),
                'order_number' => $order === null ? '' : Arr::str($order, 'number'),
                'order_url' => $order === null ? '' : $this->guestOrderUrl($order),
            ]);
        }
        $updated_row = $this->queueRowById($queueId);
        if ($updated_row === null) throw new \RuntimeException('Pre-order could not be allocated');
        return $this->enrichQueueRow($updated_row);
    }

    /**
     * Merchant cancel (§6.2 / T19): marks the queue row `cancelled` with
     * a mandatory reason and sends `preorder_cancelled`. The plugin never
     * moves money — the response carries the order identity so the admin
     * UI links to the core order refund screen.
     * @return array<string, mixed>
     */
    public function cancelQueueRow(CommerceScope $scope, string $queueId, string $actor, string $reason): array
    {
        if (trim($reason) === '') throw new \InvalidArgumentException('A reason is required to cancel a pre-order');
        $row = $this->queueRowById($queueId);
        if ($row === null) throw new \InvalidArgumentException('Pre-order not found');
        ExtensionScope::assertScoped($row, $scope);
        $state = Arr::str($row, 'state');
        if ($state !== 'queued' && $state !== 'allocated') {
            throw new \InvalidArgumentException('Only queued or allocated pre-orders can be cancelled (state: ' . $state . ')');
        }
        $now = $this->now();
        $available = $this->availableQty(Arr::str($row, 'variant_id'));
        // State + log are one unit (same atomicity rule as
        // manualAllocate): a failed log insert must not leave a cancelled
        // row with no audit trail. The mail below stays outside the
        // transaction — it is a side effect, not state.
        Database::transaction(function () use ($queueId, $row, $reason, $available, $actor, $now): void {
            Database::table('ext_preorder_queue')->where('id', $queueId)->update([
                'state' => 'cancelled', 'cancelled_at' => $now, 'cancel_reason' => $reason, 'updated_at' => $now,
            ]);
            Database::table('ext_preorder_allocation_log')->insert([
                'id' => Ids::new(), 'store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id'),
                'queue_id' => $queueId, 'order_id' => Arr::str($row, 'order_id'), 'variant_id' => Arr::str($row, 'variant_id'),
                'qty' => Arr::int($row, 'qty'), 'action' => 'cancel', 'run_id' => 'manual-' . Ids::new(),
                'stock_before' => $available, 'stock_after' => $available,
                'actor' => $actor, 'reason' => $reason, 'created_at' => $now,
            ]);
        });
        $order = $this->orderRow(Arr::str($row, 'order_id'));
        $email = $this->buyerEmail($row, $order);
        if ($email !== null) {
            $line = $this->orderLineRow(Arr::str($row, 'order_line_id'));
            $this->sendMail('preorder.cancelled', $email, [
                'customer_name' => $this->buyerName($row, $order),
                'product_name' => $line === null ? 'your item' : Arr::str($line, 'name', 'your item'),
                'cancel_reason' => $reason,
                'order_number' => $order === null ? '' : Arr::str($order, 'number'),
                'order_url' => $order === null ? '' : $this->guestOrderUrl($order),
            ]);
        }
        $updated = $this->queueRowById($queueId);
        if ($updated === null) throw new \RuntimeException('Pre-order could not be cancelled');
        $out = $this->enrichQueueRow($updated);
        $out['order_id'] = Arr::str($row, 'order_id');
        $out['refund_note'] = 'Cancelling the pre-order does not refund the buyer — refund from the order screen.';
        return $out;
    }

    /**
     * Admin "Run allocation now" (§7): the platform scan, reused verbatim
     * (same FIFO walk, same result shape, same `preorders` key semantics).
     * @return array<string, mixed>
     */
    public function runAllocation(CommerceScope $scope): array
    {
        return (new PreorderScheduledScan())->scan(100, false);
    }

    // ------------------------------------------------------------ row helpers

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        // Database::select() returns list<array<string, mixed>> (PDO
        // FETCH_ASSOC); no key normalisation is needed.
        return array_values(Database::select($sql, $params));
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** @return array<string, mixed>|null */
    private function productRow(string $productId): ?array
    {
        return $this->firstRow('SELECT * FROM products WHERE id = ?', [$productId]);
    }

    /** @return array<string, mixed>|null */
    private function variantRow(string $variantId): ?array
    {
        return $this->firstRow('SELECT * FROM product_variants WHERE id = ?', [$variantId]);
    }

    /** @return array<string, mixed>|null */
    private function orderRow(string $orderId): ?array
    {
        return $this->firstRow('SELECT * FROM orders WHERE id = ?', [$orderId]);
    }

    /** @return list<array<string, mixed>> */
    private function orderLineRows(string $orderId): array
    {
        // NOTE: no ORDER BY created_at — core `order_lines` has no
        // created_at column. Order is irrelevant here: callers key by
        // variant_id.
        return $this->rows('SELECT * FROM order_lines WHERE order_id = ?', [$orderId]);
    }

    /** @return array<string, mixed>|null */
    private function orderLineRow(string $orderLineId): ?array
    {
        return $this->firstRow('SELECT * FROM order_lines WHERE id = ?', [$orderLineId]);
    }

    /** @return array<string, mixed>|null */
    private function customerRow(string $customerId): ?array
    {
        return $this->firstRow('SELECT * FROM customers WHERE id = ?', [$customerId]);
    }

    /** @return array<string, mixed>|null */
    private function windowRowById(string $id): ?array
    {
        if ($id === '') return null;
        return $this->firstRow('SELECT * FROM ext_preorder_windows WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    private function windowRowForVariant(string $storeId, string $channelId, string $variantId): ?array
    {
        $key = $storeId . '|' . $channelId . '|' . $variantId;
        if (array_key_exists($key, self::$windowCache)) return self::$windowCache[$key];
        $row = $this->firstRow(
            'SELECT * FROM ext_preorder_windows WHERE store_id = ? AND channel_id = ? AND variant_id = ?',
            [$storeId, $channelId, $variantId]
        );
        self::$windowCache[$key] = $row;
        return $row;
    }

    /** @return array<string, mixed>|null */
    private function queueRowById(string $id): ?array
    {
        if ($id === '') return null;
        return $this->firstRow('SELECT * FROM ext_preorder_queue WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $queueRow
     * @param array<string, mixed>|null $order
     */
    private function buyerEmail(array $queueRow, ?array $order): ?string
    {
        $email = Arr::nullableStr($queueRow, 'guest_email');
        if ($email !== null && $email !== '') return $email;
        if ($order !== null) {
            $email = Arr::nullableStr($order, 'guest_email');
            if ($email !== null && $email !== '') return $email;
        }
        $customerId = $this->resolveProfileId(Arr::nullableStr($queueRow, 'customer_id'));
        if ($customerId === null) {
            // Queue row carries no member id (guest row, or a row written
            // before the B-02 canonicalization): fall back to the order
            // stamp, resolved the same way.
            $customerId = $order === null ? null : $this->resolveProfileId(Arr::nullableStr($order, 'customer_id'));
        }
        if ($customerId !== null && $customerId !== '') {
            $customer = $this->customerRow($customerId);
            if ($customer !== null) {
                $email = Arr::nullableStr($customer, 'email');
                if ($email !== null && $email !== '') return $email;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $queueRow
     * @param array<string, mixed>|null $order
     */
    private function buyerName(array $queueRow, ?array $order): string
    {
        $customerId = $this->resolveProfileId(Arr::nullableStr($queueRow, 'customer_id'));
        if ($customerId === null) {
            $customerId = $order === null ? null : $this->resolveProfileId(Arr::nullableStr($order, 'customer_id'));
        }
        if ($customerId !== null && $customerId !== '') {
            $customer = $this->customerRow($customerId);
            if ($customer !== null) {
                $name = Arr::str($customer, 'name', 'there');
                if ($name !== '') return $name;
            }
        }
        return 'there';
    }

    /**
     * Admin display row: buyer, product name from the order line, order
     * number, and the FIFO position among the variant's open rows.
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function enrichQueueRow(array $row): array
    {
        $variantId = Arr::str($row, 'variant_id');
        $position = 0;
        if ($variantId !== '') {
            $count = $this->firstRow(
                "SELECT COUNT(*) AS n FROM ext_preorder_queue WHERE store_id = ? AND channel_id = ? AND variant_id = ? AND state IN ('queued', 'allocated') AND queue_seq < ?",
                [Arr::str($row, 'store_id'), Arr::str($row, 'channel_id'), $variantId, Arr::int($row, 'queue_seq')]
            );
            $position = ($count === null ? 0 : Arr::int($count, 'n')) + 1;
        }
        $order = $this->orderRow(Arr::str($row, 'order_id'));
        $line = $this->orderLineRow(Arr::str($row, 'order_line_id'));
        $buyer = $this->buyerEmail($row, $order) ?? Arr::str($row, 'customer_id');
        return [
            'id' => Arr::str($row, 'id'),
            'buyer' => $buyer,
            'product' => $line === null ? '' : Arr::str($line, 'name'),
            'variant_id' => $variantId,
            'qty' => (string) Arr::int($row, 'qty'),
            'order_number' => $order !== null ? Arr::str($order, 'number') : Arr::str($row, 'order_number'),
            'order_id' => Arr::str($row, 'order_id'),
            'expected_date_current' => Arr::nullableStr($row, 'expected_date_current') ?? 'to be confirmed',
            'expected_date_at_order' => Arr::nullableStr($row, 'expected_date_at_order') ?? 'to be confirmed',
            'state' => Arr::str($row, 'state'),
            'queue_position' => (string) $position,
            'allocated_at' => Arr::nullableStr($row, 'allocated_at') ?? '',
            'fulfilled_at' => Arr::nullableStr($row, 'fulfilled_at') ?? '',
            'cancelled_at' => Arr::nullableStr($row, 'cancelled_at') ?? '',
        ];
    }

    private function validateDate(?string $value): ?string
    {
        if ($value === null || trim($value) === '') return null;
        $value = trim($value);
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('expected_date must be a YYYY-MM-DD date');
        }
        return $value;
    }
}
