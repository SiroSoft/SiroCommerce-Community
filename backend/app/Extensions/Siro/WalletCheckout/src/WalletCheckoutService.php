<?php

declare(strict_types=1);

namespace App\Extensions\Siro\WalletCheckout;

use App\Modules\Order\Application\OrderManager;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Encrypter;
use Siro\Core\Env;
use Siro\Core\Event;
use Siro\Core\Http;

/**
 * Apple Pay / Google Pay through Stripe PaymentIntents, per store/channel.
 *
 * StripeCheckout (siro/stripe-checkout) covers hosted Checkout redirects;
 * this plugin covers the wallet payment-request flow instead: settings,
 * eligibility, PaymentIntent creation for an order, confirm, the Apple Pay
 * domain-association file and signed Stripe webhooks. Secret keys are
 * encrypted at rest (core Encrypter / APP_KEY) and only returned masked;
 * the publishable key is public by design. Sandbox mode uses a
 * deterministic fake transport; live mode calls the Stripe API and has NOT
 * been live-verified against a real merchant account (see README).
 */
final class WalletCheckoutService
{
    public const GATEWAY = 'wallet_stripe';
    public const WALLETS = ['apple_pay', 'google_pay'];

    /** Stripe PaymentIntent status => internal payment state. */
    private const STATE_MAP = [
        'requires_payment_method' => 'pending',
        'requires_confirmation' => 'pending',
        'requires_action' => 'pending',
        'processing' => 'pending',
        'requires_capture' => 'authorized',
        'succeeded' => 'captured',
        'canceled' => 'cancelled',
        'cancelled' => 'cancelled',
        'payment_failed' => 'failed',
        'failed' => 'failed',
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, apple_pay_enabled, google_pay_enabled, '
        . 'mode, publishable_key, secret_key_enc, webhook_secret_enc, merchant_name, merchant_country, '
        . 'min_amount_minor, max_amount_minor, countries_json, currencies_json, apple_pay_domain, '
        . 'domain_association_content, show_on_checkout, created_at, updated_at';

    private const SESSION_COLUMNS = 'id, store_id, channel_id, wallet, order_id, payment_id, provider_ref, '
        . 'state, amount_minor, currency, country, mode, idempotency_key, created_at, updated_at';

    /** @var null|\Closure(string, array<string, mixed>, array<string, string>, string): array<string, mixed> */
    private readonly ?\Closure $transport;

    /**
     * @param null|callable(string, array<string, mixed>, array<string, string>, string): array<string, mixed> $transport
     *        Injectable Stripe transport for tests; null uses the sandbox
     *        fake or the live Stripe API depending on the configured mode.
     */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    public static function mapState(string $stripeState): ?string
    {
        return self::STATE_MAP[strtolower(trim($stripeState))] ?? null;
    }

    /**
     * Admin settings (defaults merged), secret keys masked.
     *
     * @return array<string, mixed>
     */
    public function settings(CommerceScope $scope): array
    {
        return $this->presentSettings($scope, $this->findSettings($scope));
    }

    /**
     * Idempotent upsert. Omitted fields keep their current value; an empty
     * secret string clears it; a masked value (containing •) keeps the
     * stored secret so admin round-trips are safe.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $present = $this->presentSettings($scope, $current);
        $min = array_key_exists('min_amount_minor', $data)
            ? $this->normalizeAmount($data['min_amount_minor'], 'min_amount_minor')
            : $this->intValue($present['min_amount_minor'] ?? 0);
        $max = array_key_exists('max_amount_minor', $data)
            ? $this->normalizeAmount($data['max_amount_minor'], 'max_amount_minor')
            : $this->intValue($present['max_amount_minor'] ?? 0);
        if ($max > 0 && $min > $max) {
            throw new \InvalidArgumentException('min_amount_minor must not exceed max_amount_minor');
        }
        $publishableKey = array_key_exists('publishable_key', $data)
            ? $this->normalizePublishableKey($data['publishable_key'])
            : $this->stringValue($present['publishable_key'] ?? '');
        $merchantCountry = array_key_exists('merchant_country', $data)
            ? $this->normalizeCountry($data['merchant_country'], 'merchant_country')
            : $this->stringValue($present['merchant_country'] ?? 'US');
        $applePayDomain = array_key_exists('apple_pay_domain', $data)
            ? $this->normalizeDomain($data['apple_pay_domain'])
            : $this->stringValue($present['apple_pay_domain'] ?? '');
        $association = array_key_exists('domain_association_content', $data)
            ? $this->normalizeAssociation($data['domain_association_content'])
            : ($current === null ? null : $this->nullableString($current['domain_association_content'] ?? null));

        $row = [
            'enabled' => $this->boolField($data, 'enabled', ($present['enabled'] ?? false) === true) ? 1 : 0,
            'apple_pay_enabled' => $this->boolField($data, 'apple_pay_enabled', ($present['apple_pay_enabled'] ?? true) === true) ? 1 : 0,
            'google_pay_enabled' => $this->boolField($data, 'google_pay_enabled', ($present['google_pay_enabled'] ?? true) === true) ? 1 : 0,
            'mode' => array_key_exists('mode', $data) ? $this->normalizeMode($data['mode']) : $this->stringValue($present['mode'] ?? 'sandbox'),
            'publishable_key' => $publishableKey,
            'secret_key_enc' => $this->secretField($data, 'secret_key', $current, 'secret_key_enc'),
            'webhook_secret_enc' => $this->secretField($data, 'webhook_secret', $current, 'webhook_secret_enc'),
            'merchant_name' => array_key_exists('merchant_name', $data)
                ? $this->normalizeText($data['merchant_name'], 'merchant_name', 128)
                : $this->stringValue($present['merchant_name'] ?? ''),
            'merchant_country' => $merchantCountry,
            'min_amount_minor' => $min,
            'max_amount_minor' => $max,
            'countries_json' => json_encode(
                array_key_exists('countries', $data)
                    ? $this->normalizeCodes($data['countries'], 'countries', 2)
                    : $this->stringList($present['countries'] ?? []),
                JSON_THROW_ON_ERROR
            ),
            'currencies_json' => json_encode(
                array_key_exists('currencies', $data)
                    ? $this->normalizeCodes($data['currencies'], 'currencies', 3)
                    : $this->stringList($present['currencies'] ?? []),
                JSON_THROW_ON_ERROR
            ),
            'apple_pay_domain' => $applePayDomain,
            'domain_association_content' => $association,
            'show_on_checkout' => $this->boolField($data, 'show_on_checkout', ($present['show_on_checkout'] ?? true) === true) ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_wallet_settings SET enabled = ?, apple_pay_enabled = ?, google_pay_enabled = ?, mode = ?, '
                . 'publishable_key = ?, secret_key_enc = ?, webhook_secret_enc = ?, merchant_name = ?, merchant_country = ?, '
                . 'min_amount_minor = ?, max_amount_minor = ?, countries_json = ?, currencies_json = ?, apple_pay_domain = ?, '
                . 'domain_association_content = ?, show_on_checkout = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Wallet settings could not be saved');
            }
            $stmt->execute([
                $row['enabled'], $row['apple_pay_enabled'], $row['google_pay_enabled'], $row['mode'],
                $row['publishable_key'], $row['secret_key_enc'], $row['webhook_secret_enc'], $row['merchant_name'],
                $row['merchant_country'], $row['min_amount_minor'], $row['max_amount_minor'], $row['countries_json'],
                $row['currencies_json'], $row['apple_pay_domain'], $row['domain_association_content'],
                $row['show_on_checkout'], $row['updated_at'],
                $scope->storeId, $scope->channelId, $this->stringValue($current['id'] ?? ''),
            ]);
        } else {
            try {
                Database::table('ext_wallet_settings')->insert($row + [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $row['updated_at'],
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Wallet settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload. Publishable key only when enabled; secret
     * keys never leave the backend.
     *
     * @return array<string, mixed>
     */
    public function publicData(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $enabled = ($settings['enabled'] ?? false) === true;
        return [
            'enabled' => $enabled,
            'gateway' => self::GATEWAY,
            'mode' => $settings['mode'],
            'configured' => $settings['configured'],
            'apple_pay_enabled' => $enabled && ($settings['apple_pay_enabled'] ?? false) === true,
            'google_pay_enabled' => $enabled && ($settings['google_pay_enabled'] ?? false) === true,
            'publishable_key' => $enabled ? $settings['publishable_key'] : '',
            'merchant_name' => $settings['merchant_name'],
            'merchant_country' => $settings['merchant_country'],
            'min_amount_minor' => $settings['min_amount_minor'],
            'max_amount_minor' => $settings['max_amount_minor'],
            'countries' => $settings['countries'],
            'currencies' => $settings['currencies'],
            'apple_pay_domain' => $settings['apple_pay_domain'],
            'domain_verified' => $settings['domain_verified'],
            'show_on_checkout' => $settings['show_on_checkout'],
        ];
    }

    /**
     * Payment-request eligibility for an amount/currency/country (+ wallet).
     *
     * @return array<string, mixed>
     */
    public function eligibility(CommerceScope $scope, int $amountMinor, string $currency, string $country, ?string $wallet = null): array
    {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('amount_minor must be a positive integer');
        }
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency must be a 3-letter ISO code');
        }
        $country = strtoupper(trim($country));
        if ($country !== '' && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new \InvalidArgumentException('country must be a 2-letter ISO code');
        }
        if ($wallet !== null && !in_array($wallet, self::WALLETS, true)) {
            throw new \InvalidArgumentException('wallet must be apple_pay or google_pay');
        }
        $settings = $this->settings($scope);
        $wallets = [];
        foreach ($wallet === null ? self::WALLETS : [$wallet] as $name) {
            $reasons = [];
            if (($settings['enabled'] ?? false) !== true) {
                $reasons[] = 'disabled';
            }
            if (($settings[$name . '_enabled'] ?? false) !== true) {
                $reasons[] = 'wallet_disabled';
            }
            if (($settings['configured'] ?? false) !== true) {
                $reasons[] = 'not_configured';
            }
            if ($name === 'apple_pay' && ($settings['mode'] ?? 'sandbox') === 'live' && ($settings['domain_verified'] ?? false) !== true) {
                $reasons[] = 'domain_not_verified';
            }
            if (!in_array($currency, $this->stringList($settings['currencies'] ?? []), true)) {
                $reasons[] = 'currency_not_supported';
            }
            $countries = $this->stringList($settings['countries'] ?? []);
            if ($country !== '' && $countries !== [] && !in_array($country, $countries, true)) {
                $reasons[] = 'country_not_supported';
            }
            $min = $this->intValue($settings['min_amount_minor'] ?? 0);
            $max = $this->intValue($settings['max_amount_minor'] ?? 0);
            if ($min > 0 && $amountMinor < $min) {
                $reasons[] = 'below_minimum';
            }
            if ($max > 0 && $amountMinor > $max) {
                $reasons[] = 'above_maximum';
            }
            $wallets[] = [
                'wallet' => $name,
                'eligible' => $reasons === [],
                'reasons' => $reasons,
            ];
        }
        return [
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'country' => $country,
            'mode' => $settings['mode'],
            'merchant_country' => $settings['merchant_country'],
            'wallets' => $wallets,
        ];
    }

    /**
     * Guest-safe PaymentIntent for an order (order number + email match in
     * scope; amount/currency from the order). Returns the client secret the
     * storefront confirms with Stripe.js / the payment request sheet.
     *
     * @return array<string, mixed>
     */
    public function createSession(CommerceScope $scope, string $wallet, string $orderNumber, string $email, string $country = ''): array
    {
        if (!in_array($wallet, self::WALLETS, true)) {
            throw new \InvalidArgumentException('wallet must be apple_pay or google_pay');
        }
        $order = $this->verifiedOrder($scope, $orderNumber, $email);
        $amount = $this->intValue($order['grand_total_minor'] ?? 0);
        $currency = strtoupper($this->stringValue($order['currency'] ?? 'USD'));
        $this->assertEligible($scope, $amount, $currency, $country, $wallet);
        $paymentId = $this->ensurePayment($order, $amount, $currency);
        return $this->openSession($scope, $wallet, $this->stringValue($order['id'] ?? ''), $paymentId, $amount, $currency, $country);
    }

    /**
     * Confirm after the wallet sheet: re-reads the PaymentIntent status
     * from Stripe (or the sandbox fake) and maps it onto payment/order.
     *
     * @return array<string, mixed>
     */
    public function confirmSession(CommerceScope $scope, string $orderNumber, string $email): array
    {
        $order = $this->verifiedOrder($scope, $orderNumber, $email, false);
        $session = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_wallet_sessions WHERE order_id = ? AND store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT 1',
            [$this->stringValue($order['id'] ?? ''), $scope->storeId, $scope->channelId]
        );
        if ($session === null) {
            throw new \InvalidArgumentException('No wallet session matches that order');
        }
        $result = $this->callTransport('get_intent', [
            'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
            'order_id' => $this->stringValue($session['order_id'] ?? ''),
            'amount_minor' => $this->intValue($session['amount_minor'] ?? 0),
            'currency' => $this->stringValue($session['currency'] ?? 'USD'),
            'idempotency_key' => 'wallet-get-' . $this->stringValue($session['provider_ref'] ?? ''),
        ], $this->credentials($this->findSettings($scope)), $this->stringValue($session['mode'] ?? 'sandbox'));
        $state = self::mapState($this->firstString($result, ['status', 'state']));
        if ($state === null) {
            throw new \RuntimeException('Stripe returned an unknown PaymentIntent status');
        }
        $this->applyState($session, $state);
        $fresh = $this->sessionByRef($this->stringValue($session['provider_ref'] ?? '')) ?? $session;
        return $this->presentSession($fresh, $scope);
    }

    /**
     * Core checkout authorize path (payment_provider=wallet_stripe).
     *
     * @return array<string, mixed>
     */
    public function authorize(string $orderId, string $paymentId, int $amountMinor, string $currency): array
    {
        $order = $this->orderById($orderId);
        if ($order === null) {
            throw new \RuntimeException('Wallet checkout requires an order');
        }
        $scope = $this->scopeFromOrder($order);
        $wallet = ($this->settings($scope)['apple_pay_enabled'] ?? false) === true ? 'apple_pay' : 'google_pay';
        $this->assertEligible($scope, $amountMinor, $currency, '', $wallet);
        $session = $this->openSession($scope, $wallet, $orderId, $paymentId, $amountMinor, strtoupper($currency), '');
        return [
            'state' => 'requires_action',
            'provider' => self::GATEWAY,
            'provider_ref' => $session['provider_ref'],
            'client_secret' => $session['client_secret'],
            'publishable_key' => $session['publishable_key'],
            'amount_minor' => $amountMinor,
            'currency' => strtoupper($currency),
        ];
    }

    /** @return array<string, mixed> */
    public function capture(string $paymentId): array
    {
        return $this->paymentAction($paymentId, 'capture_intent', 'captured');
    }

    /** @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor): array
    {
        return $this->paymentAction($paymentId, 'refund', 'refunded', $amountMinor);
    }

    /** @return array<string, mixed> */
    public function cancel(string $paymentId): array
    {
        return $this->paymentAction($paymentId, 'cancel_intent', 'cancelled');
    }

    /**
     * Apple Pay domain-association file content for the scope, or null when
     * the merchant has not pasted the Stripe-issued file yet. The
     * storefront/reverse proxy must expose it at
     * /.well-known/apple-developer-merchantid-domain-association.
     */
    public function domainAssociation(CommerceScope $scope): ?string
    {
        $row = $this->findSettings($scope);
        if ($row === null) {
            return null;
        }
        $content = $this->nullableString($row['domain_association_content'] ?? null);
        return $content === null || trim($content) === '' ? null : $content;
    }

    /**
     * Signed Stripe webhook. Verifies the Stripe-Signature header
     * (t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">) with the
     * configured webhook secret and a 300s tolerance. Replays idempotent.
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(string $rawBody, array $headers): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Stripe webhook payload must be JSON');
        }
        $data = $this->cleanRow($payload);
        $object = is_array($data['data'] ?? null) && is_array($data['data']['object'] ?? null)
            ? $this->cleanRow($data['data']['object'])
            : [];
        $providerRef = $this->firstString($object, ['id', 'payment_intent']);
        $session = $providerRef !== '' ? $this->sessionByRef($providerRef) : null;
        if ($session === null) {
            throw new \RuntimeException('Wallet session was not found');
        }
        $scope = new CommerceScope(
            $this->stringValue($session['store_id'] ?? 'default'),
            $this->stringValue($session['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($session['currency'] ?? 'USD')
        );
        $secret = $this->webhookSecret($scope);
        if ($secret === '' || !$this->stripeSignatureMatches($rawBody, $headers, $secret)) {
            throw new \RuntimeException('Invalid Stripe webhook signature');
        }
        $eventId = $this->firstString($data, ['id']);
        if ($eventId === '') {
            $eventId = 'sha256:' . hash('sha256', $rawBody);
        }
        $type = $this->firstString($data, ['type']);
        $state = $this->stateFromEvent($type, $object);
        if ($state === null) {
            return [
                'gateway' => self::GATEWAY,
                'order_id' => $this->stringValue($session['order_id'] ?? ''),
                'provider_ref' => $providerRef,
                'state' => $this->stringValue($session['state'] ?? 'pending'),
                'duplicate' => false,
                'ignored' => true,
            ];
        }
        $existing = $this->firstRow('SELECT id, state FROM ext_wallet_events WHERE event_id = ? LIMIT 1', [$eventId]);
        if ($existing !== null) {
            return $this->webhookResult($session, $this->stringValue($existing['state'] ?? $state), true);
        }
        try {
            Database::table('ext_wallet_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'event_id' => $eventId,
                'event_type' => $type,
                'provider_ref' => $providerRef,
                'state' => $state,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            return $this->webhookResult($session, $state, true);
        }
        $this->applyState($session, $state);
        return $this->webhookResult($this->sessionByRef($providerRef) ?? $session, $state, false);
    }

    /**
     * Gateway-contract webhook check across configured scopes + env secret.
     *
     * @param array<string, mixed> $headers
     */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $envSecret = trim((string) Env::get('STRIPE_WEBHOOK_SECRET', ''));
        if ($envSecret !== '' && $this->stripeSignatureMatches($rawBody, $headers, $envSecret)) {
            return true;
        }
        $rows = Database::connection()->query(
            "SELECT webhook_secret_enc FROM ext_wallet_settings WHERE webhook_secret_enc IS NOT NULL AND webhook_secret_enc <> ''"
        );
        if (!$rows instanceof \PDOStatement) {
            return false;
        }
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $secret = $this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''));
            if ($secret !== '' && $this->stripeSignatureMatches($rawBody, $headers, $secret)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Recent sessions for the admin panel (scoped, newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function sessions(CommerceScope $scope, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_wallet_sessions WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $sessions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $sessions[] = $this->presentSession($this->cleanRow($row), $scope, false);
            }
        }
        return $sessions;
    }

    // -- internals -------------------------------------------------------

    private function assertEligible(CommerceScope $scope, int $amountMinor, string $currency, string $country, string $wallet): void
    {
        $check = $this->eligibility($scope, $amountMinor, $currency, $country, $wallet)['wallets'];
        $first = is_array($check) && isset($check[0]) && is_array($check[0]) ? $check[0] : [];
        if (($first['eligible'] ?? false) !== true) {
            throw new \InvalidArgumentException('Wallet not eligible: ' . implode(',', $this->stringList($first['reasons'] ?? [])));
        }
    }

    /** @return array<string, mixed> */
    private function openSession(CommerceScope $scope, string $wallet, string $orderId, ?string $paymentId, int $amountMinor, string $currency, string $country): array
    {
        $settings = $this->settings($scope);
        $mode = $this->stringValue($settings['mode'] ?? 'sandbox');
        $idempotencyKey = 'wallet-' . $wallet . '-' . $orderId . '-' . $amountMinor . '-' . $currency;
        $existing = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_wallet_sessions WHERE idempotency_key = ? LIMIT 1',
            [$idempotencyKey]
        );
        if ($existing !== null && in_array($this->stringValue($existing['state'] ?? ''), ['pending', 'authorized', 'captured'], true)) {
            // Client secret is re-derivable only from Stripe; sandbox fake is
            // deterministic, live sessions re-fetch the intent.
            $result = $this->callTransport('get_intent', [
                'provider_ref' => $this->stringValue($existing['provider_ref'] ?? ''),
                'order_id' => $orderId,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'idempotency_key' => 'wallet-get-' . $this->stringValue($existing['provider_ref'] ?? ''),
            ], $this->credentials($this->findSettings($scope)), $mode);
            return $this->presentSession($existing, $scope, true, $this->firstString($result, ['client_secret']));
        }
        $result = $this->callTransport('create_intent', [
            'order_id' => $orderId,
            'payment_id' => $paymentId,
            'wallet' => $wallet,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'country' => $country,
            'idempotency_key' => $idempotencyKey,
        ], $this->credentials($this->findSettings($scope)), $mode);
        $providerRef = $this->firstString($result, ['provider_ref', 'id']);
        $clientSecret = $this->firstString($result, ['client_secret']);
        if ($providerRef === '' || $clientSecret === '') {
            throw new \RuntimeException('Stripe did not return a PaymentIntent client secret');
        }
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        if ($existing !== null) {
            $id = $this->stringValue($existing['id'] ?? $id);
            $stmt = Database::connection()->prepare(
                'UPDATE ext_wallet_sessions SET wallet = ?, payment_id = ?, provider_ref = ?, state = ?, country = ?, mode = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$wallet, $paymentId, $providerRef, 'pending', $country, $mode, $now, $id]);
            }
        } else {
            Database::table('ext_wallet_sessions')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'wallet' => $wallet,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'provider_ref' => $providerRef,
                'state' => 'pending',
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'country' => $country,
                'mode' => $mode,
                'idempotency_key' => $idempotencyKey,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if ($paymentId !== null && $paymentId !== '') {
            Database::table('payments')->where('id', $paymentId)->update(['provider_ref' => $providerRef]);
        }
        $saved = $this->firstRow('SELECT ' . self::SESSION_COLUMNS . ' FROM ext_wallet_sessions WHERE id = ? LIMIT 1', [$id]);
        if ($saved === null) {
            throw new \RuntimeException('Wallet session could not be saved');
        }
        return $this->presentSession($saved, $scope, true, $clientSecret);
    }

    /** @return array<string, mixed> */
    private function paymentAction(string $paymentId, string $action, string $targetState, int $amountMinor = 0): array
    {
        $session = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_wallet_sessions WHERE payment_id = ? ORDER BY created_at DESC LIMIT 1',
            [$paymentId]
        );
        if ($session === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Wallet session was not found for this payment'];
        }
        $scope = new CommerceScope(
            $this->stringValue($session['store_id'] ?? 'default'),
            $this->stringValue($session['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($session['currency'] ?? 'USD')
        );
        try {
            $result = $this->callTransport($action, [
                'order_id' => $this->stringValue($session['order_id'] ?? ''),
                'payment_id' => $paymentId,
                'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
                'amount_minor' => $amountMinor > 0 ? $amountMinor : $this->intValue($session['amount_minor'] ?? 0),
                'currency' => $this->stringValue($session['currency'] ?? 'USD'),
                'idempotency_key' => 'wallet-' . $action . '-' . $paymentId . '-' . $amountMinor,
            ], $this->credentials($this->findSettings($scope)), $this->stringValue($session['mode'] ?? 'sandbox'));
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => $exception->getMessage()];
        }
        $state = self::mapState($this->firstString($result, ['status', 'state'])) ?? $targetState;
        if ($action === 'refund' && $state === 'captured') {
            $state = 'refunded';
        }
        $this->applyState($session, $state);
        return [
            'state' => $state,
            'provider' => self::GATEWAY,
            'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
            'amount_minor' => $amountMinor > 0 ? $amountMinor : $this->intValue($session['amount_minor'] ?? 0),
            'currency' => $this->stringValue($session['currency'] ?? 'USD'),
        ];
    }

    /** @param array<string, mixed> $session */
    private function applyState(array $session, string $state): void
    {
        $stmt = Database::connection()->prepare('UPDATE ext_wallet_sessions SET state = ?, updated_at = ? WHERE id = ?');
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$state, date('Y-m-d H:i:s'), $this->stringValue($session['id'] ?? '')]);
        }
        $paymentId = $this->stringValue($session['payment_id'] ?? '');
        $orderId = $this->stringValue($session['order_id'] ?? '');
        $amount = $this->intValue($session['amount_minor'] ?? 0);
        if ($paymentId !== '') {
            $update = ['state' => $state, 'provider_ref' => $this->stringValue($session['provider_ref'] ?? '')];
            if ($state === 'captured') {
                $update['captured_amount_minor'] = $amount;
            }
            if ($state === 'refunded') {
                $update['refunded_amount_minor'] = $amount;
            }
            try {
                Database::table('payments')->where('id', $paymentId)->update($update);
            } catch (\Throwable) {
                unset($update['refunded_amount_minor']);
                Database::table('payments')->where('id', $paymentId)->update($update);
            }
        }
        if ($orderId !== '' && $state === 'captured') {
            try {
                $manager = Container::getInstance()->make(OrderManager::class);
                if ($manager instanceof OrderManager) {
                    $manager->transition($orderId, 'paid', self::GATEWAY, 'Wallet payment captured');
                }
            } catch (\Throwable) {
                // Order may already be paid/advanced; payment state is recorded.
            }
            Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $paymentId]);
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function webhookResult(array $session, string $state, bool $duplicate): array
    {
        return [
            'gateway' => self::GATEWAY,
            'order_id' => $this->stringValue($session['order_id'] ?? ''),
            'payment_id' => $this->stringValue($session['payment_id'] ?? ''),
            'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
            'state' => $state,
            'duplicate' => $duplicate,
        ];
    }

    /** @param array<string, mixed> $object */
    private function stateFromEvent(string $type, array $object): ?string
    {
        return match ($type) {
            'payment_intent.succeeded' => 'captured',
            'payment_intent.amount_capturable_updated' => 'authorized',
            'payment_intent.payment_failed' => 'failed',
            'payment_intent.canceled' => 'cancelled',
            'charge.refunded' => 'refunded',
            default => self::mapState($this->firstString($object, ['status'])),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function callTransport(string $action, array $payload, array $credentials, string $mode): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($action, $payload, $credentials, $mode);
        }
        if ($mode !== 'live') {
            return self::fakeTransport($action, $payload);
        }
        return $this->liveTransport($action, $payload, $credentials);
    }

    /**
     * Deterministic sandbox transport: same input, same PaymentIntent ref
     * and client secret, no network. Refs are pi_fake_* so a sandbox
     * session can never be mistaken for a real Stripe intent.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function fakeTransport(string $action, array $payload): array
    {
        $self = new self();
        $ref = $self->stringValue($payload['provider_ref'] ?? '');
        if ($ref === '') {
            $seed = $action . '|' . $self->stringValue($payload['idempotency_key'] ?? '')
                . '|' . $self->stringValue($payload['order_id'] ?? '') . '|' . $self->intValue($payload['amount_minor'] ?? 0)
                . '|' . $self->stringValue($payload['currency'] ?? '');
            $ref = 'pi_fake_' . substr(hash('sha256', $seed), 0, 24);
        }
        $status = match ($action) {
            'capture_intent' => 'succeeded',
            'cancel_intent' => 'canceled',
            'refund' => 'succeeded',
            'get_intent' => 'succeeded',
            default => 'requires_payment_method',
        };
        return [
            'id' => $ref,
            'provider_ref' => $ref,
            'client_secret' => $ref . '_secret_' . substr(hash('sha256', 'secret|' . $ref), 0, 16),
            'status' => $status,
            'amount' => $self->intValue($payload['amount_minor'] ?? 0),
            'currency' => strtolower($self->stringValue($payload['currency'] ?? 'usd')),
            'mode' => 'sandbox',
            'fake' => true,
        ];
    }

    /**
     * Live Stripe API adapter (NOT live-verified). Form-encoded like
     * StripeCheckout's client; wallet payment methods ride on
     * automatic_payment_methods so Apple Pay / Google Pay appear in the
     * payment request sheet when the domain and account allow them.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function liveTransport(string $action, array $payload, array $credentials): array
    {
        $secret = $credentials['secret_key'] ?? '';
        if ($secret === '') {
            throw new \RuntimeException('Stripe secret key is not configured');
        }
        $base = rtrim(trim((string) Env::get('STRIPE_API_BASE_URL', 'https://api.stripe.com')), '/');
        $ref = rawurlencode($this->stringValue($payload['provider_ref'] ?? ''));
        [$method, $path, $data] = match ($action) {
            'create_intent' => ['POST', '/v1/payment_intents', [
                'amount' => $this->intValue($payload['amount_minor'] ?? 0),
                'currency' => strtolower($this->stringValue($payload['currency'] ?? 'usd')),
                'automatic_payment_methods[enabled]' => 'true',
                'metadata[order_id]' => $this->stringValue($payload['order_id'] ?? ''),
                'metadata[payment_id]' => $this->stringValue($payload['payment_id'] ?? ''),
                'metadata[wallet]' => $this->stringValue($payload['wallet'] ?? ''),
            ]],
            'get_intent' => ['GET', '/v1/payment_intents/' . $ref, []],
            'capture_intent' => ['POST', '/v1/payment_intents/' . $ref . '/capture', []],
            'cancel_intent' => ['POST', '/v1/payment_intents/' . $ref . '/cancel', []],
            'refund' => ['POST', '/v1/refunds', [
                'payment_intent' => $this->stringValue($payload['provider_ref'] ?? ''),
                'amount' => $this->intValue($payload['amount_minor'] ?? 0),
            ]],
            default => throw new \RuntimeException('Unknown wallet transport action: ' . $action),
        };
        Http::timeout(max(1, (int) Env::get('PAYMENT_HTTP_TIMEOUT', '15')));
        $headers = [
            'Authorization' => 'Bearer ' . $secret,
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Idempotency-Key' => $this->stringValue($payload['idempotency_key'] ?? ''),
        ];
        try {
            $response = $method === 'GET' ? Http::get($base . $path, [], $headers) : Http::post($base . $path, $data, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('Stripe request failed');
        }
        if ($response->status() >= 400) {
            throw new \RuntimeException('Stripe request failed');
        }
        $decoded = json_decode((string) $response->body(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stripe returned an invalid response');
        }
        return $this->cleanRow($decoded);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, string>
     */
    private function credentials(?array $row): array
    {
        $secret = $row === null ? '' : $this->decrypt($this->stringValue($row['secret_key_enc'] ?? ''));
        if ($secret === '') {
            $secret = trim((string) Env::get('STRIPE_SECRET_KEY', (string) Env::get('PAYMENT_STRIPE_SECRET_KEY', '')));
        }
        return ['secret_key' => $secret];
    }

    private function webhookSecret(CommerceScope $scope): string
    {
        $row = $this->findSettings($scope);
        $secret = $row === null ? '' : $this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''));
        return $secret !== '' ? $secret : trim((string) Env::get('STRIPE_WEBHOOK_SECRET', ''));
    }

    /** @param array<string, mixed> $headers */
    private function stripeSignatureMatches(string $rawBody, array $headers, string $secret): bool
    {
        $header = '';
        foreach ($headers as $name => $value) {
            if (is_string($value) && strtolower((string) $name) === 'stripe-signature') {
                $header = trim($value);
                break;
            }
        }
        if ($header === '') {
            return false;
        }
        $timestamp = '';
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't') {
                $timestamp = $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }
        if ($timestamp === '' || !ctype_digit($timestamp) || $signatures === []) {
            return false;
        }
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function verifiedOrder(CommerceScope $scope, string $orderNumber, string $email, bool $mustAwaitPayment = true): array
    {
        $order = $this->firstRow(
            'SELECT id, number, customer_id, guest_email, state, currency, grand_total_minor, store_id, channel_id '
            . 'FROM orders WHERE number = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [trim($orderNumber), $scope->storeId, $scope->channelId]
        );
        if ($order === null) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        $orderEmail = strtolower(trim($this->stringValue($order['guest_email'] ?? '')));
        if ($orderEmail === '') {
            $customerId = $this->stringValue($order['customer_id'] ?? '');
            if ($customerId !== '') {
                $customer = $this->firstRow('SELECT email FROM customers WHERE id = ? LIMIT 1', [$customerId]);
                $orderEmail = $customer === null ? '' : strtolower(trim($this->stringValue($customer['email'] ?? '')));
            }
        }
        if ($orderEmail === '' || !hash_equals($orderEmail, strtolower(trim($email)))) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        if ($mustAwaitPayment && !in_array($this->stringValue($order['state'] ?? ''), ['pending', 'awaiting_payment'], true)) {
            throw new \InvalidArgumentException('Order is not awaiting payment');
        }
        return $order;
    }

    /** @param array<string, mixed> $order */
    private function ensurePayment(array $order, int $amountMinor, string $currency): string
    {
        $orderId = $this->stringValue($order['id'] ?? '');
        $existing = $this->firstRow(
            'SELECT id, state FROM payments WHERE order_id = ? AND provider = ? ORDER BY id DESC LIMIT 1',
            [$orderId, self::GATEWAY]
        );
        if ($existing !== null) {
            if ($this->stringValue($existing['state'] ?? '') === 'captured') {
                throw new \InvalidArgumentException('Order is already paid');
            }
            return $this->stringValue($existing['id'] ?? '');
        }
        $id = Ids::new();
        Database::table('payments')->insert([
            'id' => $id,
            'order_id' => $orderId,
            'provider' => self::GATEWAY,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'state' => 'pending',
            'provider_ref' => null,
            'idempotency_key' => 'wallet-pay-' . $orderId . '-' . $amountMinor,
        ]);
        return $id;
    }

    /** @return array<string, mixed>|null */
    private function orderById(string $orderId): ?array
    {
        return $this->firstRow(
            'SELECT id, number, state, currency, grand_total_minor, store_id, channel_id FROM orders WHERE id = ? LIMIT 1',
            [$orderId]
        );
    }

    /** @param array<string, mixed> $order */
    private function scopeFromOrder(array $order): CommerceScope
    {
        $store = $this->stringValue($order['store_id'] ?? '');
        $channel = $this->stringValue($order['channel_id'] ?? '');
        return new CommerceScope(
            $store !== '' ? $store : CommerceScope::DEFAULT_STORE_ID,
            $channel !== '' ? $channel : CommerceScope::DEFAULT_CHANNEL_ID,
            'en',
            strtoupper($this->stringValue($order['currency'] ?? 'USD'))
        );
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_wallet_settings WHERE store_id = ? AND channel_id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId]
        );
    }

    /** @return array<string, mixed>|null */
    private function sessionByRef(string $providerRef): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_wallet_sessions WHERE provider_ref = ? LIMIT 1',
            [$providerRef]
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function presentSettings(CommerceScope $scope, ?array $row): array
    {
        $mode = $row === null ? 'sandbox' : $this->stringValue($row['mode'] ?? 'sandbox');
        $publishableKey = $row === null ? '' : $this->stringValue($row['publishable_key'] ?? '');
        if ($publishableKey === '') {
            $publishableKey = trim((string) Env::get('STRIPE_PUBLISHABLE_KEY', ''));
        }
        $secretSet = ($row !== null && $this->stringValue($row['secret_key_enc'] ?? '') !== '')
            || trim((string) Env::get('STRIPE_SECRET_KEY', (string) Env::get('PAYMENT_STRIPE_SECRET_KEY', ''))) !== '';
        $webhookSet = ($row !== null && $this->stringValue($row['webhook_secret_enc'] ?? '') !== '')
            || trim((string) Env::get('STRIPE_WEBHOOK_SECRET', '')) !== '';
        $association = $row === null ? null : $this->nullableString($row['domain_association_content'] ?? null);
        return [
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => $row !== null && $this->boolValue($row['enabled'] ?? null),
            'apple_pay_enabled' => $row === null || $this->boolValue($row['apple_pay_enabled'] ?? null),
            'google_pay_enabled' => $row === null || $this->boolValue($row['google_pay_enabled'] ?? null),
            'mode' => $mode,
            'configured' => $mode !== 'live' || ($publishableKey !== '' && $secretSet),
            'publishable_key' => $publishableKey,
            'secret_key' => $row !== null && $this->stringValue($row['secret_key_enc'] ?? '') !== ''
                ? $this->mask($this->decrypt($this->stringValue($row['secret_key_enc'] ?? '')))
                : '',
            'secret_key_configured' => $secretSet,
            'webhook_secret' => $row !== null && $this->stringValue($row['webhook_secret_enc'] ?? '') !== ''
                ? $this->mask($this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? '')))
                : '',
            'webhook_secret_configured' => $webhookSet,
            'merchant_name' => $row === null ? '' : $this->stringValue($row['merchant_name'] ?? ''),
            'merchant_country' => $row === null ? 'US' : $this->stringValue($row['merchant_country'] ?? 'US'),
            'min_amount_minor' => $row === null ? 0 : $this->intValue($row['min_amount_minor'] ?? 0),
            'max_amount_minor' => $row === null ? 0 : $this->intValue($row['max_amount_minor'] ?? 0),
            'countries' => $row === null ? [] : $this->decodeCodes($row['countries_json'] ?? null),
            'currencies' => $row === null ? ['USD', 'EUR'] : $this->decodeCodes($row['currencies_json'] ?? null, ['USD', 'EUR']),
            'apple_pay_domain' => $row === null ? '' : $this->stringValue($row['apple_pay_domain'] ?? ''),
            'domain_verified' => $association !== null && trim($association) !== '',
            'show_on_checkout' => $row === null || $this->boolValue($row['show_on_checkout'] ?? null),
            'created_at' => $row !== null && is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => $row !== null && is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSession(array $row, CommerceScope $scope, bool $withSecret = true, string $clientSecret = ''): array
    {
        $settings = $this->settings($scope);
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'wallet' => $this->stringValue($row['wallet'] ?? 'apple_pay'),
            'gateway' => self::GATEWAY,
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'provider_ref' => $this->stringValue($row['provider_ref'] ?? ''),
            'state' => $this->stringValue($row['state'] ?? 'pending'),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? 0),
            'currency' => $this->stringValue($row['currency'] ?? 'USD'),
            'country' => $this->stringValue($row['country'] ?? ''),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'client_secret' => $withSecret ? $clientSecret : '',
            'publishable_key' => $this->stringValue($settings['publishable_key'] ?? ''),
            'merchant_name' => $this->stringValue($settings['merchant_name'] ?? ''),
            'merchant_country' => $this->stringValue($settings['merchant_country'] ?? 'US'),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function secretField(array $data, string $field, ?array $current, string $column): ?string
    {
        $existing = $current === null ? null : $this->nullableString($current[$column] ?? null);
        if (!array_key_exists($field, $data)) {
            return $existing;
        }
        $value = $data[$field];
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (str_contains($value, '•')) {
            return $existing;
        }
        if (strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' is too long');
        }
        try {
            return Encrypter::encrypt($value);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('APP_KEY must be configured before saving wallet credentials', 0, $exception);
        }
    }

    private function decrypt(string $payload): string
    {
        if ($payload === '') {
            return '';
        }
        try {
            return Encrypter::decrypt($payload);
        } catch (\Throwable) {
            return '';
        }
    }

    private function mask(string $value): string
    {
        if ($value === '') {
            return '';
        }
        return strlen($value) <= 4 ? '••••' : '••••' . substr($value, -4);
    }

    private function normalizeMode(mixed $value): string
    {
        $mode = strtolower(trim($this->stringValue($value)));
        if (!in_array($mode, ['sandbox', 'live'], true)) {
            throw new \InvalidArgumentException('mode must be sandbox or live');
        }
        return $mode;
    }

    private function normalizePublishableKey(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('publishable_key must be a string');
        }
        $key = trim($value);
        if ($key !== '' && preg_match('/^pk_(test|live)_[A-Za-z0-9]{8,}$/', $key) !== 1) {
            throw new \InvalidArgumentException('publishable_key must look like pk_test_... or pk_live_...');
        }
        return $key;
    }

    private function normalizeCountry(mixed $value, string $field): string
    {
        $country = strtoupper(trim($this->stringValue($value)));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a 2-letter ISO code');
        }
        return $country;
    }

    private function normalizeDomain(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('apple_pay_domain must be a string');
        }
        $domain = strtolower(trim($value));
        $domain = (string) preg_replace('#^https?://#', '', $domain);
        $domain = rtrim(explode('/', $domain)[0], '.');
        if ($domain !== '' && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain) !== 1) {
            throw new \InvalidArgumentException('apple_pay_domain must be a valid domain name');
        }
        return $domain;
    }

    private function normalizeAssociation(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('domain_association_content must be a string');
        }
        $content = trim($value);
        if ($content === '') {
            return null;
        }
        if (strlen($content) > 8192) {
            throw new \InvalidArgumentException('domain_association_content is too long');
        }
        return $content;
    }

    private function normalizeText(mixed $value, string $field, int $max): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $text = trim($value);
        if (strlen($text) > $max) {
            throw new \InvalidArgumentException($field . ' is too long');
        }
        return $text;
    }

    private function normalizeAmount(mixed $value, string $field): int
    {
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < 0 || $value > 2000000000) {
            throw new \InvalidArgumentException($field . ' must be an integer >= 0 (0 means no limit)');
        }
        return $value;
    }

    /** @return list<string> */
    private function normalizeCodes(mixed $value, string $field, int $length): array
    {
        if (is_string($value)) {
            $value = array_filter(array_map('trim', explode(',', $value)), static fn (string $code): bool => $code !== '');
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException($field . ' must be a list of ISO codes');
        }
        $codes = [];
        foreach ($value as $code) {
            if (!is_string($code)) {
                throw new \InvalidArgumentException($field . ' must be a list of ISO codes');
            }
            $code = strtoupper(trim($code));
            if (preg_match('/^[A-Z]{' . $length . '}$/', $code) !== 1) {
                throw new \InvalidArgumentException($field . ' contains an invalid ISO code: ' . $code);
            }
            if (!in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        if (count($codes) > 64) {
            throw new \InvalidArgumentException($field . ' must contain at most 64 codes');
        }
        return $codes;
    }

    /**
     * @param list<string> $fallback
     * @return list<string>
     */
    private function decodeCodes(mixed $value, array $fallback = []): array
    {
        if (!is_string($value) || $value === '') {
            return $fallback;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $this->stringList($decoded) : $fallback;
    }

    /** @param array<string, mixed> $data */
    private function boolField(array $data, string $field, bool $default): bool
    {
        return array_key_exists($field, $data) ? $this->normalizeBool($data[$field], $field) : $default;
    }

    private function normalizeBool(mixed $value, string $field): bool
    {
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
        throw new \InvalidArgumentException($field . ' must be a boolean (true/false)');
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    private function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return is_bool($value) ? ($value ? '1' : '0') : '';
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && is_numeric($value) ? (int) $value : 0;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }
        return $list;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     */
    private function firstString(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            $value = $this->stringValue($row[$key] ?? '');
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * @param array<mixed> $row
     * @return array<string, mixed>
     */
    private function cleanRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params): ?array
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }
}
