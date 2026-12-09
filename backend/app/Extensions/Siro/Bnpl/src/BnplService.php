<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Bnpl;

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
 * Buy-now-pay-later providers (Klarna, Afterpay, Affirm) per store/channel.
 *
 * Settings, eligibility, hosted session/redirect creation and signed
 * webhook state mapping. Credentials are encrypted at rest with the core
 * Encrypter (APP_KEY) and only ever returned masked. Sandbox mode uses a
 * deterministic fake transport (no network, stable refs) so the whole flow
 * is testable without merchant keys; live mode posts the documented
 * session contract to the provider base URL and has NOT been live-verified
 * against a real merchant account (see README).
 */
final class BnplService
{
    /** @var array<string, array{label: string, installments: int, countries: list<string>, currencies: list<string>, sandbox_base: string, live_base: string}> */
    public const PROVIDERS = [
        'klarna' => [
            'label' => 'Klarna',
            'installments' => 4,
            'countries' => ['US', 'DE', 'GB', 'SE', 'NL', 'FR', 'IT', 'ES', 'AT', 'BE', 'CH', 'NO', 'DK', 'FI', 'IE', 'PT', 'PL', 'CZ', 'AU', 'NZ', 'CA'],
            'currencies' => ['USD', 'EUR', 'GBP', 'SEK', 'NOK', 'DKK', 'CHF', 'PLN', 'CZK', 'AUD', 'NZD', 'CAD'],
            'sandbox_base' => 'https://api.playground.klarna.com',
            'live_base' => 'https://api.klarna.com',
        ],
        'afterpay' => [
            'label' => 'Afterpay',
            'installments' => 4,
            'countries' => ['US', 'AU', 'NZ', 'CA', 'GB'],
            'currencies' => ['USD', 'AUD', 'NZD', 'CAD', 'GBP'],
            'sandbox_base' => 'https://global-api-sandbox.afterpay.com',
            'live_base' => 'https://global-api.afterpay.com',
        ],
        'affirm' => [
            'label' => 'Affirm',
            'installments' => 12,
            'countries' => ['US', 'CA'],
            'currencies' => ['USD', 'CAD'],
            'sandbox_base' => 'https://sandbox.affirm.com',
            'live_base' => 'https://api.affirm.com',
        ],
    ];

    /** Provider webhook/session status => internal payment state. */
    private const STATE_MAP = [
        'pending' => 'pending',
        'created' => 'pending',
        'requires_action' => 'pending',
        'authorized' => 'authorized',
        'approved' => 'authorized',
        'captured' => 'captured',
        'paid' => 'captured',
        'completed' => 'captured',
        'settled' => 'captured',
        'declined' => 'failed',
        'failed' => 'failed',
        'error' => 'failed',
        'cancelled' => 'cancelled',
        'canceled' => 'cancelled',
        'voided' => 'cancelled',
        'refunded' => 'refunded',
        'partially_refunded' => 'partially_refunded',
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, provider, enabled, mode, merchant_id, '
        . 'api_key_enc, webhook_secret_enc, min_amount_minor, max_amount_minor, installments, '
        . 'countries_json, currencies_json, show_on_pdp, show_on_checkout, created_at, updated_at';

    private const SESSION_COLUMNS = 'id, store_id, channel_id, provider, order_id, payment_id, provider_ref, '
        . 'state, amount_minor, currency, country, mode, redirect_url, idempotency_key, created_at, updated_at';

    /** @var null|\Closure(string, string, array<string, mixed>, array<string, string>, string): array<string, mixed> */
    private readonly ?\Closure $transport;

    /**
     * @param null|callable(string, string, array<string, mixed>, array<string, string>, string): array<string, mixed> $transport
     *        Injectable provider transport for tests; null uses the sandbox
     *        fake or the live HTTP contract depending on the provider mode.
     */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    public static function isProvider(string $provider): bool
    {
        return isset(self::PROVIDERS[$provider]);
    }

    /** Gateway/provider id used in core payments, e.g. bnpl_klarna. */
    public static function gatewayId(string $provider): string
    {
        return 'bnpl_' . $provider;
    }

    public static function providerFromGateway(string $gateway): ?string
    {
        $provider = str_starts_with($gateway, 'bnpl_') ? substr($gateway, 5) : $gateway;
        return self::isProvider($provider) ? $provider : null;
    }

    public static function mapState(string $providerState): ?string
    {
        return self::STATE_MAP[strtolower(trim($providerState))] ?? null;
    }

    /**
     * Admin settings for every provider (defaults merged), credentials masked.
     *
     * @return array{providers: list<array<string, mixed>>}
     */
    public function settings(CommerceScope $scope): array
    {
        $providers = [];
        foreach (array_keys(self::PROVIDERS) as $provider) {
            $providers[] = $this->presentSettings($scope, $provider, $this->findSettings($scope, $provider));
        }
        return ['providers' => $providers];
    }

    /**
     * Idempotent upsert of one provider row. Omitted fields keep their
     * current value; an empty credential string clears it; a masked value
     * (containing •) keeps the stored secret so admin round-trips are safe.
     *
     * @param array<string, mixed> $data
     * @return array{providers: list<array<string, mixed>>}
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $provider = strtolower(trim($this->stringValue($data['provider'] ?? '')));
        if (!self::isProvider($provider)) {
            throw new \InvalidArgumentException('provider must be one of: ' . implode(', ', array_keys(self::PROVIDERS)));
        }
        $current = $this->findSettings($scope, $provider);
        $present = $this->presentSettings($scope, $provider, $current);

        $mode = array_key_exists('mode', $data)
            ? $this->normalizeMode($data['mode'])
            : $this->stringValue($present['mode'] ?? 'sandbox');
        $min = array_key_exists('min_amount_minor', $data)
            ? $this->normalizeAmount($data['min_amount_minor'], 'min_amount_minor')
            : $this->intValue($present['min_amount_minor'] ?? 0);
        $max = array_key_exists('max_amount_minor', $data)
            ? $this->normalizeAmount($data['max_amount_minor'], 'max_amount_minor')
            : $this->intValue($present['max_amount_minor'] ?? 0);
        if ($max > 0 && $min > $max) {
            throw new \InvalidArgumentException('min_amount_minor must not exceed max_amount_minor');
        }
        $installments = array_key_exists('installments', $data)
            ? $this->normalizeInstallments($data['installments'])
            : $this->intValue($present['installments'] ?? 4);

        $row = [
            'enabled' => $this->boolField($data, 'enabled', ($present['enabled'] ?? false) === true) ? 1 : 0,
            'mode' => $mode,
            'merchant_id' => $this->credentialField($data, 'merchant_id', $current, 'merchant_id', false),
            'api_key_enc' => $this->credentialField($data, 'api_key', $current, 'api_key_enc', true),
            'webhook_secret_enc' => $this->credentialField($data, 'webhook_secret', $current, 'webhook_secret_enc', true),
            'min_amount_minor' => $min,
            'max_amount_minor' => $max,
            'installments' => $installments,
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
            'show_on_pdp' => $this->boolField($data, 'show_on_pdp', ($present['show_on_pdp'] ?? true) === true) ? 1 : 0,
            'show_on_checkout' => $this->boolField($data, 'show_on_checkout', ($present['show_on_checkout'] ?? true) === true) ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_bnpl_settings SET enabled = ?, mode = ?, merchant_id = ?, api_key_enc = ?, '
                . 'webhook_secret_enc = ?, min_amount_minor = ?, max_amount_minor = ?, installments = ?, '
                . 'countries_json = ?, currencies_json = ?, show_on_pdp = ?, show_on_checkout = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND provider = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('BNPL settings could not be saved');
            }
            $stmt->execute([
                $row['enabled'], $row['mode'], $row['merchant_id'], $row['api_key_enc'], $row['webhook_secret_enc'],
                $row['min_amount_minor'], $row['max_amount_minor'], $row['installments'], $row['countries_json'],
                $row['currencies_json'], $row['show_on_pdp'], $row['show_on_checkout'], $row['updated_at'],
                $scope->storeId, $scope->channelId, $provider, $this->stringValue($current['id'] ?? ''),
            ]);
        } else {
            try {
                Database::table('ext_bnpl_settings')->insert($row + [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'provider' => $provider,
                    'created_at' => $row['updated_at'],
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope, $provider) === null) {
                    throw new \RuntimeException('BNPL settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload: enabled providers only, never credentials.
     *
     * @return array{providers: list<array<string, mixed>>}
     */
    public function publicData(CommerceScope $scope): array
    {
        $providers = [];
        foreach ($this->settings($scope)['providers'] as $settings) {
            if (($settings['enabled'] ?? false) !== true) {
                continue;
            }
            $providers[] = [
                'provider' => $settings['provider'],
                'label' => $settings['label'],
                'gateway' => self::gatewayId($this->stringValue($settings['provider'] ?? '')),
                'mode' => $settings['mode'],
                'configured' => $settings['configured'],
                'installments' => $settings['installments'],
                'min_amount_minor' => $settings['min_amount_minor'],
                'max_amount_minor' => $settings['max_amount_minor'],
                'countries' => $settings['countries'],
                'currencies' => $settings['currencies'],
                'show_on_pdp' => $settings['show_on_pdp'],
                'show_on_checkout' => $settings['show_on_checkout'],
            ];
        }
        return ['providers' => $providers];
    }

    /**
     * Eligibility per provider (or one provider) for an amount/currency/country.
     *
     * @return array{amount_minor: int, currency: string, country: string, providers: list<array<string, mixed>>}
     */
    public function eligibility(CommerceScope $scope, int $amountMinor, string $currency, string $country, ?string $provider = null): array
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
        if ($provider !== null && !self::isProvider($provider)) {
            throw new \InvalidArgumentException('provider must be one of: ' . implode(', ', array_keys(self::PROVIDERS)));
        }
        $names = $provider === null ? array_keys(self::PROVIDERS) : [$provider];
        $results = [];
        foreach ($names as $name) {
            $settings = $this->presentSettings($scope, $name, $this->findSettings($scope, $name));
            $reasons = [];
            if (($settings['enabled'] ?? false) !== true) {
                $reasons[] = 'disabled';
            }
            if (($settings['configured'] ?? false) !== true) {
                $reasons[] = 'not_configured';
            }
            if (!in_array($currency, $this->stringList($settings['currencies'] ?? []), true)) {
                $reasons[] = 'currency_not_supported';
            }
            if ($country !== '' && !in_array($country, $this->stringList($settings['countries'] ?? []), true)) {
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
            $installments = max(1, $this->intValue($settings['installments'] ?? 4));
            $results[] = [
                'provider' => $name,
                'label' => self::PROVIDERS[$name]['label'],
                'gateway' => self::gatewayId($name),
                'eligible' => $reasons === [],
                'reasons' => $reasons,
                'mode' => $settings['mode'],
                'installments' => $installments,
                'installment_amount_minor' => (int) ceil($amountMinor / $installments),
                'min_amount_minor' => $min,
                'max_amount_minor' => $max,
            ];
        }
        return ['amount_minor' => $amountMinor, 'currency' => $currency, 'country' => $country, 'providers' => $results];
    }

    /**
     * Guest-safe hosted session: order number + email must match inside the
     * scope (Returns & RMA pattern); amount/currency come from the order.
     *
     * @return array<string, mixed>
     */
    public function createSession(CommerceScope $scope, string $provider, string $orderNumber, string $email, string $country = ''): array
    {
        if (!self::isProvider($provider)) {
            throw new \InvalidArgumentException('provider must be one of: ' . implode(', ', array_keys(self::PROVIDERS)));
        }
        $order = $this->verifiedOrder($scope, $orderNumber, $email);
        $amount = $this->intValue($order['grand_total_minor'] ?? 0);
        $currency = strtoupper($this->stringValue($order['currency'] ?? 'USD'));
        $check = $this->eligibility($scope, $amount, $currency, $country, $provider)['providers'][0];
        if (($check['eligible'] ?? false) !== true) {
            throw new \InvalidArgumentException('BNPL not eligible: ' . implode(',', $this->stringList($check['reasons'] ?? [])));
        }
        $paymentId = $this->ensurePayment($order, $provider, $amount, $currency);
        return $this->openSession($scope, $provider, $this->stringValue($order['id'] ?? ''), $paymentId, $amount, $currency, $country);
    }

    /**
     * Core checkout authorize path (payment_provider=bnpl_<provider>).
     * Scope is resolved from the order row.
     *
     * @return array<string, mixed>
     */
    public function authorize(string $provider, string $orderId, string $paymentId, int $amountMinor, string $currency): array
    {
        $order = $this->orderById($orderId);
        if ($order === null) {
            throw new \RuntimeException('BNPL requires an order');
        }
        $scope = $this->scopeFromOrder($order);
        $check = $this->eligibility($scope, $amountMinor, $currency, '', $provider)['providers'][0];
        if (($check['eligible'] ?? false) !== true) {
            throw new \RuntimeException('BNPL not eligible: ' . implode(',', $this->stringList($check['reasons'] ?? [])));
        }
        $session = $this->openSession($scope, $provider, $orderId, $paymentId, $amountMinor, strtoupper($currency), '');
        return [
            'state' => 'requires_action',
            'provider' => self::gatewayId($provider),
            'provider_ref' => $session['provider_ref'],
            'redirect_url' => $session['redirect_url'],
            'amount_minor' => $amountMinor,
            'currency' => strtoupper($currency),
        ];
    }

    /** @return array<string, mixed> */
    public function capture(string $paymentId): array
    {
        return $this->paymentAction($paymentId, 'capture', 'captured');
    }

    /** @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor): array
    {
        return $this->paymentAction($paymentId, 'refund', 'refunded', $amountMinor);
    }

    /** @return array<string, mixed> */
    public function cancel(string $paymentId): array
    {
        return $this->paymentAction($paymentId, 'cancel', 'cancelled');
    }

    /**
     * Signed webhook/callback. Contract: header X-Bnpl-Signature carries
     * hex HMAC-SHA256 of the raw body with the provider webhook secret
     * (optional sha256= prefix). Payload: {event_id, type|status,
     * provider_ref|session_id, order_id?}. Replays are idempotent.
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(string $provider, string $rawBody, array $headers): array
    {
        if (!self::isProvider($provider)) {
            throw new \InvalidArgumentException('Unknown BNPL provider');
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('BNPL webhook payload must be JSON');
        }
        $data = $this->cleanRow($payload);
        $providerRef = $this->firstString($data, ['provider_ref', 'session_id', 'reference', 'id']);
        $session = $providerRef !== '' ? $this->sessionByRef($provider, $providerRef) : null;
        if ($session === null) {
            throw new \RuntimeException('BNPL session was not found');
        }
        $scope = new CommerceScope(
            $this->stringValue($session['store_id'] ?? 'default'),
            $this->stringValue($session['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($session['currency'] ?? 'USD')
        );
        $secret = $this->webhookSecret($scope, $provider);
        if ($secret === '' || !$this->signatureMatches($rawBody, $headers, $secret)) {
            throw new \RuntimeException('Invalid BNPL webhook signature');
        }
        $eventId = $this->firstString($data, ['event_id', 'eventId']);
        if ($eventId === '') {
            $eventId = 'sha256:' . hash('sha256', $rawBody);
        }
        $type = $this->firstString($data, ['type', 'status', 'event']);
        $state = self::mapState($type);
        if ($state === null) {
            throw new \InvalidArgumentException('Unknown BNPL webhook state: ' . $type);
        }
        $existing = $this->firstRow(
            'SELECT id, state FROM ext_bnpl_events WHERE provider = ? AND event_id = ? LIMIT 1',
            [$provider, $eventId]
        );
        if ($existing !== null) {
            return $this->webhookResult($provider, $session, $this->stringValue($existing['state'] ?? $state), true);
        }
        try {
            Database::table('ext_bnpl_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'provider' => $provider,
                'event_id' => $eventId,
                'event_type' => $type,
                'provider_ref' => $providerRef,
                'state' => $state,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            return $this->webhookResult($provider, $session, $state, true);
        }
        $this->applyState($session, $state);
        $fresh = $this->sessionByRef($provider, $providerRef) ?? $session;
        return $this->webhookResult($provider, $fresh, $state, false);
    }

    /**
     * Gateway-contract webhook check: true when any configured provider
     * secret validates the signature.
     *
     * @param array<string, mixed> $headers
     */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $rows = Database::connection()->query(
            "SELECT store_id, channel_id, provider, webhook_secret_enc FROM ext_bnpl_settings WHERE webhook_secret_enc IS NOT NULL AND webhook_secret_enc <> ''"
        );
        if (!$rows instanceof \PDOStatement) {
            return false;
        }
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $secret = $this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''));
            if ($secret !== '' && $this->signatureMatches($rawBody, $headers, $secret)) {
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
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_bnpl_sessions WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $sessions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $sessions[] = $this->presentSession($this->cleanRow($row));
            }
        }
        return $sessions;
    }

    // -- internals -------------------------------------------------------

    /** @return array<string, mixed> */
    private function openSession(CommerceScope $scope, string $provider, string $orderId, ?string $paymentId, int $amountMinor, string $currency, string $country): array
    {
        $settingsRow = $this->findSettings($scope, $provider);
        $settings = $this->presentSettings($scope, $provider, $settingsRow);
        $mode = $this->stringValue($settings['mode'] ?? 'sandbox');
        $idempotencyKey = 'bnpl-' . $provider . '-' . $orderId . '-' . $amountMinor . '-' . $currency;
        $existing = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_bnpl_sessions WHERE idempotency_key = ? LIMIT 1',
            [$idempotencyKey]
        );
        if ($existing !== null && in_array($this->stringValue($existing['state'] ?? ''), ['pending', 'authorized', 'captured'], true)) {
            return $this->presentSession($existing);
        }
        $result = $this->callTransport($provider, 'create_session', [
            'order_id' => $orderId,
            'payment_id' => $paymentId,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'country' => $country,
            'installments' => $this->intValue($settings['installments'] ?? 4),
            'idempotency_key' => $idempotencyKey,
            'success_url' => $this->storefrontBase() . '/checkout',
            'cancel_url' => $this->storefrontBase() . '/cart?checkout=cancelled',
        ], $this->credentials($settingsRow), $mode);
        $providerRef = $this->firstString($result, ['provider_ref', 'session_id', 'id', 'reference']);
        $redirectUrl = $this->firstString($result, ['redirect_url', 'url', 'checkout_url']);
        if ($providerRef === '' || $redirectUrl === '') {
            throw new \RuntimeException('BNPL provider did not return a redirect session');
        }
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        if ($existing !== null) {
            $id = $this->stringValue($existing['id'] ?? $id);
            $stmt = Database::connection()->prepare(
                'UPDATE ext_bnpl_sessions SET payment_id = ?, provider_ref = ?, state = ?, country = ?, mode = ?, '
                . 'redirect_url = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$paymentId, $providerRef, 'pending', $country, $mode, $redirectUrl, $now, $id]);
            }
        } else {
            Database::table('ext_bnpl_sessions')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'provider' => $provider,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'provider_ref' => $providerRef,
                'state' => 'pending',
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'country' => $country,
                'mode' => $mode,
                'redirect_url' => $redirectUrl,
                'idempotency_key' => $idempotencyKey,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if ($paymentId !== null && $paymentId !== '') {
            Database::table('payments')->where('id', $paymentId)->update(['provider_ref' => $providerRef]);
        }
        $saved = $this->firstRow('SELECT ' . self::SESSION_COLUMNS . ' FROM ext_bnpl_sessions WHERE id = ? LIMIT 1', [$id]);
        if ($saved === null) {
            throw new \RuntimeException('BNPL session could not be saved');
        }
        return $this->presentSession($saved);
    }

    /** @return array<string, mixed> */
    private function paymentAction(string $paymentId, string $action, string $targetState, int $amountMinor = 0): array
    {
        $session = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_bnpl_sessions WHERE payment_id = ? ORDER BY created_at DESC LIMIT 1',
            [$paymentId]
        );
        if ($session === null) {
            return ['state' => 'failed', 'provider' => 'bnpl', 'error' => 'BNPL session was not found for this payment'];
        }
        $provider = $this->stringValue($session['provider'] ?? '');
        $scope = new CommerceScope(
            $this->stringValue($session['store_id'] ?? 'default'),
            $this->stringValue($session['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($session['currency'] ?? 'USD')
        );
        try {
            $result = $this->callTransport($provider, $action, [
                'order_id' => $this->stringValue($session['order_id'] ?? ''),
                'payment_id' => $paymentId,
                'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
                'amount_minor' => $amountMinor > 0 ? $amountMinor : $this->intValue($session['amount_minor'] ?? 0),
                'currency' => $this->stringValue($session['currency'] ?? 'USD'),
                'idempotency_key' => 'bnpl-' . $action . '-' . $paymentId . '-' . $amountMinor,
            ], $this->credentials($this->findSettings($scope, $provider)), $this->stringValue($session['mode'] ?? 'sandbox'));
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => self::gatewayId($provider), 'error' => $exception->getMessage()];
        }
        $state = self::mapState($this->firstString($result, ['state', 'status'])) ?? $targetState;
        $this->applyState($session, $state);
        return [
            'state' => $state,
            'provider' => self::gatewayId($provider),
            'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
            'amount_minor' => $amountMinor > 0 ? $amountMinor : $this->intValue($session['amount_minor'] ?? 0),
            'currency' => $this->stringValue($session['currency'] ?? 'USD'),
        ];
    }

    /** @param array<string, mixed> $session */
    private function applyState(array $session, string $state): void
    {
        $now = date('Y-m-d H:i:s');
        $stmt = Database::connection()->prepare('UPDATE ext_bnpl_sessions SET state = ?, updated_at = ? WHERE id = ?');
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$state, $now, $this->stringValue($session['id'] ?? '')]);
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
                // Older payment schemas may lack refunded_amount_minor.
                unset($update['refunded_amount_minor']);
                Database::table('payments')->where('id', $paymentId)->update($update);
            }
        }
        if ($orderId !== '' && $state === 'captured') {
            try {
                $manager = Container::getInstance()->make(OrderManager::class);
                if ($manager instanceof OrderManager) {
                    $manager->transition($orderId, 'paid', self::gatewayId($this->stringValue($session['provider'] ?? '')), 'BNPL payment captured');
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
    private function webhookResult(string $provider, array $session, string $state, bool $duplicate): array
    {
        return [
            'provider' => $provider,
            'gateway' => self::gatewayId($provider),
            'order_id' => $this->stringValue($session['order_id'] ?? ''),
            'payment_id' => $this->stringValue($session['payment_id'] ?? ''),
            'provider_ref' => $this->stringValue($session['provider_ref'] ?? ''),
            'state' => $state,
            'duplicate' => $duplicate,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function callTransport(string $provider, string $action, array $payload, array $credentials, string $mode): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($provider, $action, $payload, $credentials, $mode);
        }
        if ($mode !== 'live') {
            return self::fakeTransport($provider, $action, $payload);
        }
        return $this->liveTransport($provider, $action, $payload, $credentials);
    }

    /**
     * Deterministic sandbox transport: same input, same ref/redirect, no
     * network. Redirects point at the reserved .example domain so a fake
     * session can never be mistaken for a real provider checkout.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function fakeTransport(string $provider, string $action, array $payload): array
    {
        $self = new self();
        $seed = $provider . '|' . $action . '|' . $self->stringValue($payload['idempotency_key'] ?? '')
            . '|' . $self->stringValue($payload['order_id'] ?? '') . '|' . $self->intValue($payload['amount_minor'] ?? 0)
            . '|' . $self->stringValue($payload['currency'] ?? '');
        $ref = $self->stringValue($payload['provider_ref'] ?? '');
        if ($ref === '') {
            $ref = 'bnpl_' . $provider . '_' . substr(hash('sha256', $seed), 0, 24);
        }
        $state = match ($action) {
            'capture' => 'captured',
            'refund' => 'refunded',
            'cancel' => 'cancelled',
            default => 'pending',
        };
        return [
            'provider_ref' => $ref,
            'redirect_url' => 'https://sandbox.' . $provider . '.example/checkout/' . $ref,
            'state' => $state,
            'mode' => 'sandbox',
            'fake' => true,
        ];
    }

    /**
     * Live contract adapter (NOT live-verified): JSON POST to the provider
     * base URL with HTTP Basic merchant credentials. Partner onboarding may
     * require per-provider payload mapping; see README.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function liveTransport(string $provider, string $action, array $payload, array $credentials): array
    {
        $merchantId = $credentials['merchant_id'] ?? '';
        $apiKey = $credentials['api_key'] ?? '';
        if ($merchantId === '' || $apiKey === '') {
            throw new \RuntimeException('BNPL provider credentials are not configured');
        }
        $envKey = 'BNPL_' . strtoupper($provider) . '_API_BASE_URL';
        $base = rtrim(trim((string) Env::get($envKey, self::PROVIDERS[$provider]['live_base'])), '/');
        $path = match ($action) {
            'create_session' => '/sessions',
            'capture' => '/sessions/' . rawurlencode($this->stringValue($payload['provider_ref'] ?? '')) . '/capture',
            'refund' => '/sessions/' . rawurlencode($this->stringValue($payload['provider_ref'] ?? '')) . '/refund',
            'cancel' => '/sessions/' . rawurlencode($this->stringValue($payload['provider_ref'] ?? '')) . '/cancel',
            default => '/sessions',
        };
        Http::timeout(max(1, (int) Env::get('PAYMENT_HTTP_TIMEOUT', '15')));
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($merchantId . ':' . $apiKey),
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $this->stringValue($payload['idempotency_key'] ?? ''),
        ];
        try {
            $response = Http::post($base . $path, $payload, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('BNPL provider request failed');
        }
        if ($response->status() >= 400) {
            throw new \RuntimeException('BNPL provider request failed');
        }
        $decoded = json_decode((string) $response->body(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('BNPL provider returned an invalid response');
        }
        return $this->cleanRow($decoded);
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, string>
     */
    private function credentials(?array $row): array
    {
        if ($row === null) {
            return ['merchant_id' => '', 'api_key' => ''];
        }
        return [
            'merchant_id' => $this->stringValue($row['merchant_id'] ?? ''),
            'api_key' => $this->decrypt($this->stringValue($row['api_key_enc'] ?? '')),
        ];
    }

    private function webhookSecret(CommerceScope $scope, string $provider): string
    {
        $row = $this->findSettings($scope, $provider);
        return $row === null ? '' : $this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''));
    }

    /** @param array<string, mixed> $headers */
    private function signatureMatches(string $rawBody, array $headers, string $secret): bool
    {
        $given = '';
        foreach ($headers as $name => $value) {
            if (is_string($value) && in_array(strtolower((string) $name), ['x-bnpl-signature', 'x-webhook-signature', 'x-signature'], true)) {
                $given = trim($value);
                break;
            }
        }
        if (str_starts_with($given, 'sha256=')) {
            $given = substr($given, 7);
        }
        return $given !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower($given));
    }

    /** @return array<string, mixed> */
    private function verifiedOrder(CommerceScope $scope, string $orderNumber, string $email): array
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
        if (!in_array($this->stringValue($order['state'] ?? ''), ['pending', 'awaiting_payment'], true)) {
            throw new \InvalidArgumentException('Order is not awaiting payment');
        }
        return $order;
    }

    /** @param array<string, mixed> $order */
    private function ensurePayment(array $order, string $provider, int $amountMinor, string $currency): string
    {
        $orderId = $this->stringValue($order['id'] ?? '');
        $gateway = self::gatewayId($provider);
        $existing = $this->firstRow(
            'SELECT id, state FROM payments WHERE order_id = ? AND provider = ? ORDER BY id DESC LIMIT 1',
            [$orderId, $gateway]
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
            'provider' => $gateway,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'state' => 'pending',
            'provider_ref' => null,
            'idempotency_key' => 'bnpl-pay-' . $provider . '-' . $orderId . '-' . $amountMinor,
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
    private function findSettings(CommerceScope $scope, string $provider): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_bnpl_settings WHERE store_id = ? AND channel_id = ? AND provider = ? LIMIT 1',
            [$scope->storeId, $scope->channelId, $provider]
        );
    }

    /** @return array<string, mixed>|null */
    private function sessionByRef(string $provider, string $providerRef): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_bnpl_sessions WHERE provider = ? AND provider_ref = ? LIMIT 1',
            [$provider, $providerRef]
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function presentSettings(CommerceScope $scope, string $provider, ?array $row): array
    {
        $defaults = self::PROVIDERS[$provider];
        $mode = $row === null ? 'sandbox' : $this->stringValue($row['mode'] ?? 'sandbox');
        $merchantId = $row === null ? '' : $this->stringValue($row['merchant_id'] ?? '');
        $apiKeySet = $row !== null && $this->stringValue($row['api_key_enc'] ?? '') !== '';
        $webhookSet = $row !== null && $this->stringValue($row['webhook_secret_enc'] ?? '') !== '';
        return [
            'provider' => $provider,
            'label' => $defaults['label'],
            'gateway' => self::gatewayId($provider),
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => $row !== null && $this->boolValue($row['enabled'] ?? null),
            'mode' => $mode,
            'configured' => $mode !== 'live' || ($merchantId !== '' && $apiKeySet),
            'merchant_id' => $this->mask($merchantId),
            'merchant_id_configured' => $merchantId !== '',
            'api_key' => $apiKeySet ? $this->mask($this->decrypt($this->stringValue($row['api_key_enc'] ?? ''))) : '',
            'api_key_configured' => $apiKeySet,
            'webhook_secret' => $webhookSet ? $this->mask($this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''))) : '',
            'webhook_secret_configured' => $webhookSet,
            'min_amount_minor' => $row === null ? 0 : $this->intValue($row['min_amount_minor'] ?? 0),
            'max_amount_minor' => $row === null ? 0 : $this->intValue($row['max_amount_minor'] ?? 0),
            'installments' => $row === null ? $defaults['installments'] : max(1, $this->intValue($row['installments'] ?? $defaults['installments'])),
            'countries' => $row === null ? $defaults['countries'] : $this->decodeCodes($row['countries_json'] ?? null, $defaults['countries']),
            'currencies' => $row === null ? $defaults['currencies'] : $this->decodeCodes($row['currencies_json'] ?? null, $defaults['currencies']),
            'show_on_pdp' => $row === null || $this->boolValue($row['show_on_pdp'] ?? null),
            'show_on_checkout' => $row === null || $this->boolValue($row['show_on_checkout'] ?? null),
            'created_at' => $row !== null && is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => $row !== null && is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSession(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'provider' => $this->stringValue($row['provider'] ?? ''),
            'gateway' => self::gatewayId($this->stringValue($row['provider'] ?? '')),
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'provider_ref' => $this->stringValue($row['provider_ref'] ?? ''),
            'state' => $this->stringValue($row['state'] ?? 'pending'),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? 0),
            'currency' => $this->stringValue($row['currency'] ?? 'USD'),
            'country' => $this->stringValue($row['country'] ?? ''),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'redirect_url' => $this->stringValue($row['redirect_url'] ?? ''),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function credentialField(array $data, string $field, ?array $current, string $column, bool $encrypt): ?string
    {
        $existing = $current === null ? null : ($current[$column] ?? null);
        $existingString = is_string($existing) ? $existing : ($encrypt ? null : '');
        if (!array_key_exists($field, $data)) {
            return $existingString;
        }
        $value = $data[$field];
        if ($value === null) {
            return $encrypt ? null : '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if ($value === '') {
            return $encrypt ? null : '';
        }
        if (str_contains($value, '•')) {
            return $existingString;
        }
        if (strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' is too long');
        }
        if (!$encrypt) {
            return $value;
        }
        try {
            return Encrypter::encrypt($value);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('APP_KEY must be configured before saving BNPL credentials', 0, $exception);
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

    private function storefrontBase(): string
    {
        return rtrim((string) Env::get('STOREFRONT_PUBLIC_URL', (string) Env::get('APP_URL', 'https://ecommerce.sirophp.com')), '/');
    }

    private function normalizeMode(mixed $value): string
    {
        $mode = strtolower(trim($this->stringValue($value)));
        if (!in_array($mode, ['sandbox', 'live'], true)) {
            throw new \InvalidArgumentException('mode must be sandbox or live');
        }
        return $mode;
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

    private function normalizeInstallments(mixed $value): int
    {
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < 1 || $value > 60) {
            throw new \InvalidArgumentException('installments must be between 1 and 60');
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
    private function decodeCodes(mixed $value, array $fallback): array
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
