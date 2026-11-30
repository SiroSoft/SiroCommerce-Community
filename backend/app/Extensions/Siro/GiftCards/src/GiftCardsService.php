<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GiftCards;

use App\Models\Extension;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Promotion\Application\GiftCreditService;
use App\Repositories\CartRepository;
use App\Repositories\OrderRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Event;

/**
 * Free Gift Card Purchase (siro/gift-cards).
 *
 * Shoppers buy gift cards: a `virtual` product + variant-per-denomination
 * on an admin allowlist, recipient captured on the PDP into an intent
 * row (preorder pattern), re-keyed to purchase rows on `order.placed`,
 * and issued on `payment.captured` ONLY — never `order.paid` (no core
 * emit) and never `order.placed` (unpaid). Bearer codes come from the
 * core gift-credit ledger via `GiftCreditService::issueCredit()`; this
 * plugin owns no balance and never writes `gift_credits` /
 * `gift_credit_ledger` directly.
 *
 * Exactly-once (§1.1): the ledger replays on the unique idempotency
 * key `gift-issue:<order>:<line>:<unit>`; the purchase row is flipped
 * to `issued` only from `pending_issue`, so a double emit replays the
 * same credit and skips the delivery. Delivery is claimed the same way
 * on `ext_gift_cards_deliveries` before sending.
 *
 * Reads use `Database::select()` (never `Database::first()` — the
 * platform PLATFORM-BUG-1: a leftover active statement breaks
 * SQLITE_LOCKED on DROP TABLE during uninstall-with-remove-data).
 */
final class GiftCardsService
{
    public const EXTENSION_ID = 'siro/gift-cards';
    public const PRO_EXTENSION_ID = 'siro/gift-cards-pro';

    public const EVENT_DUE = 'gift-cards.due';
    public const MAIL_EVENT_ISSUED = 'gift-cards.issued';
    public const MAIL_EVENT_RESENT = 'gift-cards.resent';
    /** Emitted after `order.placed` row creation so Pro can record its schedule rows (review-requests.enqueued pattern). */
    public const EVENT_PURCHASE_CREATED = 'gift-cards.purchase-created';

    public const DEFAULT_MIN_AMOUNT_MINOR = 50000;
    public const DEFAULT_MAX_AMOUNT_MINOR = 5000000;
    public const DEFAULT_MAX_UNITS_PER_LINE = 5;
    public const DEFAULT_EXPIRY_MONTHS = 12;
    public const DEFAULT_MAX_PURCHASES_PER_BUYER_PER_DAY = 5;
    public const DEFAULT_MAX_PURCHASES_PER_SESSION_PER_HOUR = 10;
    public const MAX_DELIVERY_ATTEMPTS = 3;
    public const RESEND_COOLDOWN_SECONDS = 3600;
    public const INTENT_ORPHAN_DAYS = 7;

    private ?CustomerEngagementService $engagement = null;

    public static function storefrontBaseUrl(): string
    {
        $url = trim((string) (Env::get('STOREFRONT_URL', '') !== '' ? Env::get('STOREFRONT_URL', '') : Env::get('APP_URL', 'https://ecommerce.sirophp.com')));
        return rtrim($url, '/') ?: 'https://ecommerce.sirophp.com';
    }

    public static function redeemUrl(): string
    {
        return self::storefrontBaseUrl() . '/checkout';
    }

    public static function maskCode(string $code): string
    {
        $code = strtoupper(trim($code));
        if ($code === '') return '';
        $last4 = substr($code, -4);
        return 'GC-••••-••' . $last4;
    }

    // ------------------------------------------------------------ scope

    public function tablesPresent(): bool
    {
        foreach (['ext_gift_cards_settings', 'ext_gift_cards_cart_intents', 'ext_gift_cards_orders', 'ext_gift_cards_deliveries'] as $table) {
            if (!\Siro\Core\Schema::hasTable($table)) return false;
        }
        return true;
    }

    /** @return array{store_id: string, channel_id: string} */
    public static function defaultScope(): array
    {
        return ['store_id' => 'default', 'channel_id' => 'web'];
    }

    /**
     * @return array{enabled: int, product_ids: list<string>, min_amount_minor: int, max_amount_minor: int, max_units_per_line: int, default_expiry_months: int, max_purchases_per_buyer_per_day: int, max_purchases_per_session_per_hour: int}
     */
    public function settings(CommerceScope $scope): array
    {
        $defaults = [
            'enabled' => 1, 'product_ids' => [],
            'min_amount_minor' => self::DEFAULT_MIN_AMOUNT_MINOR,
            'max_amount_minor' => self::DEFAULT_MAX_AMOUNT_MINOR,
            'max_units_per_line' => self::DEFAULT_MAX_UNITS_PER_LINE,
            'default_expiry_months' => self::DEFAULT_EXPIRY_MONTHS,
            'max_purchases_per_buyer_per_day' => self::DEFAULT_MAX_PURCHASES_PER_BUYER_PER_DAY,
            'max_purchases_per_session_per_hour' => self::DEFAULT_MAX_PURCHASES_PER_SESSION_PER_HOUR,
        ];
        if (!$this->tablesPresent()) return $defaults;
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $row = $this->firstRow(
            'SELECT * FROM ext_gift_cards_settings WHERE store_id = ? AND channel_id = ?',
            [$storeId, $channelId]
        );
        if ($row === null) return $defaults;
        $productIds = [];
        $decoded = json_decode(Arr::str($row, 'product_ids_json', '[]'), true);
        if (is_array($decoded)) foreach ($decoded as $id) if (is_string($id) && $id !== '') $productIds[] = $id;
        return [
            'enabled' => Arr::int($row, 'enabled', 1) === 1 ? 1 : 0,
            'product_ids' => array_values(array_unique($productIds)),
            'min_amount_minor' => Arr::int($row, 'min_amount_minor', self::DEFAULT_MIN_AMOUNT_MINOR),
            'max_amount_minor' => Arr::int($row, 'max_amount_minor', self::DEFAULT_MAX_AMOUNT_MINOR),
            'max_units_per_line' => Arr::int($row, 'max_units_per_line', self::DEFAULT_MAX_UNITS_PER_LINE),
            'default_expiry_months' => Arr::int($row, 'default_expiry_months', self::DEFAULT_EXPIRY_MONTHS),
            'max_purchases_per_buyer_per_day' => Arr::int($row, 'max_purchases_per_buyer_per_day', self::DEFAULT_MAX_PURCHASES_PER_BUYER_PER_DAY),
            'max_purchases_per_session_per_hour' => Arr::int($row, 'max_purchases_per_session_per_hour', self::DEFAULT_MAX_PURCHASES_PER_SESSION_PER_HOUR),
        ];
    }

    public function isEnabled(CommerceScope $scope): bool
    {
        return self::isLifecycleEnabled() && $this->settings($scope)['enabled'] === 1;
    }

    public static function isLifecycleEnabled(): bool
    {
        try {
            $row = Extension::find(self::EXTENSION_ID);
            if ($row === null) return true;
            return ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }

    public static function isProEnabled(): bool
    {
        try {
            $row = Extension::find(self::PRO_EXTENSION_ID);
            if ($row === null) return false;
            return ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{enabled: int, product_ids: list<string>, min_amount_minor: int, max_amount_minor: int, max_units_per_line: int, default_expiry_months: int, max_purchases_per_buyer_per_day: int, max_purchases_per_session_per_hour: int}
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $current = $this->settings($scope);
        $next = [
            'enabled' => $this->asFlag($data['enabled'] ?? $current['enabled'], 'enabled'),
            'product_ids' => $current['product_ids'],
            'min_amount_minor' => $this->asInt($data['min_amount_minor'] ?? $current['min_amount_minor'], 'min_amount_minor', 0, 999999999),
            'max_amount_minor' => $this->asInt($data['max_amount_minor'] ?? $current['max_amount_minor'], 'max_amount_minor', 0, 999999999),
            'max_units_per_line' => $this->asInt($data['max_units_per_line'] ?? $current['max_units_per_line'], 'max_units_per_line', 1, 99),
            'default_expiry_months' => $this->asInt($data['default_expiry_months'] ?? $current['default_expiry_months'], 'default_expiry_months', 0, 24),
            'max_purchases_per_buyer_per_day' => $this->asInt($data['max_purchases_per_buyer_per_day'] ?? $current['max_purchases_per_buyer_per_day'], 'max_purchases_per_buyer_per_day', 0, 1000),
            'max_purchases_per_session_per_hour' => $this->asInt($data['max_purchases_per_session_per_hour'] ?? $current['max_purchases_per_session_per_hour'], 'max_purchases_per_session_per_hour', 0, 1000),
        ];
        if ($next['min_amount_minor'] > $next['max_amount_minor']) throw new \InvalidArgumentException('min_amount_minor must not exceed max_amount_minor');
        if (array_key_exists('product_ids', $data)) {
            $raw = $data['product_ids'];
            if (!is_array($raw)) throw new \InvalidArgumentException('product_ids must be a list of product ids');
            $ids = [];
            foreach ($raw as $id) {
                if (!is_string($id) || trim($id) === '') throw new \InvalidArgumentException('product_ids must be a list of product ids');
                $ids[] = trim($id);
            }
            $ids = array_values(array_unique($ids));
            foreach ($ids as $id) {
                $product = $this->productRow($id);
                if ($product === null) throw new \InvalidArgumentException('Product not found: ' . $id);
                if (Arr::str($product, 'type', 'simple') !== 'virtual') throw new \InvalidArgumentException('Product ' . $id . ' is not a virtual product');
            }
            $next['product_ids'] = $ids;
        }
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $now = $this->now();
        $existing = $this->firstRow(
            'SELECT id FROM ext_gift_cards_settings WHERE store_id = ? AND channel_id = ?',
            [$storeId, $channelId]
        );
        $payload = [
            'enabled' => $next['enabled'],
            'product_ids_json' => json_encode($next['product_ids'], JSON_THROW_ON_ERROR),
            'min_amount_minor' => $next['min_amount_minor'],
            'max_amount_minor' => $next['max_amount_minor'],
            'max_units_per_line' => $next['max_units_per_line'],
            'default_expiry_months' => $next['default_expiry_months'],
            'max_purchases_per_buyer_per_day' => $next['max_purchases_per_buyer_per_day'],
            'max_purchases_per_session_per_hour' => $next['max_purchases_per_session_per_hour'],
            'updated_at' => $now,
        ];
        if ($existing === null) {
            Database::table('ext_gift_cards_settings')->insert(array_merge([
                'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId, 'created_at' => $now,
            ], $payload));
        } else {
            Database::table('ext_gift_cards_settings')->where('id', Arr::str($existing, 'id'))->update($payload);
        }
        return $next;
    }

    public function seedSettings(CommerceScope $scope): void
    {
        if (!$this->tablesPresent()) return;
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $existing = $this->firstRow(
            'SELECT id FROM ext_gift_cards_settings WHERE store_id = ? AND channel_id = ?',
            [$storeId, $channelId]
        );
        if ($existing !== null) return;
        $now = $this->now();
        try {
            Database::table('ext_gift_cards_settings')->insert([
                'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId,
                'enabled' => 1, 'product_ids_json' => '[]',
                'min_amount_minor' => self::DEFAULT_MIN_AMOUNT_MINOR,
                'max_amount_minor' => self::DEFAULT_MAX_AMOUNT_MINOR,
                'max_units_per_line' => self::DEFAULT_MAX_UNITS_PER_LINE,
                'default_expiry_months' => self::DEFAULT_EXPIRY_MONTHS,
                'max_purchases_per_buyer_per_day' => self::DEFAULT_MAX_PURCHASES_PER_BUYER_PER_DAY,
                'max_purchases_per_session_per_hour' => self::DEFAULT_MAX_PURCHASES_PER_SESSION_PER_HOUR,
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

    /** @param mixed $value */
    private function asInt(mixed $value, string $key, int $min, int $max): int
    {
        if (is_int($value)) $int = $value;
        elseif (is_string($value) && ctype_digit(ltrim($value, '-'))) $int = (int) $value;
        else throw new \InvalidArgumentException('Setting ' . $key . ' must be an integer');
        if ($int < $min || $int > $max) throw new \InvalidArgumentException('Setting ' . $key . ' must be between ' . $min . ' and ' . $max);
        return $int;
    }

    // ------------------------------------------------------------ PDP read

    /**
     * Public PDP read: is this product a gift-card product, and what are
     * its denominations (one variant = one denomination, core-priced)?
     * @return array{product_id: string, is_gift_card: bool, reason: string, min_amount_minor: int, max_amount_minor: int, denominations: list<array{variant_id: string, sku: string, price_minor: int, purchasable: bool}>}
     */
    public function productStatus(CommerceScope $scope, string $productId): array
    {
        $settings = $this->settings($scope);
        $out = [
            'product_id' => $productId, 'is_gift_card' => false, 'reason' => '',
            'min_amount_minor' => $settings['min_amount_minor'], 'max_amount_minor' => $settings['max_amount_minor'],
            'denominations' => [],
        ];
        $product = $this->productRow($productId);
        if ($product === null) {
            $out['reason'] = 'Product not found.';
            return $out;
        }
        if (!$this->isEnabled($scope)) {
            $out['reason'] = 'Gift cards are disabled.';
            return $out;
        }
        if (!in_array($productId, $settings['product_ids'], true)) {
            $out['reason'] = 'This product is not sold as a gift card.';
            return $out;
        }
        if (Arr::str($product, 'type', 'simple') !== 'virtual') {
            $out['reason'] = 'This product is not a virtual product.';
            return $out;
        }
        $out['is_gift_card'] = true;
        foreach ($this->rows('SELECT id, sku, price_minor FROM product_variants WHERE product_id = ? ORDER BY price_minor ASC', [$productId]) as $variant) {
            $price = Arr::int($variant, 'price_minor');
            $out['denominations'][] = [
                'variant_id' => Arr::str($variant, 'id'),
                'sku' => Arr::str($variant, 'sku'),
                'price_minor' => $price,
                'purchasable' => $price >= $settings['min_amount_minor'] && $price <= $settings['max_amount_minor'],
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------ intents

    /**
     * Create (or update) the recipient intent for a cart + variant.
     * The block POSTs this first, then adds the variant via the core cart
     * API; a cart-add failure deletes the intent (best-effort, orphans
     * are swept by the due tick). Throws InvalidArgumentException (→ 422)
     * or GiftCardsRateLimited (→ 429, generic message — never teaches a
     * card tester the rule).
     * @param array<string, mixed> $data
     * @return array{cart_id: string, access_token: string, variant_id: string, recipient_email: string, deliver_at: string|null}
     */
    public function createIntent(CommerceScope $scope, array $data, string $sessionHash): array
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        if (!$this->isEnabled($scope)) throw new \InvalidArgumentException('Gift cards are disabled.');
        $variantId = Arr::str($data, 'variant_id');
        if ($variantId === '') throw new \InvalidArgumentException('variant_id is required');
        $recipientEmail = strtolower(trim(Arr::str($data, 'recipient_email')));
        if ($recipientEmail === '' || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('A valid recipient email is required');
        $recipientName = trim(Arr::str($data, 'recipient_name'));
        if ($recipientName === '') {
            $local = strstr($recipientEmail, '@', true);
            $recipientName = is_string($local) && $local !== '' ? $local : null;
        }
        $message = trim(Arr::str($data, 'message'));
        if (mb_strlen($message) > 500) throw new \InvalidArgumentException('The gift message must be 500 characters or fewer');
        $deliverAt = Arr::nullableStr($data, 'deliver_at');
        if ($deliverAt !== null && $deliverAt !== '') {
            $ts = strtotime($deliverAt);
            if ($ts === false || $ts <= time()) throw new \InvalidArgumentException('deliver_at must be a future date');
            // A future date is a Pro feature: without Pro the delivery is
            // immediate, so a stale date must never delay a Free send.
            if (!self::isProEnabled()) $deliverAt = null;
            else $deliverAt = date('Y-m-d H:i:s', $ts);
        } else {
            $deliverAt = null;
        }
        $variant = $this->variantRow($variantId);
        if ($variant === null) throw new \InvalidArgumentException('Variant not found');
        $productId = Arr::str($variant, 'product_id');
        $product = $this->productRow($productId);
        if ($product === null) throw new \InvalidArgumentException('Product not found');
        if (Arr::str($product, 'type', 'simple') !== 'virtual') throw new \InvalidArgumentException('This product is not a virtual product');
        $settings = $this->settings($scope);
        if (!in_array($productId, $settings['product_ids'], true)) throw new \InvalidArgumentException('This product is not sold as a gift card');
        $price = Arr::int($variant, 'price_minor');
        if ($price < $settings['min_amount_minor'] || $price > $settings['max_amount_minor']) throw new \InvalidArgumentException('This denomination is outside the allowed gift-card amount range');

        // Velocity (d): intents per session hash per rolling hour.
        $since = date('Y-m-d H:i:s', time() - 3600);
        $recent = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_gift_cards_cart_intents WHERE session_hash = ? AND created_at >= ?',
            [$sessionHash, $since]
        );
        if ($recent !== null && Arr::int($recent, 'n') >= $settings['max_purchases_per_session_per_hour']) {
            throw new GiftCardsRateLimited();
        }
        // Velocity (c): purchases per buyer email per rolling 24h — only
        // when the block knows the buyer (signed-in); guests are held at
        // issue time instead (see issueRows()).
        $buyerEmail = strtolower(trim(Arr::str($data, 'buyer_email')));
        if ($buyerEmail !== '' && filter_var($buyerEmail, FILTER_VALIDATE_EMAIL) !== false) {
            $dayAgo = date('Y-m-d H:i:s', time() - 86400);
            $bought = $this->firstRow(
                "SELECT COUNT(*) AS n FROM ext_gift_cards_orders WHERE buyer_email = ? AND created_at >= ? AND status IN ('pending_issue', 'issued')",
                [$buyerEmail, $dayAgo]
            );
            if ($bought !== null && Arr::int($bought, 'n') >= $settings['max_purchases_per_buyer_per_day']) {
                throw new GiftCardsRateLimited();
            }
        }

        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $repo = new CartRepository();
        $cartId = Arr::str($data, 'cart_id');
        $cartToken = Arr::nullableStr($data, 'cart_token');
        $accessToken = '';
        if ($cartId !== '') {
            if ($cartToken === null || $cartToken === '' || !$repo->accessTokenIsValid($cartId, $cartToken)) {
                throw new \RuntimeException('Cart access is not authorized');
            }
            $cart = $repo->findCart($cartId);
            if ($cart === null || Arr::str($cart, 'state') !== 'open') throw new \InvalidArgumentException('Cart is not available');
            $accessToken = $cartToken;
        } else {
            $opened = $this->cartService()->open(null, $scope->currency);
            $cartId = Arr::str($opened, 'id');
            $accessToken = Arr::str($opened, 'access_token');
            if ($cartId === '' || $accessToken === '') throw new \RuntimeException('Cart could not be created');
        }

        $now = $this->now();
        $existing = $this->firstRow(
            'SELECT id FROM ext_gift_cards_cart_intents WHERE store_id = ? AND channel_id = ? AND cart_id = ? AND variant_id = ?',
            [$storeId, $channelId, $cartId, $variantId]
        );
        $payload = [
            'recipient_name' => $recipientName, 'recipient_email' => $recipientEmail,
            'message' => $message === '' ? null : $message,
            'session_hash' => $sessionHash, 'deliver_at' => $deliverAt, 'updated_at' => $now,
        ];
        if ($existing === null) {
            Database::table('ext_gift_cards_cart_intents')->insert(array_merge([
                'id' => Ids::new(), 'store_id' => $storeId, 'channel_id' => $channelId,
                'cart_id' => $cartId, 'variant_id' => $variantId, 'product_id' => $productId,
                'created_at' => $now,
            ], $payload));
        } else {
            Database::table('ext_gift_cards_cart_intents')->where('id', Arr::str($existing, 'id'))->update($payload);
        }
        return [
            'cart_id' => $cartId, 'access_token' => $accessToken, 'variant_id' => $variantId,
            'recipient_email' => $recipientEmail, 'deliver_at' => $deliverAt,
        ];
    }

    /**
     * Edit the recipient on an intent (cart slot). Token-gated by the
     * cart access token, like the preorder cart read.
     * @param array<string, mixed> $data
     * @return array{cart_id: string, variant_id: string, recipient_email: string}
     */
    public function updateIntent(string $cartId, ?string $token, array $data): array
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        if ($cartId === '' || $token === null || $token === '') throw new \RuntimeException('Cart access is not authorized');
        $repo = new CartRepository();
        if (!$repo->accessTokenIsValid($cartId, $token)) throw new \RuntimeException('Cart access is not authorized');
        $variantId = Arr::str($data, 'variant_id');
        if ($variantId === '') throw new \InvalidArgumentException('variant_id is required');
        $recipientEmail = strtolower(trim(Arr::str($data, 'recipient_email')));
        if ($recipientEmail === '' || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('A valid recipient email is required');
        $recipientName = trim(Arr::str($data, 'recipient_name'));
        $message = trim(Arr::str($data, 'message'));
        if (mb_strlen($message) > 500) throw new \InvalidArgumentException('The gift message must be 500 characters or fewer');
        $intent = $this->firstRow(
            'SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ? AND variant_id = ?',
            [$cartId, $variantId]
        );
        if ($intent === null) throw new \InvalidArgumentException('Gift card intent not found');
        Database::table('ext_gift_cards_cart_intents')->where('id', Arr::str($intent, 'id'))->update([
            'recipient_name' => $recipientName === '' ? null : $recipientName,
            'recipient_email' => $recipientEmail,
            'message' => $message === '' ? null : $message,
            'updated_at' => $this->now(),
        ]);
        return ['cart_id' => $cartId, 'variant_id' => $variantId, 'recipient_email' => $recipientEmail];
    }

    public function deleteIntent(string $cartId, ?string $token, string $variantId): void
    {
        if (!$this->tablesPresent()) return;
        if ($cartId === '' || $token === null || $token === '') throw new \RuntimeException('Cart access is not authorized');
        if (!(new CartRepository())->accessTokenIsValid($cartId, $token)) throw new \RuntimeException('Cart access is not authorized');
        Database::table('ext_gift_cards_cart_intents')->where('cart_id', $cartId)->where('variant_id', $variantId)->delete();
    }

    /**
     * Cart-stage read for the cart/checkout pages: gift-card lines in
     * this cart with their recipient. Token-gated by the cart access
     * token (preorder pattern).
     * @return array{cart_id: string, has_gift_cards: bool, lines: list<array<string, mixed>>}
     */
    public function cartGiftCards(string $cartId, ?string $token): array
    {
        if ($cartId === '' || $token === null || $token === '') throw new \RuntimeException('Cart access is not authorized');
        $repo = new CartRepository();
        if (!$repo->accessTokenIsValid($cartId, $token)) throw new \RuntimeException('Cart access is not authorized');
        $lines = [];
        $hasGift = false;
        foreach ($repo->lines($cartId) as $line) {
            $variantId = Arr::str($line, 'variant_id');
            $intent = $this->firstRow(
                'SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ? AND variant_id = ?',
                [$cartId, $variantId]
            );
            if ($intent === null) continue;
            $hasGift = true;
            $lines[] = [
                'cart_line_id' => Arr::str($line, 'id'),
                'variant_id' => $variantId,
                'name' => Arr::str($line, 'name'),
                'qty' => Arr::int($line, 'qty'),
                'unit_price_minor' => Arr::int($line, 'unit_price_minor'),
                'recipient_name' => Arr::nullableStr($intent, 'recipient_name'),
                'recipient_email' => Arr::str($intent, 'recipient_email'),
                'message' => Arr::nullableStr($intent, 'message'),
                'deliver_at' => Arr::nullableStr($intent, 'deliver_at'),
            ];
        }
        return ['cart_id' => $cartId, 'has_gift_cards' => $hasGift, 'lines' => $lines];
    }

    // ------------------------------------------------------------ hooks

    /**
     * `order.placed` (SPEC §8.3): re-key intents → one purchase row per unit. Never throws.
     * @param array<string, mixed> $payload
     */
    public function onOrderPlaced(array $payload): void
    {
        try {
            $this->handleOrderPlaced($payload);
        } catch (\Throwable $exception) {
            error_log('[gift-cards] order.placed listener failed: ' . $exception->getMessage());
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
        $order = $this->orderRow($orderId);
        if ($order === null) return;
        $storeId = Arr::str($order, 'store_id', 'default') !== '' ? Arr::str($order, 'store_id', 'default') : 'default';
        $channelId = Arr::str($order, 'channel_id', 'web') !== '' ? Arr::str($order, 'channel_id', 'web') : 'web';
        $scope = new CommerceScope($storeId, $channelId, 'en', Arr::str($order, 'currency', 'VND'));
        $settings = $this->settings($scope);
        $intents = [];
        foreach ($this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ? ORDER BY created_at ASC', [$cartId]) as $intent) {
            $intents[Arr::str($intent, 'variant_id')] = $intent;
        }
        // B-02 (preorder precedent): member-placed orders are stamped
        // with the auth user id; canonicalize to the profile id so the
        // my-account list (which queries by profile id) matches.
        $customerId = $this->resolveProfileId(Arr::nullableStr($order, 'customer_id'));
        $guestEmail = Arr::nullableStr($order, 'guest_email');
        $buyerEmail = $guestEmail;
        $buyerName = 'Someone';
        if ($customerId !== null && $customerId !== '') {
            $customer = $this->customerRow($customerId);
            if ($customer !== null) {
                if ($buyerEmail === null) $buyerEmail = Arr::nullableStr($customer, 'email');
                $buyerName = Arr::str($customer, 'name', 'Someone') !== '' ? Arr::str($customer, 'name', 'Someone') : 'Someone';
            }
        }
        if ($buyerEmail === null || $buyerEmail === '') return;
        $createdIds = [];
        foreach ($this->orderLineRows($orderId) as $line) {
            $variantId = Arr::str($line, 'variant_id');
            $variant = $this->variantRow($variantId);
            if ($variant === null) continue;
            $productId = Arr::str($variant, 'product_id');
            $product = $this->productRow($productId);
            if ($product === null) continue;
            if (Arr::str($product, 'type', 'simple') !== 'virtual') continue;
            if (!in_array($productId, $settings['product_ids'], true)) continue;
            if (Arr::str($line, 'product_type', 'simple') !== 'virtual') continue;
            $qty = Arr::int($line, 'qty');
            if ($qty <= 0) continue;
            $intent = $intents[$variantId] ?? null;
            $recipientEmail = $intent === null ? $buyerEmail : Arr::str($intent, 'recipient_email');
            $recipientName = $intent === null ? $buyerName : Arr::nullableStr($intent, 'recipient_name');
            $message = $intent === null ? null : Arr::nullableStr($intent, 'message');
            $deliverAt = $intent === null ? null : Arr::nullableStr($intent, 'deliver_at');
            $flag = $intent === null ? 'no_recipient_intent' : null;
            $units = min($qty, $settings['max_units_per_line']);
            $now = $this->now();
            for ($unit = 0; $unit < $units; $unit++) {
                $id = Ids::new();
                try {
                    Database::table('ext_gift_cards_orders')->insert([
                        'id' => $id, 'store_id' => $storeId, 'channel_id' => $channelId,
                        'order_id' => $orderId, 'order_line_id' => Arr::str($line, 'id'),
                        'unit_index' => $unit, 'buyer_customer_id' => $customerId,
                        'buyer_email' => $buyerEmail,
                        'recipient_name' => $recipientName, 'recipient_email' => $recipientEmail,
                        'message' => $message, 'amount_minor' => Arr::int($line, 'unit_price_minor'),
                        'currency' => Arr::str($order, 'currency', 'VND'),
                        'credit_id' => null, 'code_masked' => null, 'status' => 'pending_issue',
                        'expires_at' => null, 'issued_at' => null,
                        'last_error' => $flag ?? ($qty > $units && $unit === $units - 1 ? 'units_over_max:' . $qty : null),
                        'deliver_at' => $deliverAt,
                        'idempotency_key' => $this->issueKey($orderId, Arr::str($line, 'id'), $unit),
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                } catch (\Throwable $exception) {
                    // Unique-violation race: another writer claimed this
                    // unit; the row exists, so there is nothing to heal.
                    error_log('[gift-cards] purchase row insert failed for order ' . $orderId . ': ' . $exception->getMessage());
                    continue;
                }
                $createdIds[] = $id;
            }
            if ($intent !== null) {
                Database::table('ext_gift_cards_cart_intents')->where('id', Arr::str($intent, 'id'))->delete();
            }
        }
        if ($createdIds !== []) {
            // Causal handoff for Pro (review-requests.enqueued pattern):
            // Pro must not depend on listener registration order.
            Event::emit(self::EVENT_PURCHASE_CREATED, ['order_id' => $orderId, 'rows' => $createdIds]);
        }
    }

    /** `payment.captured` (SPEC §1.1 — the ONLY issue trigger). Never throws. */
    public function onPaymentCaptured(mixed $payload): void
    {
        try {
            if (!is_array($payload)) return;
            $this->issueRowsForOrder(Arr::str(Arr::row($payload), 'order_id'));
        } catch (\Throwable $exception) {
            error_log('[gift-cards] payment.captured listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * Enable-time sweep (§9.1): re-evaluate every `pending_issue` row
     * whose order is settled — a capture that fired while the extension
     * was disabled issues here. Idempotent via the §1.1 claim; also
     * called by the due tick so a held batch recovers without a new
     * capture. Never throws. `$force` skips the lifecycle gate: the
     * lifecycle service boots the extension BEFORE flipping its state
     * row to `enabled`, so an unforced sweep at enable time would
     * always be a no-op — and the sweep exists precisely for that
     * moment. Safe: boot() only runs while the extension is being
     * enabled.
     * @return array{checked: int, issued: int, held: int}
     */
    public function sweepPendingIssues(bool $force = false): array
    {
        $counts = ['checked' => 0, 'issued' => 0, 'held' => 0];
        try {
            if (!$this->tablesPresent()) return $counts;
            if (!$force && !self::isLifecycleEnabled()) return $counts;
            $orderIds = [];
            foreach ($this->rows("SELECT DISTINCT order_id FROM ext_gift_cards_orders WHERE status = 'pending_issue' ORDER BY created_at ASC LIMIT 200") as $row) {
                $orderIds[] = Arr::str($row, 'order_id');
            }
            foreach ($orderIds as $orderId) {
                if ($orderId === '') continue;
                $counts['checked']++;
                $result = $this->issueRowsForOrder($orderId, $force);
                $counts['issued'] += $result['issued'];
                $counts['held'] += $result['held'];
            }
        } catch (\Throwable $exception) {
            error_log('[gift-cards] pending-issue sweep failed: ' . $exception->getMessage());
        }
        return $counts;
    }

    /**
     * Issue every `pending_issue` row of a settled order. Full-settlement
     * check (binding, §1.1): at least one payment, and every payment in
     * `captured|settled`. A partial capture leaves the rows pending; the
     * next capture re-evaluates them.
     * @return array{issued: int, held: int, voided_tender_abuse: int}
     */
    public function issueRowsForOrder(string $orderId, bool $force = false): array
    {
        $result = ['issued' => 0, 'held' => 0, 'voided_tender_abuse' => 0];
        if ($orderId === '' || !$this->tablesPresent()) return $result;
        if (!$force && !self::isLifecycleEnabled()) return $result;
        $order = $this->orderRow($orderId);
        if ($order === null) return $result;
        $payments = (new OrderRepository())->payments($orderId);
        if ($payments === []) return $result;
        foreach ($payments as $payment) {
            if (!in_array(Arr::str($payment, 'state'), ['captured', 'settled'], true)) return $result;
        }
        $rows = $this->rows(
            "SELECT * FROM ext_gift_cards_orders WHERE order_id = ? AND status = 'pending_issue' ORDER BY unit_index ASC",
            [$orderId]
        );
        if ($rows === []) return $result;
        $storeId = Arr::str($rows[0], 'store_id', 'default');
        $channelId = Arr::str($rows[0], 'channel_id', 'web');
        $scope = new CommerceScope($storeId, $channelId, 'en', Arr::str($order, 'currency', 'VND'));
        $settings = $this->settings($scope);
        // Velocity (c) at issue time (guest defence-in-depth): a buyer
        // who already holds the daily max in issued codes gets this batch
        // held, not issued. The next due tick re-evaluates the hold.
        $buyerEmail = Arr::str($rows[0], 'buyer_email');
        $dayAgo = date('Y-m-d H:i:s', time() - 86400);
        $issuedCount = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gift_cards_orders WHERE buyer_email = ? AND created_at >= ? AND status = 'issued'",
            [$buyerEmail, $dayAgo]
        );
        if ($issuedCount !== null && Arr::int($issuedCount, 'n') + count($rows) > $settings['max_purchases_per_buyer_per_day'] && $settings['max_purchases_per_buyer_per_day'] > 0) {
            foreach ($rows as $row) {
                Database::table('ext_gift_cards_orders')->where('id', Arr::str($row, 'id'))->update([
                    'last_error' => 'velocity_hold', 'updated_at' => $this->now(),
                ]);
                $result['held']++;
            }
            error_log('[gift-cards] velocity hold: order ' . $orderId . ' buyer ' . $buyerEmail . ' over daily cap');
            return $result;
        }
        $giftTenderUsed = $this->orderUsedGiftTender($order);
        $buyerName = $this->buyerNameForOrder($order);
        foreach ($rows as $row) {
            $rowId = Arr::str($row, 'id');
            $lineId = Arr::str($row, 'order_line_id');
            $unit = Arr::int($row, 'unit_index');
            $amount = Arr::int($row, 'amount_minor');
            $currency = Arr::str($row, 'currency', 'VND');
            $key = Arr::str($row, 'idempotency_key');
            if ($key === '') $key = $this->issueKey($orderId, $lineId, $unit);
            $expiresAt = $this->expiryFor($settings['default_expiry_months']);
            try {
                $credit = (new GiftCreditService())->issueCredit(null, null, 'gift', $amount, $currency, $key, $expiresAt, $orderId);
            } catch (\Throwable $exception) {
                error_log('[gift-cards] issue failed for order ' . $orderId . ' line ' . $lineId . ': ' . $exception->getMessage());
                Database::table('ext_gift_cards_orders')->where('id', $rowId)->update([
                    'status' => 'issue_failed', 'last_error' => substr($exception->getMessage(), 0, 200), 'updated_at' => $this->now(),
                ]);
                continue;
            }
            $creditId = Arr::str($credit, 'id');
            $code = Arr::str($credit, 'code');
            // Gift-with-gift (§3.1.7): the order paid with a gift code
            // while containing gift-card lines — circular value. The
            // code is voided before any delivery row exists, so it can
            // never be emailed or spent; the row is flagged for admin.
            if ($giftTenderUsed) {
                try {
                    (new GiftCreditService())->void($creditId);
                } catch (\Throwable $exception) {
                    error_log('[gift-cards] tender-abuse void failed for credit ' . $creditId . ': ' . $exception->getMessage());
                }
                Database::table('ext_gift_cards_orders')->where('id', $rowId)->update([
                    'status' => 'voided_tender_abuse', 'credit_id' => $creditId,
                    'code_masked' => self::maskCode($code), 'issued_at' => $this->now(),
                    'expires_at' => $expiresAt, 'updated_at' => $this->now(),
                ]);
                $result['voided_tender_abuse']++;
                continue;
            }
            // Local claim: only the first writer flips pending_issue →
            // issued. A concurrent double emit replays the same credit
            // at the ledger (same key) and its UPDATE affects 0 rows.
            $now = $this->now();
            $claimed = Database::connection()->prepare(
                "UPDATE ext_gift_cards_orders SET status = 'issued', credit_id = ?, code_masked = ?, issued_at = ?, expires_at = ?, updated_at = ? WHERE id = ? AND status = 'pending_issue'"
            );
            if (!($claimed instanceof \PDOStatement)) continue;
            $claimed->execute([$creditId, self::maskCode($code), $now, $expiresAt, $now, $rowId]);
            if ($claimed->rowCount() !== 1) continue;
            $result['issued']++;
            $this->createDeliveryRow($row, $now);
        }
        return $result;
    }

    /**
     * Re-issue one `issue_failed` row from the admin panel. Same ledger
     * key, so a retry after a partial failure replays, never double-mints.
     */
    public function reissueRow(string $giftOrderId): void
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $row = $this->firstRow("SELECT * FROM ext_gift_cards_orders WHERE id = ? AND status = 'issue_failed'", [$giftOrderId]);
        if ($row === null) throw new \InvalidArgumentException('No failed gift-card issue found');
        $this->issueRowsForOrder(Arr::str($row, 'order_id'));
    }

    /** @param array<string, mixed> $row */
    private function createDeliveryRow(array $row, string $now): void
    {
        $deliveryId = Ids::new();
        $storeId = Arr::str($row, 'store_id');
        $channelId = Arr::str($row, 'channel_id');
        $deliverAt = Arr::nullableStr($row, 'deliver_at');
        if ($deliverAt === null || $deliverAt === '' || strtotime($deliverAt) === false) $deliverAt = $now;
        try {
            Database::table('ext_gift_cards_deliveries')->insert([
                'id' => $deliveryId, 'store_id' => $storeId, 'channel_id' => $channelId,
                'gift_order_id' => Arr::str($row, 'id'),
                'recipient_email' => Arr::str($row, 'recipient_email'),
                'deliver_at' => $deliverAt, 'status' => 'pending', 'sent_at' => null,
                'attempts' => 0, 'last_error' => null,
                'idempotency_key' => 'gift-delivery:' . $storeId . ':' . $channelId . ':' . $deliveryId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            // Unique-violation race: the delivery row already exists.
            error_log('[gift-cards] delivery row insert failed for gift order ' . Arr::str($row, 'id') . ': ' . $exception->getMessage());
            return;
        }
        // Immediate send attempt (§3.1.5); a failure stays pending for
        // the due tick (§6.2). A future deliver_at (Pro schedule) is
        // never sent early — sendDelivery() re-checks the date.
        $this->sendDelivery($deliveryId);
    }

    /**
     * Send one delivery row. Claims the row first (UPDATE … WHERE
     * status = 'pending'), so a double tick cannot double-send; then
     * re-checks the purchase row is still `issued` and the credit still
     * `active` before sending.
     * @return 'sent'|'retried'|'failed'|'skipped'
     */
    public function sendDelivery(string $deliveryId): string
    {
        if (!$this->tablesPresent()) return 'skipped';
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', [$deliveryId]);
        if ($row === null) return 'skipped';
        if (Arr::str($row, 'status') !== 'pending') return 'skipped';
        $deliverAt = Arr::str($row, 'deliver_at');
        if ($deliverAt !== '' && strtotime($deliverAt) > time()) return 'skipped';
        $attempts = Arr::int($row, 'attempts') + 1;
        $claimed = Database::connection()->prepare(
            "UPDATE ext_gift_cards_deliveries SET attempts = ?, updated_at = ? WHERE id = ? AND status = 'pending'"
        );
        if (!($claimed instanceof \PDOStatement)) return 'skipped';
        $claimed->execute([$attempts, $this->now(), $deliveryId]);
        if ($claimed->rowCount() !== 1) return 'skipped';
        $purchase = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [Arr::str($row, 'gift_order_id')]);
        if ($purchase === null || Arr::str($purchase, 'status') !== 'issued') {
            $this->markDelivery($deliveryId, 'failed', 'purchase_not_issued', $attempts);
            return 'failed';
        }
        $creditId = Arr::str($purchase, 'credit_id');
        $credit = $creditId === '' ? null : (new GiftCreditService())->balance($creditId);
        if ($credit === null || Arr::str($credit, 'state') !== 'active') {
            $this->markDelivery($deliveryId, 'failed', 'credit_not_active', $attempts);
            return 'failed';
        }
        $code = Arr::str($credit, 'code');
        $sent = $this->sendMail(self::MAIL_EVENT_ISSUED, Arr::str($row, 'recipient_email'), [
            'recipient_name' => Arr::str($purchase, 'recipient_name', 'there') !== '' ? Arr::str($purchase, 'recipient_name', 'there') : 'there',
            'sender_name' => $this->buyerNameForOrderId(Arr::str($purchase, 'order_id')),
            'code' => $code,
            'amount_minor' => Arr::int($purchase, 'amount_minor'),
            'currency' => Arr::str($purchase, 'currency', 'VND'),
            'message' => Arr::str($purchase, 'message', ''),
            'redeem_url' => self::redeemUrl(),
            'expires_at' => Arr::nullableStr($purchase, 'expires_at') ?? '',
        ]);
        if (!$sent) {
            if ($attempts >= self::MAX_DELIVERY_ATTEMPTS) {
                $this->markDelivery($deliveryId, 'failed', 'mail_send_failed', $attempts);
                return 'failed';
            }
            Database::table('ext_gift_cards_deliveries')->where('id', $deliveryId)->update([
                'last_error' => 'mail_send_failed', 'updated_at' => $this->now(),
            ]);
            return 'retried';
        }
        $this->markDelivery($deliveryId, 'sent', null, $attempts, $this->now());
        return 'sent';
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

    private function markDelivery(string $deliveryId, string $status, ?string $error, int $attempts, ?string $sentAt = null): void
    {
        $payload = ['status' => $status, 'last_error' => $error, 'updated_at' => $this->now()];
        if ($sentAt !== null) $payload['sent_at'] = $sentAt;
        Database::table('ext_gift_cards_deliveries')->where('id', $deliveryId)->update($payload);
    }

    // ------------------------------------------------------------ refunds

    /**
     * `order.refunded` (SPEC §8.4). Never throws.
     * @param array<string, mixed> $payload
     */
    public function onOrderRefunded(array $payload): void
    {
        try {
            $this->handleRefund(Arr::str($payload, 'order_id'));
        } catch (\Throwable $exception) {
            error_log('[gift-cards] order.refunded listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * `order.transitioned` — the refund-to-credit path (`refundToCredit`)
     * transitions the order to `refunded`/`partially_refunded` WITHOUT
     * emitting `order.refunded`, so the void must also fire here. The
     * handler is idempotent (status checks + void() no-ops), so a
     * provider refund — transition first, then `order.refunded` — is
     * handled exactly once in effect. Never throws.
     * @param array<string, mixed> $payload
     */
    public function onOrderTransitioned(array $payload): void
    {
        try {
            if (!in_array(Arr::str($payload, 'to'), ['refunded', 'partially_refunded'], true)) return;
            $this->handleRefund(Arr::str($payload, 'order_id'));
        } catch (\Throwable $exception) {
            error_log('[gift-cards] order.transitioned listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * Refund behaviour (§8.4), per gift-card line. Full-line refund →
     * void the code (remainder only when partially spent; spent part is
     * recorded unrecoverable, never clawed back). Partial-line refund →
     * no void (a price adjustment, not a cancellation). Refund before
     * capture → pending rows closed so a late capture issues nothing.
     */
    public function handleRefund(string $orderId): void
    {
        if ($orderId === '' || !$this->tablesPresent()) return;
        if (!self::isLifecycleEnabled()) return;
        $order = $this->orderRow($orderId);
        if ($order === null) return;
        $lines = [];
        foreach ($this->orderLineRows($orderId) as $line) $lines[Arr::str($line, 'id')] = $line;
        if ($lines === []) return;
        // Per-line refunded qty from the refund rows' allocation
        // evidence; a refund with no allocation is a whole-remaining
        // refund — full only when the order state is `refunded`.
        $refundedQty = [];
        $hasAllocation = false;
        $orderFullyRefunded = Arr::str($order, 'state') === 'refunded';
        foreach ($this->rows('SELECT evidence_json FROM refunds WHERE order_id = ? ORDER BY id ASC', [$orderId]) as $refund) {
            $evidence = json_decode(Arr::str($refund, 'evidence_json', ''), true);
            if (!is_array($evidence)) continue;
            $allocation = $evidence['lines'] ?? null;
            if (!is_array($allocation)) continue;
            $hasAllocation = true;
            foreach ($allocation as $entry) {
                if (!is_array($entry)) continue;
                $entryRow = Arr::row($entry);
                $lineId = Arr::str($entryRow, 'order_line_id');
                if ($lineId === '' || !isset($lines[$lineId])) continue;
                $refundedQty[$lineId] = ($refundedQty[$lineId] ?? 0) + Arr::int($entryRow, 'qty');
            }
        }
        $now = $this->now();
        foreach ($this->rows("SELECT * FROM ext_gift_cards_orders WHERE order_id = ? AND status IN ('pending_issue', 'issued', 'issue_failed') ORDER BY unit_index ASC", [$orderId]) as $row) {
            $lineId = Arr::str($row, 'order_line_id');
            $line = $lines[$lineId] ?? null;
            if ($line === null) continue;
            $lineQty = Arr::int($line, 'qty');
            $fullyRefunded = $hasAllocation
                ? ($refundedQty[$lineId] ?? 0) >= $lineQty
                : $orderFullyRefunded;
            if (!$fullyRefunded) continue;
            if (Arr::str($row, 'status') === 'pending_issue' || Arr::str($row, 'status') === 'issue_failed') {
                Database::table('ext_gift_cards_orders')->where('id', Arr::str($row, 'id'))->update([
                    'status' => 'voided_refund', 'last_error' => 'refund_before_issue', 'updated_at' => $now,
                ]);
                continue;
            }
            $creditId = Arr::str($row, 'credit_id');
            $credit = $creditId === '' ? null : (new GiftCreditService())->balance($creditId);
            if ($credit === null) {
                Database::table('ext_gift_cards_orders')->where('id', Arr::str($row, 'id'))->update([
                    'status' => 'voided_refund', 'last_error' => 'refund_credit_missing', 'updated_at' => $now,
                ]);
                continue;
            }
            $state = Arr::str($credit, 'state');
            if ($state === 'exhausted') {
                Database::table('ext_gift_cards_orders')->where('id', Arr::str($row, 'id'))->update([
                    'status' => 'voided_refund', 'last_error' => 'refund_code_exhausted', 'updated_at' => $now,
                ]);
                continue;
            }
            if ($state === 'voided' || $state === 'expired') {
                Database::table('ext_gift_cards_orders')->where('id', Arr::str($row, 'id'))->update([
                    'status' => 'voided_refund', 'updated_at' => $now,
                ]);
                continue;
            }
            $spent = Arr::int($row, 'amount_minor') - Arr::int($credit, 'balance_minor');
            try {
                (new GiftCreditService())->void($creditId);
            } catch (\Throwable $exception) {
                // Failed void is retried on the next due tick (§8.4);
                // the row stays `issued` so the retry finds it.
                error_log('[gift-cards] refund void failed for credit ' . $creditId . ': ' . $exception->getMessage());
                continue;
            }
            Database::table('ext_gift_cards_orders')->where('id', Arr::str($row, 'id'))->update([
                'status' => 'voided_refund',
                'last_error' => $spent > 0 ? 'refund_voided_partial_spend:' . $spent : null,
                'updated_at' => $now,
            ]);
            $delivery = $this->firstRow("SELECT id FROM ext_gift_cards_deliveries WHERE gift_order_id = ? AND status = 'pending'", [Arr::str($row, 'id')]);
            if ($delivery !== null) {
                Database::table('ext_gift_cards_deliveries')->where('id', Arr::str($delivery, 'id'))->update([
                    'status' => 'cancelled', 'updated_at' => $now,
                ]);
            }
        }
    }

    // ------------------------------------------------------------ due tick

    /**
     * `gift-cards.due` consumer (§6.2): sends due deliveries, sweeps
     * pending issues (enable-time recovery + velocity-hold release),
     * retries failed refund voids, and sweeps orphan intents. The scan
     * reads ONLY `ext_gift_cards_deliveries.deliver_at` (RV-04).
     * @param array<string, mixed> $payload
     * @return array{processed: int, sent: int, failed: int, retried: int, skipped: int, swept_issued: int, swept_held: int, voids_retried: int, intents_cleaned: int}
     */
    public function onDueTick(array $payload): array
    {
        $summary = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'retried' => 0, 'skipped' => 0, 'swept_issued' => 0, 'swept_held' => 0, 'voids_retried' => 0, 'intents_cleaned' => 0];
        try {
            if (!$this->tablesPresent()) return $summary;
            if (!self::isLifecycleEnabled()) return $summary;
            $limit = Arr::int($payload, 'limit', 100);
            if ($limit <= 0) $limit = 100;
            $now = Arr::str($payload, 'at');
            if ($now === '' || strtotime($now) === false) $now = date('Y-m-d H:i:s');
            foreach ($this->rows(
                "SELECT id FROM ext_gift_cards_deliveries WHERE status = 'pending' AND deliver_at <= ? ORDER BY deliver_at ASC LIMIT " . $limit,
                [$now]
            ) as $delivery) {
                $summary['processed']++;
                $outcome = $this->sendDelivery(Arr::str($delivery, 'id'));
                if ($outcome === 'sent') $summary['sent']++;
                elseif ($outcome === 'failed') $summary['failed']++;
                elseif ($outcome === 'retried') $summary['retried']++;
                else $summary['skipped']++;
            }
            $sweep = $this->sweepPendingIssues();
            $summary['swept_issued'] = $sweep['issued'];
            $summary['swept_held'] = $sweep['held'];
            $summary['voids_retried'] = $this->retryRefundVoids();
            $summary['intents_cleaned'] = $this->cleanOrphanIntents();
        } catch (\Throwable $exception) {
            error_log('[gift-cards] due tick failed: ' . $exception->getMessage());
        }
        return $summary;
    }

    /**
     * Retry `voided_refund` rows whose credit is still `active` (the
     * void failed at refund time, §8.4). Best-effort; never throws.
     */
    public function retryRefundVoids(): int
    {
        $retried = 0;
        try {
            foreach ($this->rows("SELECT * FROM ext_gift_cards_orders WHERE status = 'voided_refund' AND credit_id IS NOT NULL LIMIT 100") as $row) {
                $creditId = Arr::str($row, 'credit_id');
                if ($creditId === '') continue;
                $credit = (new GiftCreditService())->balance($creditId);
                if ($credit === null || Arr::str($credit, 'state') !== 'active') continue;
                try {
                    (new GiftCreditService())->void($creditId);
                    $retried++;
                } catch (\Throwable $exception) {
                    error_log('[gift-cards] refund-void retry failed for credit ' . $creditId . ': ' . $exception->getMessage());
                }
            }
        } catch (\Throwable $exception) {
            error_log('[gift-cards] refund-void retry failed: ' . $exception->getMessage());
        }
        return $retried;
    }

    /** Delete intents older than 7 days whose cart no longer exists or was converted. Best-effort. */
    public function cleanOrphanIntents(): int
    {
        $cleaned = 0;
        try {
            $cutoff = date('Y-m-d H:i:s', time() - self::INTENT_ORPHAN_DAYS * 86400);
            foreach ($this->rows('SELECT id, cart_id FROM ext_gift_cards_cart_intents WHERE created_at < ?', [$cutoff]) as $intent) {
                $cartId = Arr::str($intent, 'cart_id');
                $cart = $this->firstRow('SELECT state FROM carts WHERE id = ?', [$cartId]);
                if ($cart !== null && Arr::str($cart, 'state') === 'open') continue;
                Database::table('ext_gift_cards_cart_intents')->where('id', Arr::str($intent, 'id'))->delete();
                $cleaned++;
            }
        } catch (\Throwable $exception) {
            error_log('[gift-cards] orphan intent cleanup failed: ' . $exception->getMessage());
        }
        return $cleaned;
    }

    /**
     * Set a future delivery date on a purchase row (Pro, §3.2.1 —
     * "Pro sets a future `deliver_at` through
     * `GiftCardsService::scheduleDelivery()` — a method call, not a
     * schema change"). Updates the purchase row and, when the delivery
     * row already exists and is still pending, the delivery row too —
     * the delivery row stays the single source of truth for the due
     * scan (RV-04). A sent delivery cannot be rescheduled.
     * @return array<string, mixed> The updated purchase row.
     */
    public function scheduleDelivery(string $giftOrderId, string $deliverAt): array
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [$giftOrderId]);
        if ($row === null) throw new \InvalidArgumentException('Gift card not found');
        $ts = strtotime($deliverAt);
        if ($ts === false || $ts <= time()) throw new \InvalidArgumentException('deliver_at must be a future date');
        $deliverAt = date('Y-m-d H:i:s', $ts);
        $delivery = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE gift_order_id = ?', [$giftOrderId]);
        if ($delivery !== null && Arr::str($delivery, 'status') === 'sent') throw new \InvalidArgumentException('This gift card was already delivered');
        $now = $this->now();
        Database::table('ext_gift_cards_orders')->where('id', $giftOrderId)->update([
            'deliver_at' => $deliverAt, 'updated_at' => $now,
        ]);
        if ($delivery !== null && Arr::str($delivery, 'status') === 'pending') {
            Database::table('ext_gift_cards_deliveries')->where('id', Arr::str($delivery, 'id'))->update([
                'deliver_at' => $deliverAt, 'updated_at' => $now,
            ]);
        } elseif ($delivery !== null && Arr::str($delivery, 'status') === 'cancelled') {
            // Reschedule after cancel: the delivery row is unique per
            // gift order, so flip the cancelled row back to pending
            // (attempts reset) instead of inserting a second row.
            Database::table('ext_gift_cards_deliveries')->where('id', Arr::str($delivery, 'id'))->update([
                'deliver_at' => $deliverAt, 'status' => 'pending', 'sent_at' => null,
                'attempts' => 0, 'last_error' => null, 'updated_at' => $now,
            ]);
        }
        $updated = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [$giftOrderId]);
        return $updated ?? $row;
    }

    /**
     * Admin-issued gift card (Pro bulk delivery, §3.2.4 frozen default:
     * bulk is admin-issue-only). Creates the purchase row (status
     * `issued`), the core credit, and the delivery row, then attempts
     * the send — the same write path as the capture issue, minus the
     * order. The `order_id` carries the bulk reference
     * (`bulk:<bulk_order_id>`) so the admin cards table can trace it;
     * there is no core order behind a bulk issue.
     * @param array<string, mixed> $data
     * @return array{id: string, credit_id: string}
     */
    public function issueAdminRow(array $data): array
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $storeId = Arr::str($data, 'store_id', 'default');
        $channelId = Arr::str($data, 'channel_id', 'web');
        $recipientEmail = strtolower(trim(Arr::str($data, 'recipient_email')));
        if ($recipientEmail === '' || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('A valid recipient email is required');
        $amount = Arr::int($data, 'amount_minor');
        $currency = strtoupper(Arr::str($data, 'currency', 'VND'));
        $scope = new CommerceScope($storeId, $channelId, 'en', $currency);
        $settings = $this->settings($scope);
        if ($amount < $settings['min_amount_minor'] || $amount > $settings['max_amount_minor']) throw new \InvalidArgumentException('Amount is outside the allowed gift-card amount range');
        $key = Arr::str($data, 'idempotency_key');
        if ($key === '') throw new \InvalidArgumentException('idempotency_key is required');
        $expiresAt = $this->expiryFor($settings['default_expiry_months']);
        // Replay-safe: a retry after a partial failure finds the row
        // created by the first attempt (same idempotency key) and
        // returns it instead of minting a second code.
        $existing = $this->firstRow(
            'SELECT * FROM ext_gift_cards_orders WHERE store_id = ? AND channel_id = ? AND idempotency_key = ?',
            [$storeId, $channelId, $key]
        );
        if ($existing !== null) {
            return ['id' => Arr::str($existing, 'id'), 'credit_id' => Arr::str($existing, 'credit_id')];
        }
        $credit = (new GiftCreditService())->issueCredit(null, null, 'gift', $amount, $currency, $key, $expiresAt, null);
        $creditId = Arr::str($credit, 'id');
        $code = Arr::str($credit, 'code');
        $now = $this->now();
        $id = Ids::new();
        Database::table('ext_gift_cards_orders')->insert([
            'id' => $id, 'store_id' => $storeId, 'channel_id' => $channelId,
            'order_id' => Arr::str($data, 'order_id', 'admin:' . $id),
            'order_line_id' => Arr::str($data, 'order_line_id', 'admin:' . $id),
            'unit_index' => 0,
            'buyer_customer_id' => Arr::nullableStr($data, 'buyer_customer_id'),
            'buyer_email' => Arr::str($data, 'buyer_email'),
            'recipient_name' => Arr::nullableStr($data, 'recipient_name'),
            'recipient_email' => $recipientEmail,
            'message' => Arr::nullableStr($data, 'message'),
            'amount_minor' => $amount, 'currency' => $currency,
            'credit_id' => $creditId, 'code_masked' => self::maskCode($code),
            'status' => 'issued', 'expires_at' => $expiresAt, 'issued_at' => $now,
            'last_error' => null, 'deliver_at' => null,
            'idempotency_key' => $key, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [$id]);
        if ($row !== null) $this->createDeliveryRow($row, $now);
        return ['id' => $id, 'credit_id' => $creditId];
    }

    // ------------------------------------------------------------ my-account + order-status reads

    /**
     * Buyer's own gift cards (my-account slot). Signed-in customers
     * only; the full code is NEVER rendered (bearer secret). Balance is
     * read per card on expand via `cardBalance()`, not on list mount
     * (no N+1 fetch, §5.2).
     * @return array{cards: list<array<string, mixed>>}
     */
    public function myGiftCards(string $customerId): array
    {
        $cards = [];
        if ($customerId === '') return ['cards' => $cards];
        foreach ($this->rows(
            'SELECT g.*, o.number AS order_number, d.status AS delivery_status, d.deliver_at AS delivery_deliver_at, d.sent_at AS delivery_sent_at FROM ext_gift_cards_orders g LEFT JOIN orders o ON o.id = g.order_id LEFT JOIN ext_gift_cards_deliveries d ON d.gift_order_id = g.id WHERE g.buyer_customer_id = ? ORDER BY g.created_at DESC LIMIT 100',
            [$customerId]
        ) as $row) {
            $cards[] = $this->shapePurchaseRow($row, true);
        }
        return ['cards' => $cards];
    }

    /**
     * Live balance + state for one of the buyer's cards (expand action).
     * Owner-checked: the row must belong to the caller.
     * @return array<string, mixed>|null
     */
    public function cardBalance(string $customerId, string $giftOrderId): ?array
    {
        $row = $this->firstRow(
            'SELECT * FROM ext_gift_cards_orders WHERE id = ? AND buyer_customer_id = ?',
            [$giftOrderId, $customerId]
        );
        if ($row === null) return null;
        $creditId = Arr::str($row, 'credit_id');
        if ($creditId === '') return ['code_masked' => Arr::str($row, 'code_masked'), 'balance_minor' => null, 'state' => Arr::str($row, 'status')];
        $credit = (new GiftCreditService())->balance($creditId);
        if ($credit === null) return ['code_masked' => Arr::str($row, 'code_masked'), 'balance_minor' => null, 'state' => Arr::str($row, 'status')];
        return [
            'code_masked' => Arr::str($row, 'code_masked'),
            'amount_minor' => Arr::int($credit, 'amount_minor'),
            'balance_minor' => Arr::int($credit, 'balance_minor'),
            'currency' => Arr::str($credit, 'currency'),
            'state' => Arr::str($credit, 'state'),
            'expires_at' => Arr::nullableStr($credit, 'expires_at'),
        ];
    }

    /**
     * Order-status slot: delivery status per gift-card line + masked
     * recipient email — never the code. Guest-visible via the order
     * guest token, or by the owning customer (preorder pattern).
     * @return array{order_id: string, order_number: string, cards: list<array<string, mixed>>}
     */
    public function orderGiftCards(string $orderId, ?string $orderToken, ?string $customerId): array
    {
        $order = $this->orderRow($orderId);
        if ($order === null) throw new \InvalidArgumentException('Order not found');
        $allowed = false;
        if ($orderToken !== null && $orderToken !== '' && (new OrderRepository())->guestTokenIsValid($orderId, $orderToken)) $allowed = true;
        if ($customerId !== null && $customerId !== '' && Arr::str($order, 'customer_id') === $customerId) $allowed = true;
        if (!$allowed && $customerId !== null && $customerId !== '') {
            $resolvedOrder = $this->resolveProfileId(Arr::str($order, 'customer_id'));
            $resolvedCaller = $this->resolveProfileId($customerId);
            if ($resolvedOrder !== null && $resolvedOrder === $resolvedCaller) $allowed = true;
        }
        if (!$allowed) throw new \InvalidArgumentException('Order not found');
        $cards = [];
        foreach ($this->rows(
            'SELECT g.*, d.status AS delivery_status, d.deliver_at AS delivery_deliver_at, d.sent_at AS delivery_sent_at FROM ext_gift_cards_orders g LEFT JOIN ext_gift_cards_deliveries d ON d.gift_order_id = g.id WHERE g.order_id = ? ORDER BY g.unit_index ASC',
            [$orderId]
        ) as $row) {
            $cards[] = $this->shapePurchaseRow($row, false);
        }
        return ['order_id' => $orderId, 'order_number' => Arr::str($order, 'number'), 'cards' => $cards];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shapePurchaseRow(array $row, bool $includeRecipient): array
    {
        $shaped = [
            'id' => Arr::str($row, 'id'),
            'order_id' => Arr::str($row, 'order_id'),
            'order_number' => Arr::str($row, 'order_number', ''),
            'amount_minor' => Arr::int($row, 'amount_minor'),
            'currency' => Arr::str($row, 'currency'),
            'code_masked' => Arr::str($row, 'code_masked'),
            'status' => Arr::str($row, 'status'),
            'expires_at' => Arr::nullableStr($row, 'expires_at'),
            'issued_at' => Arr::nullableStr($row, 'issued_at'),
            'deliver_at' => Arr::nullableStr($row, 'delivery_deliver_at') ?? Arr::nullableStr($row, 'deliver_at'),
            'delivery_status' => Arr::nullableStr($row, 'delivery_status'),
            'delivery_sent_at' => Arr::nullableStr($row, 'delivery_sent_at'),
            'last_error' => Arr::nullableStr($row, 'last_error'),
        ];
        if ($includeRecipient) {
            $shaped['recipient_name'] = Arr::nullableStr($row, 'recipient_name');
            $shaped['recipient_email'] = Arr::str($row, 'recipient_email');
            $shaped['message'] = Arr::nullableStr($row, 'message');
            $email = Arr::str($row, 'recipient_email');
            $at = strpos($email, '@');
            $shaped['recipient_email_masked'] = $at === false ? $email : substr($email, 0, 2) . '••••' . substr($email, $at);
        } else {
            $email = Arr::str($row, 'recipient_email');
            $at = strpos($email, '@');
            $shaped['recipient_email_masked'] = $at === false ? $email : substr($email, 0, 2) . '••••' . substr($email, $at);
        }
        return $shaped;
    }

    /**
     * Cancel a pending delivery row (Pro schedule cancel, §3.2.1).
     * A sent delivery cannot be cancelled.
     */
    public function cancelDelivery(string $giftOrderId): void
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $delivery = $this->firstRow("SELECT * FROM ext_gift_cards_deliveries WHERE gift_order_id = ? AND status = 'pending'", [$giftOrderId]);
        if ($delivery === null) throw new \InvalidArgumentException('No pending delivery found');
        Database::table('ext_gift_cards_deliveries')->where('id', Arr::str($delivery, 'id'))->update([
            'status' => 'cancelled', 'updated_at' => $this->now(),
        ]);
    }

    // ------------------------------------------------------------ resend / void

    /**
     * Buyer resend (my-account): re-sends the delivery email to the
     * ORIGINAL recipient (a resend to a different address is admin-only
     * — a buyer editing the recipient post-issue is a fraud vector).
     * Rate-limited to 1 resend per card per hour (via `sent_at`).
     */
    public function resend(string $customerId, string $giftOrderId): void
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $row = $this->firstRow(
            'SELECT * FROM ext_gift_cards_orders WHERE id = ? AND buyer_customer_id = ?',
            [$giftOrderId, $customerId]
        );
        if ($row === null) throw new \InvalidArgumentException('Gift card not found');
        if (Arr::str($row, 'status') !== 'issued') throw new \InvalidArgumentException('Only issued gift cards can be resent');
        $this->resendDeliveryRow(Arr::str($row, 'id'), self::MAIL_EVENT_RESENT);
    }

    /** Admin resend of one delivery row (failed/pending only). */
    public function adminResend(string $deliveryId): void
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', [$deliveryId]);
        if ($row === null) throw new \InvalidArgumentException('Delivery not found');
        $this->resendDeliveryRow(Arr::str($row, 'gift_order_id'), self::MAIL_EVENT_RESENT);
    }

    private function resendDeliveryRow(string $giftOrderId, string $event): void
    {
        $delivery = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE gift_order_id = ?', [$giftOrderId]);
        if ($delivery === null) throw new \InvalidArgumentException('Delivery not found');
        // A scheduled delivery that has not come due yet cannot be
        // "resent" — resend is for sent/failed rows (or a pending row
        // whose immediate send already failed once).
        $status = Arr::str($delivery, 'status');
        if ($status === 'cancelled') throw new \InvalidArgumentException('This delivery was cancelled');
        if ($status === 'pending' && Arr::int($delivery, 'attempts') === 0) {
            $deliverAt = Arr::str($delivery, 'deliver_at');
            if ($deliverAt !== '' && strtotime($deliverAt) > time()) throw new \InvalidArgumentException('This gift card is scheduled for future delivery');
        }
        $sentAt = Arr::nullableStr($delivery, 'sent_at');
        if ($sentAt !== null && strtotime($sentAt) !== false && time() - (int) strtotime($sentAt) < self::RESEND_COOLDOWN_SECONDS) {
            throw new GiftCardsRateLimited();
        }
        Database::table('ext_gift_cards_deliveries')->where('id', Arr::str($delivery, 'id'))->update([
            'status' => 'pending', 'attempts' => 0, 'last_error' => null, 'updated_at' => $this->now(),
        ]);
        // The resend uses the same template + variables as the issue
        // send, under the `gift-cards.resent` binding.
        $this->sendDeliveryWithEvent(Arr::str($delivery, 'id'), $event);
    }

    /**
     * Same claim + re-checks as sendDelivery(), but under a caller-chosen
     * mail event (issue vs resend binding). Returns the outcome.
     */
    private function sendDeliveryWithEvent(string $deliveryId, string $event): string
    {
        if (!$this->tablesPresent()) return 'skipped';
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', [$deliveryId]);
        if ($row === null || Arr::str($row, 'status') !== 'pending') return 'skipped';
        $attempts = Arr::int($row, 'attempts') + 1;
        $claimed = Database::connection()->prepare(
            "UPDATE ext_gift_cards_deliveries SET attempts = ?, updated_at = ? WHERE id = ? AND status = 'pending'"
        );
        if (!($claimed instanceof \PDOStatement)) return 'skipped';
        $claimed->execute([$attempts, $this->now(), $deliveryId]);
        if ($claimed->rowCount() !== 1) return 'skipped';
        $purchase = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [Arr::str($row, 'gift_order_id')]);
        if ($purchase === null || Arr::str($purchase, 'status') !== 'issued') {
            $this->markDelivery($deliveryId, 'failed', 'purchase_not_issued', $attempts);
            return 'failed';
        }
        $creditId = Arr::str($purchase, 'credit_id');
        $credit = $creditId === '' ? null : (new GiftCreditService())->balance($creditId);
        if ($credit === null || Arr::str($credit, 'state') !== 'active') {
            $this->markDelivery($deliveryId, 'failed', 'credit_not_active', $attempts);
            return 'failed';
        }
        $sent = $this->sendMail($event, Arr::str($row, 'recipient_email'), [
            'recipient_name' => Arr::str($purchase, 'recipient_name', 'there') !== '' ? Arr::str($purchase, 'recipient_name', 'there') : 'there',
            'sender_name' => $this->buyerNameForOrderId(Arr::str($purchase, 'order_id')),
            'code' => Arr::str($credit, 'code'),
            'amount_minor' => Arr::int($purchase, 'amount_minor'),
            'currency' => Arr::str($purchase, 'currency', 'VND'),
            'message' => Arr::str($purchase, 'message', ''),
            'redeem_url' => self::redeemUrl(),
            'expires_at' => Arr::nullableStr($purchase, 'expires_at') ?? '',
        ]);
        if (!$sent) {
            if ($attempts >= self::MAX_DELIVERY_ATTEMPTS) {
                $this->markDelivery($deliveryId, 'failed', 'mail_send_failed', $attempts);
                return 'failed';
            }
            Database::table('ext_gift_cards_deliveries')->where('id', $deliveryId)->update([
                'last_error' => 'mail_send_failed', 'updated_at' => $this->now(),
            ]);
            return 'retried';
        }
        $this->markDelivery($deliveryId, 'sent', null, $attempts, $this->now());
        return 'sent';
    }

    /** Admin void of a plugin-issued code (core void + row state update). */
    public function adminVoid(string $giftOrderId): void
    {
        if (!$this->tablesPresent()) throw new \InvalidArgumentException('Gift cards are not installed.');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [$giftOrderId]);
        if ($row === null) throw new \InvalidArgumentException('Gift card not found');
        if (Arr::str($row, 'status') !== 'issued') throw new \InvalidArgumentException('Only issued gift cards can be voided');
        $creditId = Arr::str($row, 'credit_id');
        if ($creditId !== '') {
            try {
                (new GiftCreditService())->void($creditId);
            } catch (\Throwable $exception) {
                error_log('[gift-cards] admin void failed for credit ' . $creditId . ': ' . $exception->getMessage());
                throw new \InvalidArgumentException('The gift code could not be voided: ' . $exception->getMessage());
            }
        }
        $now = $this->now();
        Database::table('ext_gift_cards_orders')->where('id', $giftOrderId)->update([
            'status' => 'voided_admin', 'updated_at' => $now,
        ]);
        Database::table('ext_gift_cards_deliveries')->where('gift_order_id', $giftOrderId)->where('status', 'pending')->update([
            'status' => 'cancelled', 'updated_at' => $now,
        ]);
    }

    // ------------------------------------------------------------ admin

    /** @return array{stats: list<array{label: string, value: int|string}>} */
    public function overview(CommerceScope $scope): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $issued = $this->firstRow(
            "SELECT COUNT(*) AS n, COALESCE(SUM(amount_minor), 0) AS v FROM ext_gift_cards_orders WHERE store_id = ? AND channel_id = ? AND status = 'issued'",
            [$storeId, $channelId]
        );
        $sent = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gift_cards_deliveries WHERE store_id = ? AND channel_id = ? AND status = 'sent'",
            [$storeId, $channelId]
        );
        $pending = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gift_cards_deliveries WHERE store_id = ? AND channel_id = ? AND status = 'pending'",
            [$storeId, $channelId]
        );
        $failed = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gift_cards_deliveries WHERE store_id = ? AND channel_id = ? AND status = 'failed'",
            [$storeId, $channelId]
        );
        $voided = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gift_cards_orders WHERE store_id = ? AND channel_id = ? AND status IN ('voided_refund', 'voided_admin', 'voided_tender_abuse')",
            [$storeId, $channelId]
        );
        $oldestPending = $this->firstRow(
            "SELECT MIN(deliver_at) AS at FROM ext_gift_cards_deliveries WHERE store_id = ? AND channel_id = ? AND status = 'pending'",
            [$storeId, $channelId]
        );
        // Outstanding liability: live sum of active balances from core
        // (point-in-time read, never a cached counter).
        $liability = 0;
        foreach ($this->rows(
            "SELECT credit_id FROM ext_gift_cards_orders WHERE store_id = ? AND channel_id = ? AND status = 'issued' AND credit_id IS NOT NULL",
            [$storeId, $channelId]
        ) as $row) {
            $credit = (new GiftCreditService())->balance(Arr::str($row, 'credit_id'));
            if ($credit !== null && Arr::str($credit, 'state') === 'active') $liability += Arr::int($credit, 'balance_minor');
        }
        $unrecoverable = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gift_cards_orders WHERE store_id = ? AND channel_id = ? AND status = 'voided_refund' AND last_error LIKE 'refund_voided_partial_spend:%'",
            [$storeId, $channelId]
        );
        return ['stats' => [
            ['label' => 'Gift cards issued', 'value' => Arr::int($issued ?? [], 'n')],
            ['label' => 'Issued value (minor)', 'value' => Arr::int($issued ?? [], 'v')],
            ['label' => 'Deliveries sent', 'value' => Arr::int($sent ?? [], 'n')],
            ['label' => 'Deliveries pending', 'value' => Arr::int($pending ?? [], 'n')],
            ['label' => 'Deliveries failed', 'value' => Arr::int($failed ?? [], 'n')],
            ['label' => 'Voided', 'value' => Arr::int($voided ?? [], 'n')],
            ['label' => 'Outstanding liability (minor, live)', 'value' => $liability],
            ['label' => 'Refunds with unrecoverable spend', 'value' => Arr::int($unrecoverable ?? [], 'n')],
            ['label' => 'Oldest pending delivery', 'value' => Arr::nullableStr($oldestPending ?? [], 'at') ?? 'none'],
        ]];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function cardsTable(CommerceScope $scope, array $filters = []): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $where = 'g.store_id = ? AND g.channel_id = ?';
        $params = [$storeId, $channelId];
        $status = Arr::str($filters, 'status');
        if ($status !== '' && in_array($status, ['pending_issue', 'issued', 'issue_failed', 'voided_refund', 'voided_admin', 'voided_tender_abuse'], true)) {
            $where .= ' AND g.status = ?';
            $params[] = $status;
        }
        $columns = [
            ['key' => 'id', 'label' => 'Gift card id'],
            ['key' => 'order_number', 'label' => 'Order'],
            ['key' => 'buyer_email', 'label' => 'Buyer'],
            ['key' => 'recipient_email', 'label' => 'Recipient'],
            ['key' => 'amount_minor', 'label' => 'Amount (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'code_masked', 'label' => 'Code'],
            ['key' => 'balance_minor', 'label' => 'Balance (minor)'],
            ['key' => 'status', 'label' => 'State'],
            ['key' => 'expires_at', 'label' => 'Expires'],
            ['key' => 'issued_at', 'label' => 'Issued at'],
            ['key' => 'last_error', 'label' => 'Note'],
        ];
        $rows = [];
        foreach ($this->rows(
            'SELECT g.*, o.number AS order_number FROM ext_gift_cards_orders g LEFT JOIN orders o ON o.id = g.order_id WHERE ' . $where . ' ORDER BY g.created_at DESC LIMIT 100',
            $params
        ) as $row) {
            $balance = '';
            $creditId = Arr::str($row, 'credit_id');
            if ($creditId !== '') {
                $credit = (new GiftCreditService())->balance($creditId);
                if ($credit !== null) $balance = (string) Arr::int($credit, 'balance_minor');
            }
            $rows[] = [
                'id' => Arr::str($row, 'id'),
                'order_number' => Arr::str($row, 'order_number'),
                'buyer_email' => Arr::str($row, 'buyer_email'),
                'recipient_email' => Arr::str($row, 'recipient_email'),
                'amount_minor' => (string) Arr::int($row, 'amount_minor'),
                'currency' => Arr::str($row, 'currency'),
                'code_masked' => Arr::str($row, 'code_masked'),
                'balance_minor' => $balance,
                'status' => Arr::str($row, 'status'),
                'expires_at' => Arr::nullableStr($row, 'expires_at') ?? '',
                'issued_at' => Arr::nullableStr($row, 'issued_at') ?? '',
                'last_error' => Arr::nullableStr($row, 'last_error') ?? '',
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $rows]];
    }

    /** @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}} */
    public function deliveriesTable(CommerceScope $scope): array
    {
        [$storeId, $channelId] = [Arr::str(ExtensionScope::fromScope($scope), 'store_id'), Arr::str(ExtensionScope::fromScope($scope), 'channel_id')];
        $columns = [
            ['key' => 'id', 'label' => 'Delivery id'],
            ['key' => 'gift_order_id', 'label' => 'Gift card id'],
            ['key' => 'recipient_email', 'label' => 'Recipient'],
            ['key' => 'deliver_at', 'label' => 'Deliver at'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'attempts', 'label' => 'Attempts'],
            ['key' => 'last_error', 'label' => 'Last error'],
            ['key' => 'sent_at', 'label' => 'Sent at'],
        ];
        $rows = [];
        foreach ($this->rows(
            'SELECT * FROM ext_gift_cards_deliveries WHERE store_id = ? AND channel_id = ? ORDER BY created_at DESC LIMIT 100',
            [$storeId, $channelId]
        ) as $row) {
            $rows[] = [
                'id' => Arr::str($row, 'id'),
                'gift_order_id' => Arr::str($row, 'gift_order_id'),
                'recipient_email' => Arr::str($row, 'recipient_email'),
                'deliver_at' => Arr::str($row, 'deliver_at'),
                'status' => Arr::str($row, 'status'),
                'attempts' => (string) Arr::int($row, 'attempts'),
                'last_error' => Arr::nullableStr($row, 'last_error') ?? '',
                'sent_at' => Arr::nullableStr($row, 'sent_at') ?? '',
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $rows]];
    }

    /** @return array<string, mixed> */
    public function settingsAdmin(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $products = [];
        foreach ($settings['product_ids'] as $id) {
            $product = $this->productRow($id);
            $products[] = [
                'id' => $id,
                'name' => $product === null ? '' : Arr::str($product, 'name'),
                'type' => $product === null ? '' : Arr::str($product, 'type'),
            ];
        }
        return array_merge($settings, ['gift_products' => $products]);
    }

    // ------------------------------------------------------------ helpers

    private function issueKey(string $orderId, string $lineId, int $unit): string
    {
        return 'gift-issue:' . $orderId . ':' . $lineId . ':' . $unit;
    }

    private function expiryFor(int $months): ?string
    {
        if ($months <= 0) return null;
        $ts = strtotime('+' . $months . ' months');
        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }

    /** @param array<string, mixed> $order */
    private function orderUsedGiftTender(array $order): bool
    {
        $evidence = json_decode(Arr::str($order, 'promotion_evidence_json', '[]'), true);
        if (!is_array($evidence)) return false;
        foreach ($evidence as $entry) {
            if (is_array($entry) && array_key_exists('gift_code', $entry)) return true;
        }
        return false;
    }

    /** @param array<string, mixed> $order */
    private function buyerNameForOrder(array $order): string
    {
        $customerId = $this->resolveProfileId(Arr::nullableStr($order, 'customer_id'));
        if ($customerId !== null && $customerId !== '') {
            $customer = $this->customerRow($customerId);
            if ($customer !== null) {
                $name = Arr::str($customer, 'name', '');
                if ($name !== '') return $name;
            }
        }
        return 'Someone';
    }

    private function buyerNameForOrderId(string $orderId): string
    {
        if ($orderId === '') return 'Someone';
        $order = $this->orderRow($orderId);
        if ($order === null) return 'Someone';
        return $this->buyerNameForOrder($order);
    }

    private function cartService(): \App\Modules\Cart\Application\CartService
    {
        $service = Container::getInstance()->make(\App\Modules\Cart\Application\CartService::class);
        if (!$service instanceof \App\Modules\Cart\Application\CartService) throw new \RuntimeException('Cart service is unavailable');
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

    private function resolveProfileId(?string $customerId): ?string
    {
        if ($customerId === null || $customerId === '') return null;
        try {
            return $this->engagement()->resolveCustomerId($customerId);
        } catch (\Throwable) {
            return null;
        }
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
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
        // order_lines has no created_at column: order by id (stable on
        // both drivers) — unit_index only needs a deterministic per-line
        // order, not chronological order.
        return $this->rows('SELECT * FROM order_lines WHERE order_id = ? ORDER BY id ASC', [$orderId]);
    }

    /** @return array<string, mixed>|null */
    private function customerRow(string $customerId): ?array
    {
        return $this->firstRow('SELECT * FROM customers WHERE id = ?', [$customerId]);
    }
}
