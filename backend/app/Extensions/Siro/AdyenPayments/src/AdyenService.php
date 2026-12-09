<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AdyenPayments;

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
 * Adyen Payments per store/channel (Checkout API, hosted session/redirect).
 *
 * Flow: create a checkout session (`POST /sessions`) and redirect the
 * shopper to Adyen's hosted payment page; the payment outcome is only
 * trusted from signed standard webhooks (HMAC-SHA256 over the documented
 * colon-joined notification fields, keyed by the hex-decoded HMAC key),
 * never from the browser return. Capture / refund / cancel go through the
 * documented modification endpoints (`/payments/{pspReference}/captures`,
 * `/refunds`, `/cancels`) with an Idempotency-Key header; Adyen confirms
 * modifications asynchronously by webhook.
 *
 * Credentials (API key, merchant account, HMAC key, client key) are
 * encrypted at rest with the core Encrypter (APP_KEY) and only ever
 * returned masked to admin. The client key is public by design and is
 * exposed in the public payload while enabled.
 *
 * Sandbox mode runs a deterministic fake transport (no network, stable
 * `CS_fake_*` session ids and `psp_fake_*` references) so the whole flow
 * is testable without Adyen credentials. Live mode posts the documented
 * Adyen Checkout API contract and has NOT been live-verified against a
 * real merchant account (see README).
 */
final class AdyenService
{
    public const GATEWAY = 'adyen';

    /** Client key returned by the fake sandbox transport when none is configured. */
    public const FAKE_CLIENT_KEY = 'test_sirofakeclientkey';

    /**
     * Default currency allowlist (merchant-editable). Zero-decimal and
     * three-decimal currencies are deliberately excluded: amounts are
     * passed to Adyen in minor units as-is, so those currencies need a
     * merchant review before being added.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = [
        'EUR', 'USD', 'GBP', 'CHF', 'SEK', 'NOK', 'DKK', 'PLN', 'AUD', 'CAD',
        'SGD', 'HKD', 'NZD', 'ZAR', 'BRL', 'MXN', 'INR', 'AED', 'THB', 'MYR',
        'PHP',
    ];

    /** @var list<string> */
    public const DEFAULT_COUNTRIES = ['NL', 'DE', 'GB', 'US', 'FR', 'VN', 'SG', 'AU'];

    /** Adyen standard-notification eventCode => internal payment state. */
    private const EVENT_MAP = [
        'AUTHORISATION' => 'authorized',
        'CAPTURE' => 'captured',
        'REFUND' => 'refund_processed',
        'CANCELLATION' => 'voided',
        'CANCEL_OR_REFUND' => 'voided',
        'CHARGEBACK' => 'chargeback',
        'REFUSED' => 'failed',
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, mode, api_key_enc, merchant_account_enc, '
        . 'hmac_key_enc, client_key_enc, live_prefix, return_url, currencies_json, countries_json, '
        . 'min_amount_minor, max_amount_minor, auto_capture, show_on_checkout, created_at, updated_at';

    private const SESSION_COLUMNS = 'id, store_id, channel_id, order_id, payment_id, session_id, psp_reference, '
        . 'state, amount_minor, captured_amount_minor, refunded_amount_minor, currency, mode, reference, '
        . 'redirect_url, idempotency_key, created_at, updated_at';

    /** @var null|\Closure(string, array<string, mixed>, array<string, string>, string): array<string, mixed> */
    private readonly ?\Closure $transport;

    /**
     * @param null|callable(string, array<string, mixed>, array<string, string>, string): array<string, mixed> $transport
     *        Injectable provider transport for tests; null uses the sandbox
     *        fake or the live Adyen API depending on the configured mode.
     */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    /** Internal state for an Adyen eventCode, null when unmapped. */
    public static function mapEvent(string $eventCode): ?string
    {
        return self::EVENT_MAP[strtoupper(trim($eventCode))] ?? null;
    }

    /**
     * Adyen standard-notification HMAC signature: base64(HMAC-SHA256) over
     * pspReference:originalReference:merchantAccountCode:merchantReference:
     * amount.value:amount.currency:eventCode:success, keyed by the
     * hex-decoded HMAC key. Colons/backslashes inside values are escaped
     * per Adyen's documented signing rules.
     *
     * @param array<string, mixed> $item NotificationRequestItem
     */
    public static function notificationSignature(array $item, string $hmacKeyHex): string
    {
        $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
        $fields = [
            self::stringOf($item['pspReference'] ?? ''),
            self::stringOf($item['originalReference'] ?? ''),
            self::stringOf($item['merchantAccountCode'] ?? ''),
            self::stringOf($item['merchantReference'] ?? ''),
            self::stringOf($amount['value'] ?? ''),
            self::stringOf($amount['currency'] ?? ''),
            self::stringOf($item['eventCode'] ?? ''),
            self::stringOf($item['success'] ?? ''),
        ];
        $escaped = array_map(
            static fn (string $field): string => str_replace(['\\', ':'], ['\\\\', '\\:'], $field),
            $fields
        );
        $key = hex2bin(trim($hmacKeyHex));
        if ($key === false || $key === '') {
            return '';
        }
        return base64_encode(hash_hmac('sha256', implode(':', $escaped), $key, true));
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        return $this->presentSettings($scope, $this->findSettings($scope));
    }

    /**
     * Idempotent upsert of the scope settings row. Omitted fields keep
     * their current value; an empty credential string clears it; a masked
     * value (containing •) keeps the stored secret so admin round-trips
     * are safe.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $present = $this->presentSettings($scope, $current);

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

        $hmacEnc = $this->credentialField($data, 'hmac_key', $current, 'hmac_key_enc');
        $hmacKey = $hmacEnc === null ? '' : $this->decrypt($hmacEnc);
        if ($hmacKey !== '' && (strlen($hmacKey) % 2 !== 0 || !ctype_xdigit($hmacKey))) {
            throw new \InvalidArgumentException('hmac_key must be the hex HMAC key from the Adyen Customer Area');
        }
        $livePrefix = array_key_exists('live_prefix', $data)
            ? trim($this->stringValue($data['live_prefix']))
            : $this->stringValue($present['live_prefix'] ?? '');
        if ($livePrefix !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,127}$/', $livePrefix) !== 1) {
            throw new \InvalidArgumentException('live_prefix must be the live URL prefix from the Adyen Customer Area');
        }
        $returnUrl = array_key_exists('return_url', $data)
            ? trim($this->stringValue($data['return_url']))
            : $this->stringValue($present['return_url'] ?? '');
        if ($returnUrl !== '' && !str_starts_with($returnUrl, 'https://') && !str_starts_with($returnUrl, '/')) {
            throw new \InvalidArgumentException('return_url must be an https URL or a storefront path');
        }

        $row = [
            'enabled' => $this->boolField($data, 'enabled', ($present['enabled'] ?? false) === true) ? 1 : 0,
            'mode' => $mode,
            'api_key_enc' => $this->credentialField($data, 'api_key', $current, 'api_key_enc'),
            'merchant_account_enc' => $this->credentialField($data, 'merchant_account', $current, 'merchant_account_enc'),
            'hmac_key_enc' => $hmacEnc,
            'client_key_enc' => $this->credentialField($data, 'client_key', $current, 'client_key_enc'),
            'live_prefix' => $livePrefix,
            'return_url' => $returnUrl,
            'currencies_json' => json_encode(
                array_key_exists('currencies', $data)
                    ? $this->normalizeCodes($data['currencies'], 'currencies', 3)
                    : $this->stringList($present['currencies'] ?? []),
                JSON_THROW_ON_ERROR
            ),
            'countries_json' => json_encode(
                array_key_exists('countries', $data)
                    ? $this->normalizeCodes($data['countries'], 'countries', 2)
                    : $this->stringList($present['countries'] ?? []),
                JSON_THROW_ON_ERROR
            ),
            'min_amount_minor' => $min,
            'max_amount_minor' => $max,
            'auto_capture' => $this->boolField($data, 'auto_capture', ($present['auto_capture'] ?? true) === true) ? 1 : 0,
            'show_on_checkout' => $this->boolField($data, 'show_on_checkout', ($present['show_on_checkout'] ?? true) === true) ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_adyen_settings SET enabled = ?, mode = ?, api_key_enc = ?, merchant_account_enc = ?, '
                . 'hmac_key_enc = ?, client_key_enc = ?, live_prefix = ?, return_url = ?, currencies_json = ?, '
                . 'countries_json = ?, min_amount_minor = ?, max_amount_minor = ?, auto_capture = ?, '
                . 'show_on_checkout = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Adyen settings could not be saved');
            }
            $stmt->execute([
                $row['enabled'], $row['mode'], $row['api_key_enc'], $row['merchant_account_enc'],
                $row['hmac_key_enc'], $row['client_key_enc'], $row['live_prefix'], $row['return_url'],
                $row['currencies_json'], $row['countries_json'], $row['min_amount_minor'],
                $row['max_amount_minor'], $row['auto_capture'], $row['show_on_checkout'], $row['updated_at'],
                $scope->storeId, $scope->channelId, $this->stringValue($current['id'] ?? ''),
            ]);
        } else {
            try {
                Database::table('ext_adyen_settings')->insert($row + [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $row['updated_at'],
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Adyen settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload. The client key is public by design and is
     * only exposed while enabled; secrets never leave.
     *
     * @return array<string, mixed>
     */
    public function publicData(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        $settings = $this->presentSettings($scope, $row);
        $enabled = ($settings['enabled'] ?? false) === true;
        return [
            'provider' => self::GATEWAY,
            'gateway' => self::GATEWAY,
            'label' => 'Adyen',
            'enabled' => $enabled,
            'mode' => $settings['mode'],
            'configured' => $settings['configured'],
            'client_key' => $enabled ? $this->publicClientKey($row, $this->stringValue($settings['mode'] ?? 'sandbox')) : '',
            'currencies' => $settings['currencies'],
            'countries' => $settings['countries'],
            'min_amount_minor' => $settings['min_amount_minor'],
            'max_amount_minor' => $settings['max_amount_minor'],
            'auto_capture' => $settings['auto_capture'],
            'show_on_checkout' => $settings['show_on_checkout'],
        ];
    }

    /**
     * Eligibility for an amount/currency (and optional shopper country).
     *
     * @return array{amount_minor: int, currency: string, country: string, eligible: bool, reasons: list<string>, mode: string, min_amount_minor: int, max_amount_minor: int}
     */
    public function eligibility(CommerceScope $scope, int $amountMinor, string $currency, string $country = ''): array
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
        $settings = $this->presentSettings($scope, $this->findSettings($scope));
        $min = $this->intValue($settings['min_amount_minor'] ?? 0);
        $max = $this->intValue($settings['max_amount_minor'] ?? 0);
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
        if ($min > 0 && $amountMinor < $min) {
            $reasons[] = 'below_minimum';
        }
        if ($max > 0 && $amountMinor > $max) {
            $reasons[] = 'above_maximum';
        }
        return [
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'country' => $country,
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'mode' => $this->stringValue($settings['mode'] ?? 'sandbox'),
            'min_amount_minor' => $min,
            'max_amount_minor' => $max,
        ];
    }

    /**
     * Guest-safe hosted-checkout session: order number + email must match
     * inside the scope; amount/currency come from the order. Returns the
     * session id and the Adyen redirect URL for the shopper.
     *
     * @return array<string, mixed>
     */
    public function createSession(CommerceScope $scope, string $orderNumber, string $email, string $country = ''): array
    {
        $order = $this->verifiedOrder($scope, $orderNumber, $email);
        $amount = $this->intValue($order['grand_total_minor'] ?? 0);
        $currency = strtoupper($this->stringValue($order['currency'] ?? 'EUR'));
        $this->assertEligible($scope, $amount, $currency, $country);
        $paymentId = $this->ensurePayment($order, $amount, $currency);
        $reference = $this->stringValue($order['number'] ?? '');
        return $this->openSession(
            $scope,
            $this->stringValue($order['id'] ?? ''),
            $paymentId,
            $amount,
            $currency,
            $reference !== '' ? $reference : $this->stringValue($order['id'] ?? ''),
            $country
        );
    }

    /**
     * Guest-safe payment status for the return page: order number + email
     * must match; returns only the state, never credentials. The browser
     * return itself is not proof of payment — state changes only via
     * signed webhooks or modification calls.
     *
     * @return array<string, mixed>
     */
    public function sessionStatus(CommerceScope $scope, string $orderNumber, string $email): array
    {
        $order = $this->firstRow(
            'SELECT id, number, customer_id, guest_email, state, currency, grand_total_minor, store_id, channel_id '
            . 'FROM orders WHERE number = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [trim($orderNumber), $scope->storeId, $scope->channelId]
        );
        if ($order === null || !$this->emailMatches($order, $email)) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        $row = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE order_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$this->stringValue($order['id'] ?? '')]
        );
        return [
            'provider' => self::GATEWAY,
            'order_number' => $this->stringValue($order['number'] ?? ''),
            'state' => $row === null ? 'pending' : $this->stringValue($row['state'] ?? 'pending'),
            'amount_minor' => $row === null ? $this->intValue($order['grand_total_minor'] ?? 0) : $this->intValue($row['amount_minor'] ?? 0),
            'currency' => $row === null ? strtoupper($this->stringValue($order['currency'] ?? 'EUR')) : $this->stringValue($row['currency'] ?? 'EUR'),
            'mode' => $row === null ? 'sandbox' : $this->stringValue($row['mode'] ?? 'sandbox'),
        ];
    }

    /**
     * Core checkout authorize path (payment_provider=adyen). Scope is
     * resolved from the order row; the return carries the hosted-checkout
     * redirect for the storefront.
     *
     * @return array<string, mixed>
     */
    public function authorize(string $orderId, string $paymentId, int $amountMinor, string $currency): array
    {
        $order = $this->orderById($orderId);
        if ($order === null) {
            throw new \RuntimeException('Adyen requires an order');
        }
        $scope = $this->scopeFromOrder($order);
        $currency = strtoupper($currency);
        $this->assertEligible($scope, $amountMinor, $currency);
        $reference = $this->stringValue($order['number'] ?? '');
        $created = $this->openSession(
            $scope,
            $orderId,
            $paymentId,
            $amountMinor,
            $currency,
            $reference !== '' ? $reference : $orderId,
            ''
        );
        return [
            'state' => 'requires_action',
            'provider' => self::GATEWAY,
            'provider_ref' => $created['session_id'],
            'session_id' => $created['session_id'],
            'redirect_url' => $created['redirect_url'],
            'client_key' => $created['client_key'],
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ];
    }

    /** @return array<string, mixed> */
    public function capture(string $paymentId): array
    {
        $row = $this->sessionRowByPaymentId($paymentId);
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen session was not found for this payment'];
        }
        $state = $this->stringValue($row['state'] ?? '');
        if ($state === 'captured') {
            return $this->actionResult($row, 'captured');
        }
        $psp = $this->stringValue($row['psp_reference'] ?? '');
        if ($psp === '' || $state !== 'authorized') {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen payment is not capturable in state ' . $state];
        }
        try {
            $result = $this->callTransport('capture', [
                'psp_reference' => $psp,
                'reference' => $this->stringValue($row['reference'] ?? ''),
                'amount' => $this->intValue($row['amount_minor'] ?? 0),
                'currency' => $this->stringValue($row['currency'] ?? 'EUR'),
                'idempotency_key' => 'adyen-capture-' . $paymentId,
            ], $this->scopeFromRow($row), $this->stringValue($row['mode'] ?? 'sandbox'));
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => $exception->getMessage()];
        }
        $status = strtolower($this->firstString($result, ['status', 'state']));
        if ($status !== '' && !in_array($status, ['capture-received', 'captured', 'received'], true)) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen capture returned status ' . $status];
        }
        // Adyen confirms captures asynchronously (CAPTURE webhook). Record
        // the modification in the ledger and mark the payment captured, but
        // do NOT move the order to paid yet: only a successful CAPTURE
        // notification confirms the money. A failed CAPTURE notification
        // rolls session + payment back to authorized (see handleNotification).
        $this->recordModification($row, 'capture', $this->firstString($result, ['pspReference', 'psp_reference', 'id']), $this->intValue($row['amount_minor'] ?? 0));
        $this->applyState($row, 'captured', $psp);
        return $this->actionResult($this->sessionRowByPaymentId($paymentId) ?? $row, 'captured');
    }

    /** @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor): array
    {
        $row = $this->sessionRowByPaymentId($paymentId);
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen session was not found for this payment'];
        }
        $state = $this->stringValue($row['state'] ?? '');
        $captured = $this->intValue($row['captured_amount_minor'] ?? 0);
        if ($captured <= 0) {
            $captured = in_array($state, ['captured', 'partially_refunded'], true)
                ? $this->intValue($row['amount_minor'] ?? 0)
                : 0;
        }
        $refunded = $this->intValue($row['refunded_amount_minor'] ?? 0);
        if ($amountMinor <= 0 || !in_array($state, ['captured', 'partially_refunded'], true)) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen payment is not refundable in state ' . $state];
        }
        if ($refunded + $amountMinor > $captured) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Refund amount exceeds the captured amount'];
        }
        $psp = $this->stringValue($row['psp_reference'] ?? '');
        try {
            $result = $this->callTransport('refund', [
                'psp_reference' => $psp,
                'reference' => $this->stringValue($row['reference'] ?? ''),
                'amount' => $amountMinor,
                'currency' => $this->stringValue($row['currency'] ?? 'EUR'),
                'idempotency_key' => 'adyen-refund-' . $paymentId . '-' . $refunded . '-' . $amountMinor,
            ], $this->scopeFromRow($row), $this->stringValue($row['mode'] ?? 'sandbox'));
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => $exception->getMessage()];
        }
        $refundPsp = $this->firstString($result, ['pspReference', 'psp_reference', 'id']);
        // Ledger row per refund: the asynchronous REFUND webhook is matched
        // to this row (by PSP reference, else oldest pending same-amount
        // refund) so it confirms the refund instead of counting it twice.
        $this->recordModification($row, 'refund', $refundPsp, $amountMinor);
        $newRefunded = $refunded + $amountMinor;
        $target = $newRefunded >= $captured ? 'refunded' : 'partially_refunded';
        $this->applyState($row, $target, $psp, $newRefunded);
        $fresh = $this->sessionRowByPaymentId($paymentId) ?? $row;
        return $this->actionResult($fresh, $target) + [
            'refund_psp_reference' => $refundPsp,
            'refunded_amount_minor' => $newRefunded,
        ];
    }

    /**
     * Void (cancel) an authorized, uncaptured payment.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $paymentId): array
    {
        $row = $this->sessionRowByPaymentId($paymentId);
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen session was not found for this payment'];
        }
        $state = $this->stringValue($row['state'] ?? '');
        if ($state === 'voided') {
            return $this->actionResult($row, 'voided');
        }
        if (!in_array($state, ['pending', 'authorized'], true)) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Adyen payment cannot be voided in state ' . $state];
        }
        $psp = $this->stringValue($row['psp_reference'] ?? '');
        if ($psp !== '' && $state === 'authorized') {
            try {
                $cancelResult = $this->callTransport('cancel', [
                    'psp_reference' => $psp,
                    'reference' => $this->stringValue($row['reference'] ?? ''),
                    'amount' => $this->intValue($row['amount_minor'] ?? 0),
                    'currency' => $this->stringValue($row['currency'] ?? 'EUR'),
                    'idempotency_key' => 'adyen-cancel-' . $paymentId,
                ], $this->scopeFromRow($row), $this->stringValue($row['mode'] ?? 'sandbox'));
            } catch (\Throwable $exception) {
                return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => $exception->getMessage()];
            }
        }
        $this->recordModification($row, 'cancel', isset($cancelResult) ? $this->firstString($cancelResult, ['pspReference', 'psp_reference', 'id']) : '', $this->intValue($row['amount_minor'] ?? 0));
        $this->applyState($row, 'voided', $psp);
        return $this->actionResult($this->sessionRowByPaymentId($paymentId) ?? $row, 'voided');
    }

    /**
     * Signed standard webhook. Every notification item must carry a valid
     * HMAC signature (additionalData.hmacSignature) for the scope that owns
     * the session; replays are idempotent per scope + notification identity.
     * Unmapped event codes are acknowledged after signature verification so
     * Adyen stops retrying events this plugin does not consume. Respond
     * with [accepted] (the controller renders Adyen's expected body).
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(string $rawBody, array $headers): array
    {
        unset($headers);
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Adyen webhook payload must be JSON');
        }
        $data = $this->cleanRow($payload);
        $items = $data['notificationItems'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new \InvalidArgumentException('Adyen webhook notificationItems are required');
        }
        $results = [];
        foreach ($items as $entry) {
            $item = is_array($entry) && is_array($entry['NotificationRequestItem'] ?? null)
                ? $this->cleanRow($entry['NotificationRequestItem'])
                : [];
            if ($item === []) {
                throw new \InvalidArgumentException('Adyen webhook NotificationRequestItem is required');
            }
            $results[] = $this->handleNotification($item);
        }
        $first = $results[0];
        return $first + ['notifications' => $results, 'accepted' => true];
    }

    /**
     * Gateway-contract webhook check: true when any configured HMAC key
     * validates every notification item in the payload.
     *
     * @param array<string, mixed> $headers
     */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        unset($headers);
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !is_array($payload['notificationItems'] ?? null)) {
            return false;
        }
        $rows = Database::connection()->query(
            "SELECT hmac_key_enc FROM ext_adyen_settings WHERE hmac_key_enc IS NOT NULL AND hmac_key_enc <> ''"
        );
        if (!$rows instanceof \PDOStatement) {
            return false;
        }
        $keys = [];
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $key = $this->decrypt($this->stringValue($row['hmac_key_enc'] ?? ''));
                if ($key !== '') {
                    $keys[] = $key;
                }
            }
        }
        foreach ($payload['notificationItems'] as $entry) {
            $item = is_array($entry) && is_array($entry['NotificationRequestItem'] ?? null)
                ? $this->cleanRow($entry['NotificationRequestItem'])
                : [];
            $matched = false;
            foreach ($keys as $key) {
                if ($this->notificationSignatureMatches($item, $key)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }
        return $keys !== [];
    }

    /**
     * Recent Adyen sessions for the admin panel (scoped, newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function sessions(CommerceScope $scope, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE store_id = ? AND channel_id = ? '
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

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function handleNotification(array $item): array
    {
        $eventCode = strtoupper(trim($this->stringValue($item['eventCode'] ?? '')));
        if ($eventCode === '') {
            throw new \InvalidArgumentException('Adyen webhook eventCode is required');
        }
        $reference = $this->stringValue($item['merchantReference'] ?? '');
        $psp = $this->stringValue($item['pspReference'] ?? '');
        $row = $reference !== ''
            ? $this->firstRow(
                'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE reference = ? ORDER BY created_at DESC, id DESC LIMIT 1',
                [$reference]
            )
            : null;
        if ($row === null && $reference === '' && $psp !== '') {
            $row = $this->firstRow(
                'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE psp_reference = ? ORDER BY created_at DESC, id DESC LIMIT 1',
                [$psp]
            );
        }
        if ($row === null) {
            throw new \RuntimeException('Adyen session was not found');
        }
        $scope = $this->scopeFromRow($row);
        $hmacKey = $this->credential($scope, 'hmac_key_enc');
        if ($hmacKey === '' || !$this->notificationSignatureMatches($item, $hmacKey)) {
            throw new \RuntimeException('Invalid Adyen webhook signature');
        }
        $this->assertNotificationAmount($row, $item, $eventCode, $scope);

        $success = strtolower($this->stringValue($item['success'] ?? '')) === 'true';
        $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
        $eventId = implode(':', [
            $psp !== '' ? $psp : $reference,
            $eventCode,
            $success ? 'true' : 'false',
            $this->stringValue($amount['value'] ?? ''),
            $this->stringValue($item['originalReference'] ?? ''),
        ]);
        $mapped = self::mapEvent($eventCode);
        $existing = $this->firstRow(
            'SELECT id, state FROM ext_adyen_events WHERE store_id = ? AND channel_id = ? AND event_id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId, $eventId]
        );
        if ($existing !== null) {
            return $this->webhookResult($row, $eventCode, $this->stringValue($existing['state'] ?? ''), true, $mapped === null);
        }

        $current = $this->stringValue($row['state'] ?? 'pending');
        $state = $current;
        if ($mapped !== null) {
            $state = $this->resolveNotificationState($row, $eventCode, $mapped, $success);
        }
        try {
            Database::table('ext_adyen_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'event_id' => $eventId,
                'event_type' => $eventCode,
                'psp_reference' => $psp !== '' ? $psp : null,
                'reference' => $reference,
                'state' => $state,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            return $this->webhookResult($row, $eventCode, $state, true, $mapped === null);
        }
        $amountValue = $this->intValue($amount['value'] ?? 0);
        $authPsp = $this->stringValue($row['psp_reference'] ?? '');
        if ($authPsp === '') {
            $authPsp = $this->stringValue($item['originalReference'] ?? '');
        }
        if ($eventCode === 'AUTHORISATION') {
            if ($state !== $current || ($psp !== '' && $authPsp !== $psp)) {
                $this->applyState($row, $state, $psp !== '' ? $psp : $authPsp);
            }
        } elseif ($mapped === 'refund_processed') {
            $captured = $this->capturedTotal($row);
            $refunded = $this->intValue($row['refunded_amount_minor'] ?? 0);
            if ($success) {
                $matched = $this->matchModification($row, 'refund', $psp, $amountValue, 'confirmed');
                if ($matched === null) {
                    // Refund initiated outside this plugin: count it once,
                    // as its own confirmed ledger row.
                    if ($refunded + $amountValue > $captured) {
                        throw new \InvalidArgumentException('Adyen webhook refund exceeds the captured amount');
                    }
                    $this->recordModification($row, 'refund', $psp, $amountValue, 'confirmed');
                    $refunded += $amountValue;
                }
                // Matched pending/confirmed row: already counted locally,
                // the webhook only confirms it. Never add the amount again.
            } else {
                $matched = $this->matchModification($row, 'refund', $psp, $amountValue, 'failed');
                if ($matched !== null && $this->stringValue($matched['previous_status'] ?? '') === 'pending') {
                    $refunded = max(0, $refunded - $this->intValue($matched['amount_minor'] ?? $amountValue));
                }
            }
            $state = $refunded <= 0 ? 'captured'
                : ($captured > 0 && $refunded >= $captured ? 'refunded' : 'partially_refunded');
            $this->applyState($row, $state, $authPsp, $refunded);
        } elseif ($eventCode === 'CAPTURE') {
            if ($success) {
                if ($this->matchModification($row, 'capture', $psp, $amountValue, 'confirmed') === null) {
                    $this->recordModification($row, 'capture', $psp, $amountValue, 'confirmed');
                }
                $state = in_array($current, ['refunded', 'partially_refunded'], true) ? $current : 'captured';
                // Only now is the money confirmed: order may move to paid.
                $this->applyState($row, $state, $authPsp, null, true);
            } else {
                $this->matchModification($row, 'capture', $psp, $amountValue, 'failed');
                $state = in_array($current, ['refunded', 'partially_refunded'], true) ? $current : 'authorized';
                $this->applyState($row, $state, $authPsp);
                $this->rollbackOrderPaid($row);
            }
        } elseif (in_array($eventCode, ['CANCELLATION', 'CANCEL_OR_REFUND'], true)) {
            if ($success) {
                if ($this->matchModification($row, 'cancel', $psp, $amountValue, 'confirmed') === null) {
                    $this->recordModification($row, 'cancel', $psp, $amountValue, 'confirmed');
                }
                $state = in_array($current, ['captured', 'refunded', 'partially_refunded'], true) ? $current : 'voided';
                $this->applyState($row, $state, $authPsp);
            } else {
                $matched = $this->matchModification($row, 'cancel', $psp, $amountValue, 'failed');
                if ($matched !== null && $current === 'voided') {
                    $state = 'authorized';
                    $this->applyState($row, $state, $authPsp);
                }
            }
        } elseif ($mapped !== null && $state !== $current) {
            $this->applyState($row, $state, $authPsp);
        } elseif ($psp !== '' && $this->stringValue($row['psp_reference'] ?? '') === '') {
            $this->applyState($row, $current, $authPsp);
        }
        $fresh = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE id = ? LIMIT 1',
            [$this->stringValue($row['id'] ?? '')]
        ) ?? $row;
        return $this->webhookResult($fresh, $eventCode, $state, false, $mapped === null);
    }

    /** @param array<string, mixed> $row */
    private function resolveNotificationState(array $row, string $eventCode, string $mapped, bool $success): string
    {
        $current = $this->stringValue($row['state'] ?? 'pending');
        if ($eventCode === 'AUTHORISATION') {
            if (!$success) {
                return in_array($current, ['captured', 'refunded', 'partially_refunded'], true) ? $current : 'failed';
            }
            return in_array($current, ['captured', 'refunded', 'partially_refunded', 'voided'], true) ? $current : 'authorized';
        }
        if (!$success) {
            // Failed modification confirmation: capture failure returns to
            // authorized; other failures keep the recorded state.
            return $eventCode === 'CAPTURE' && $current === 'captured' ? 'authorized' : $current;
        }
        return match ($mapped) {
            'captured' => in_array($current, ['refunded', 'partially_refunded'], true) ? $current : 'captured',
            'voided' => in_array($current, ['captured', 'refunded', 'partially_refunded'], true) ? $current : 'voided',
            default => $mapped === 'refund_processed' ? $current : $mapped,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $item
     */
    private function assertNotificationAmount(array $row, array $item, string $eventCode, CommerceScope $scope): void
    {
        // Merchant account must be the one configured for this scope, when
        // both sides carry a value (signed payload, so this binds the
        // notification to this merchant, not just any valid HMAC key holder).
        $merchantAccount = $this->credential($scope, 'merchant_account_enc');
        $notifiedAccount = $this->stringValue($item['merchantAccountCode'] ?? '');
        if ($merchantAccount !== '' && $notifiedAccount !== '' && !hash_equals($merchantAccount, $notifiedAccount)) {
            throw new \InvalidArgumentException('Adyen webhook merchant account does not match the configured merchant account');
        }
        // Modification notifications reference the original authorisation.
        $originalReference = $this->stringValue($item['originalReference'] ?? '');
        $authPsp = $this->stringValue($row['psp_reference'] ?? '');
        if (in_array($eventCode, ['CAPTURE', 'REFUND', 'CANCELLATION', 'CANCEL_OR_REFUND'], true)
            && $originalReference !== '' && $authPsp !== '' && !hash_equals($authPsp, $originalReference)) {
            throw new \InvalidArgumentException('Adyen webhook originalReference does not match the authorised payment');
        }
        if (!in_array($eventCode, ['AUTHORISATION', 'CAPTURE', 'REFUND', 'CANCELLATION', 'CANCEL_OR_REFUND'], true)) {
            return;
        }
        $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
        $currency = strtoupper($this->stringValue($amount['currency'] ?? ''));
        if ($currency !== '' && $currency !== strtoupper($this->stringValue($row['currency'] ?? ''))) {
            throw new \InvalidArgumentException('Adyen webhook currency does not match the session currency');
        }
        $value = $amount['value'] ?? null;
        if (!is_int($value) && !(is_string($value) && is_numeric($value))) {
            return;
        }
        $value = (int) $value;
        if ($value < 0) {
            throw new \InvalidArgumentException('Adyen webhook amount must not be negative');
        }
        if (in_array($eventCode, ['AUTHORISATION', 'CAPTURE'], true)
            && $value !== $this->intValue($row['amount_minor'] ?? 0)) {
            throw new \InvalidArgumentException('Adyen webhook amount does not match the session amount');
        }
        if ($eventCode === 'REFUND') {
            if ($value <= 0) {
                throw new \InvalidArgumentException('Adyen webhook refund amount must be positive');
            }
            if ($value > $this->capturedTotal($row)) {
                throw new \InvalidArgumentException('Adyen webhook refund exceeds the captured amount');
            }
        }
        if (in_array($eventCode, ['CANCELLATION', 'CANCEL_OR_REFUND'], true)
            && $value > $this->intValue($row['amount_minor'] ?? 0)) {
            throw new \InvalidArgumentException('Adyen webhook cancellation amount exceeds the session amount');
        }
    }

    /**
     * Captured total for a session row, tolerating pre-ledger rows.
     *
     * @param array<string, mixed> $row
     */
    private function capturedTotal(array $row): int
    {
        $captured = $this->intValue($row['captured_amount_minor'] ?? 0);
        if ($captured <= 0 && in_array($this->stringValue($row['state'] ?? ''), ['captured', 'partially_refunded', 'refunded'], true)) {
            $captured = $this->intValue($row['amount_minor'] ?? 0);
        }
        return $captured;
    }

    /**
     * Ledger row for one capture/refund/cancel modification. Local actions
     * write a pending row; the confirming webhook matches it instead of
     * applying the money movement a second time.
     *
     * @param array<string, mixed> $row
     */
    private function recordModification(array $row, string $kind, string $pspReference, int $amountMinor, string $status = 'pending'): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_adyen_modifications')->insert([
            'id' => Ids::new(),
            'store_id' => $this->stringValue($row['store_id'] ?? ''),
            'channel_id' => $this->stringValue($row['channel_id'] ?? ''),
            'session_ref' => $this->stringValue($row['id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? '') !== '' ? $this->stringValue($row['payment_id'] ?? '') : null,
            'kind' => $kind,
            'psp_reference' => $pspReference !== '' ? $pspReference : null,
            'original_reference' => $this->stringValue($row['psp_reference'] ?? '') !== '' ? $this->stringValue($row['psp_reference'] ?? '') : null,
            'amount_minor' => $amountMinor,
            'currency' => $this->stringValue($row['currency'] ?? 'EUR'),
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Match a modification webhook to its ledger row: exact PSP reference
     * first, then the oldest still-pending row of the same kind + amount
     * (Adyen may confirm under a reference the modification response did
     * not carry). The row is moved to $status; the returned row carries
     * previous_status so callers can roll back only pending money.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function matchModification(array $row, string $kind, string $pspReference, int $amountMinor, string $status): ?array
    {
        $sessionRef = $this->stringValue($row['id'] ?? '');
        $matched = null;
        if ($pspReference !== '') {
            $matched = $this->firstRow(
                'SELECT id, amount_minor, status FROM ext_adyen_modifications '
                . 'WHERE session_ref = ? AND kind = ? AND psp_reference = ? ORDER BY created_at ASC, id ASC LIMIT 1',
                [$sessionRef, $kind, $pspReference]
            );
        }
        if ($matched === null) {
            $matched = $this->firstRow(
                'SELECT id, amount_minor, status FROM ext_adyen_modifications '
                . 'WHERE session_ref = ? AND kind = ? AND amount_minor = ? AND status = ? '
                . 'ORDER BY created_at ASC, id ASC LIMIT 1',
                [$sessionRef, $kind, $amountMinor, 'pending']
            );
        }
        if ($matched === null) {
            return null;
        }
        $previous = $this->stringValue($matched['status'] ?? '');
        if ($previous === 'pending') {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_adyen_modifications SET status = ?, psp_reference = COALESCE(psp_reference, ?), updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$status, $pspReference !== '' ? $pspReference : null, date('Y-m-d H:i:s'), $this->stringValue($matched['id'] ?? '')]);
            }
        }
        $matched['previous_status'] = $previous;
        return $matched;
    }

    /**
     * Legacy rollback: an order moved to paid before capture confirmation
     * (pre-ledger behaviour) must not stay paid when the CAPTURE webhook
     * reports failure. New captures never reach paid before confirmation.
     *
     * @param array<string, mixed> $row
     */
    private function rollbackOrderPaid(array $row): void
    {
        $orderId = $this->stringValue($row['order_id'] ?? '');
        if ($orderId === '') {
            return;
        }
        $order = $this->orderById($orderId);
        if ($order === null || $this->stringValue($order['state'] ?? '') !== 'paid') {
            return;
        }
        try {
            $manager = Container::getInstance()->make(OrderManager::class);
            if ($manager instanceof OrderManager) {
                $manager->transition($orderId, 'failed', self::GATEWAY, 'Adyen capture failed after order was marked paid');
            }
        } catch (\Throwable) {
            // Order advanced beyond paid; payment state is already rolled back.
        }
    }

    /** @param array<string, mixed> $item */
    private function notificationSignatureMatches(array $item, string $hmacKey): bool
    {
        $additional = is_array($item['additionalData'] ?? null) ? $item['additionalData'] : [];
        $given = $this->stringValue($additional['hmacSignature'] ?? '');
        $expected = self::notificationSignature($item, $hmacKey);
        return $given !== '' && $expected !== '' && hash_equals($expected, $given);
    }

    private function assertEligible(CommerceScope $scope, int $amountMinor, string $currency, string $country = ''): void
    {
        $check = $this->eligibility($scope, $amountMinor, $currency, $country);
        if ($check['eligible'] !== true) {
            throw new \RuntimeException('Adyen not eligible: ' . implode(',', $check['reasons']));
        }
    }

    /** @return array<string, mixed> */
    private function openSession(CommerceScope $scope, string $orderId, ?string $paymentId, int $amountMinor, string $currency, string $reference, string $country): array
    {
        $settingsRow = $this->findSettings($scope);
        $settings = $this->presentSettings($scope, $settingsRow);
        $mode = $this->stringValue($settings['mode'] ?? 'sandbox');
        $reference = substr($reference, 0, 80);
        $idempotencyKey = 'adyen-' . $orderId . '-' . $amountMinor . '-' . $currency;
        $existing = $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE idempotency_key = ? LIMIT 1',
            [$idempotencyKey]
        );
        if ($existing !== null && in_array($this->stringValue($existing['state'] ?? ''), ['pending', 'authorized', 'captured'], true)) {
            return $this->presentSession($existing);
        }
        $result = $this->callTransport('create_session', [
            'amount' => $amountMinor,
            'currency' => $currency,
            'reference' => $reference,
            'country_code' => strtoupper(trim($country)),
            'return_url' => $this->stringValue($settings['return_url'] ?? ''),
            'auto_capture' => ($settings['auto_capture'] ?? true) === true,
            'shopper_reference' => $orderId,
            'idempotency_key' => $idempotencyKey,
        ], $scope, $mode);
        $sessionId = $this->firstString($result, ['id', 'session_id', 'sessionId']);
        if ($sessionId === '') {
            throw new \RuntimeException('Adyen did not return a session id');
        }
        $redirectUrl = $this->firstString($result, ['url', 'redirect_url', 'redirectUrl']);
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        if ($existing !== null) {
            $id = $this->stringValue($existing['id'] ?? $id);
            $stmt = Database::connection()->prepare(
                'UPDATE ext_adyen_sessions SET payment_id = ?, session_id = ?, psp_reference = NULL, '
                . 'state = ?, captured_amount_minor = 0, refunded_amount_minor = 0, mode = ?, reference = ?, '
                . 'redirect_url = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$paymentId, $sessionId, 'pending', $mode, $reference, $redirectUrl !== '' ? $redirectUrl : null, $now, $id]);
            }
        } else {
            Database::table('ext_adyen_sessions')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'session_id' => $sessionId,
                'psp_reference' => null,
                'state' => 'pending',
                'amount_minor' => $amountMinor,
                'captured_amount_minor' => 0,
                'refunded_amount_minor' => 0,
                'currency' => $currency,
                'mode' => $mode,
                'reference' => $reference,
                'redirect_url' => $redirectUrl !== '' ? $redirectUrl : null,
                'idempotency_key' => $idempotencyKey,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if ($paymentId !== null && $paymentId !== '') {
            Database::table('payments')->where('id', $paymentId)->update(['provider_ref' => $sessionId]);
        }
        $saved = $this->firstRow('SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE id = ? LIMIT 1', [$id]);
        if ($saved === null) {
            throw new \RuntimeException('Adyen session could not be saved');
        }
        return $this->presentSession($saved);
    }

    /** @param array<string, mixed> $row */
    private function applyState(array $row, string $state, string $pspReference, ?int $refundedTotal = null, bool $confirmOrder = false): void
    {
        $previous = $this->stringValue($row['state'] ?? '');
        $amount = $this->intValue($row['amount_minor'] ?? 0);
        $captured = $this->intValue($row['captured_amount_minor'] ?? 0);
        if ($state === 'captured') {
            $captured = $amount;
        }
        if ($state === 'authorized' && in_array($previous, ['captured', 'partially_refunded', 'refunded'], true)) {
            $captured = 0;
        }
        if (in_array($state, ['partially_refunded', 'refunded'], true) && $captured <= 0) {
            $captured = $amount;
        }
        $refunded = $refundedTotal ?? $this->intValue($row['refunded_amount_minor'] ?? 0);
        $psp = $pspReference !== '' ? $pspReference : $this->stringValue($row['psp_reference'] ?? '');
        $stmt = Database::connection()->prepare(
            'UPDATE ext_adyen_sessions SET state = ?, psp_reference = ?, captured_amount_minor = ?, '
            . 'refunded_amount_minor = ?, updated_at = ? WHERE id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([
                $state,
                $psp !== '' ? $psp : null,
                $captured,
                $refunded,
                date('Y-m-d H:i:s'),
                $this->stringValue($row['id'] ?? ''),
            ]);
        }
        $paymentId = $this->stringValue($row['payment_id'] ?? '');
        $orderId = $this->stringValue($row['order_id'] ?? '');
        if ($paymentId !== '') {
            // Always write both totals, including rollbacks to zero: a
            // failed capture/refund confirmation must clear the amounts a
            // locally-accepted modification recorded.
            $update = [
                'state' => $state,
                'provider_ref' => $psp !== '' ? $psp : $this->stringValue($row['session_id'] ?? ''),
                'captured_amount_minor' => $captured,
                'refunded_amount_minor' => $refunded,
            ];
            try {
                Database::table('payments')->where('id', $paymentId)->update($update);
            } catch (\Throwable) {
                unset($update['refunded_amount_minor']);
                Database::table('payments')->where('id', $paymentId)->update($update);
            }
        }
        if ($orderId !== '' && $state === 'captured' && $confirmOrder) {
            try {
                $manager = Container::getInstance()->make(OrderManager::class);
                if ($manager instanceof OrderManager) {
                    $manager->transition($orderId, 'paid', self::GATEWAY, 'Adyen payment captured');
                }
            } catch (\Throwable) {
                // Order may already be paid/advanced; payment state is recorded.
            }
            Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $paymentId]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function actionResult(array $row, string $state): array
    {
        return [
            'state' => $state,
            'provider' => self::GATEWAY,
            'provider_ref' => $this->stringValue($row['psp_reference'] ?? '') !== ''
                ? $this->stringValue($row['psp_reference'] ?? '')
                : $this->stringValue($row['session_id'] ?? ''),
            'session_id' => $this->stringValue($row['session_id'] ?? ''),
            'psp_reference' => $this->stringValue($row['psp_reference'] ?? ''),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? 0),
            'currency' => $this->stringValue($row['currency'] ?? 'EUR'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function webhookResult(array $row, string $eventCode, string $state, bool $duplicate, bool $ignored): array
    {
        return [
            'provider' => self::GATEWAY,
            'event' => $eventCode,
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'session_id' => $this->stringValue($row['session_id'] ?? ''),
            'psp_reference' => $this->stringValue($row['psp_reference'] ?? ''),
            'reference' => $this->stringValue($row['reference'] ?? ''),
            'state' => $state,
            'duplicate' => $duplicate,
            'ignored' => $ignored,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function callTransport(string $action, array $payload, CommerceScope $scope, string $mode): array
    {
        $credentials = $this->credentials($this->findSettings($scope));
        if ($this->transport !== null) {
            return ($this->transport)($action, $payload, $credentials, $mode);
        }
        if ($mode !== 'live') {
            return self::fakeTransport($action, $payload);
        }
        return $this->liveTransport($action, $payload, $credentials);
    }

    /**
     * Deterministic sandbox transport: same input, same refs, no network.
     * Refs carry a `fake` marker so a sandbox session can never be mistaken
     * for a real Adyen session/payment.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function fakeTransport(string $action, array $payload): array
    {
        $self = new self();
        $seed = $action . '|' . $self->stringValue($payload['idempotency_key'] ?? '')
            . '|' . $self->intValue($payload['amount'] ?? 0)
            . '|' . $self->stringValue($payload['currency'] ?? '')
            . '|' . $self->stringValue($payload['psp_reference'] ?? '');
        $hash = substr(hash('sha256', $seed), 0, 24);
        return match ($action) {
            'create_session' => [
                'id' => 'CS_fake_' . $hash,
                'sessionData' => 'fake-session-data-' . $hash,
                'url' => 'https://checkout-test.adyen.com/checkout/fake/' . $hash,
                'amount' => [
                    'value' => $self->intValue($payload['amount'] ?? 0),
                    'currency' => $self->stringValue($payload['currency'] ?? 'EUR'),
                ],
                'reference' => $self->stringValue($payload['reference'] ?? ''),
                'mode' => 'sandbox',
                'fake' => true,
            ],
            'capture' => [
                'pspReference' => 'psp_fake_' . $hash,
                'status' => 'capture-received',
                'mode' => 'sandbox',
                'fake' => true,
            ],
            'refund' => [
                'pspReference' => 'psp_fake_' . $hash,
                'status' => 'refund-received',
                'mode' => 'sandbox',
                'fake' => true,
            ],
            'cancel' => [
                'pspReference' => 'psp_fake_' . $hash,
                'status' => 'cancel-received',
                'mode' => 'sandbox',
                'fake' => true,
            ],
            default => ['status' => 'received', 'mode' => 'sandbox', 'fake' => true],
        };
    }

    /**
     * Live Adyen Checkout API adapter (NOT live-verified): JSON POST with
     * X-API-Key + Idempotency-Key to the sessions / modification endpoints.
     * Live base URL uses the merchant's live URL prefix.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function liveTransport(string $action, array $payload, array $credentials): array
    {
        $apiKey = $credentials['api_key'] ?? '';
        $merchantAccount = $credentials['merchant_account'] ?? '';
        $livePrefix = $credentials['live_prefix'] ?? '';
        if ($apiKey === '' || $merchantAccount === '' || $livePrefix === '') {
            throw new \RuntimeException('Adyen live credentials are not configured');
        }
        $base = rtrim(trim((string) Env::get(
            'ADYEN_API_BASE_URL',
            'https://' . $livePrefix . '-checkout-live.adyenpayments.com/checkout/v71'
        )), '/');
        $psp = rawurlencode($this->stringValue($payload['psp_reference'] ?? ''));
        $amount = [
            'value' => $this->intValue($payload['amount'] ?? 0),
            'currency' => $this->stringValue($payload['currency'] ?? 'EUR'),
        ];
        [$path, $body] = match ($action) {
            'create_session' => ['/sessions', array_filter([
                'amount' => $amount,
                'merchantAccount' => $merchantAccount,
                'reference' => $this->stringValue($payload['reference'] ?? ''),
                'returnUrl' => $this->stringValue($payload['return_url'] ?? ''),
                'countryCode' => $this->stringValue($payload['country_code'] ?? ''),
                'shopperReference' => $this->stringValue($payload['shopper_reference'] ?? ''),
                'captureDelayHours' => ($payload['auto_capture'] ?? true) === true ? 0 : -1,
            ], static fn (mixed $value): bool => $value !== '')],
            'capture' => ['/payments/' . $psp . '/captures', [
                'amount' => $amount,
                'merchantAccount' => $merchantAccount,
                'reference' => $this->stringValue($payload['reference'] ?? ''),
            ]],
            'refund' => ['/payments/' . $psp . '/refunds', [
                'amount' => $amount,
                'merchantAccount' => $merchantAccount,
                'reference' => $this->stringValue($payload['reference'] ?? ''),
            ]],
            'cancel' => ['/payments/' . $psp . '/cancels', [
                'merchantAccount' => $merchantAccount,
                'reference' => $this->stringValue($payload['reference'] ?? ''),
            ]],
            default => throw new \RuntimeException('Unsupported Adyen action: ' . $action),
        };
        Http::timeout(max(1, (int) Env::get('PAYMENT_HTTP_TIMEOUT', '15')));
        $headers = [
            'X-API-Key' => $apiKey,
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $this->stringValue($payload['idempotency_key'] ?? ''),
        ];
        try {
            $response = Http::post($base . $path, $body, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('Adyen request failed');
        }
        $decoded = json_decode((string) $response->body(), true);
        if ($response->status() >= 400) {
            $code = '';
            if (is_array($decoded)) {
                $code = $this->stringValue($decoded['errorCode'] ?? '');
            }
            throw new \RuntimeException('Adyen request failed' . ($code !== '' ? ' (' . $code . ')' : ''));
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('Adyen returned an invalid response');
        }
        return $this->cleanRow($decoded);
    }

    /** @return array<string, mixed> */
    private function verifiedOrder(CommerceScope $scope, string $orderNumber, string $email): array
    {
        $order = $this->firstRow(
            'SELECT id, number, customer_id, guest_email, state, currency, grand_total_minor, store_id, channel_id '
            . 'FROM orders WHERE number = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [trim($orderNumber), $scope->storeId, $scope->channelId]
        );
        if ($order === null || !$this->emailMatches($order, $email)) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        if (!in_array($this->stringValue($order['state'] ?? ''), ['pending', 'awaiting_payment'], true)) {
            throw new \InvalidArgumentException('Order is not awaiting payment');
        }
        return $order;
    }

    /** @param array<string, mixed> $order */
    private function emailMatches(array $order, string $email): bool
    {
        $orderEmail = strtolower(trim($this->stringValue($order['guest_email'] ?? '')));
        if ($orderEmail === '') {
            $customerId = $this->stringValue($order['customer_id'] ?? '');
            if ($customerId !== '') {
                $customer = $this->firstRow('SELECT email FROM customers WHERE id = ? LIMIT 1', [$customerId]);
                $orderEmail = $customer === null ? '' : strtolower(trim($this->stringValue($customer['email'] ?? '')));
            }
        }
        return $orderEmail !== '' && hash_equals($orderEmail, strtolower(trim($email)));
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
            'idempotency_key' => 'adyen-pay-' . $orderId . '-' . $amountMinor,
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
            strtoupper($this->stringValue($order['currency'] ?? 'EUR'))
        );
    }

    /** @param array<string, mixed> $row */
    private function scopeFromRow(array $row): CommerceScope
    {
        return new CommerceScope(
            $this->stringValue($row['store_id'] ?? 'default'),
            $this->stringValue($row['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($row['currency'] ?? 'EUR')
        );
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_adyen_settings WHERE store_id = ? AND channel_id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId]
        );
    }

    /** @return array<string, mixed>|null */
    private function sessionRowByPaymentId(string $paymentId): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SESSION_COLUMNS . ' FROM ext_adyen_sessions WHERE payment_id = ? ORDER BY created_at DESC LIMIT 1',
            [$paymentId]
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function presentSettings(CommerceScope $scope, ?array $row): array
    {
        $mode = $row === null ? 'sandbox' : $this->stringValue($row['mode'] ?? 'sandbox');
        $apiKeySet = $row !== null && $this->stringValue($row['api_key_enc'] ?? '') !== '';
        $merchantSet = $row !== null && $this->stringValue($row['merchant_account_enc'] ?? '') !== '';
        $hmacSet = $row !== null && $this->stringValue($row['hmac_key_enc'] ?? '') !== '';
        $clientKeySet = $row !== null && $this->stringValue($row['client_key_enc'] ?? '') !== '';
        $livePrefix = $row === null ? '' : $this->stringValue($row['live_prefix'] ?? '');
        return [
            'provider' => self::GATEWAY,
            'gateway' => self::GATEWAY,
            'label' => 'Adyen',
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => $row !== null && $this->boolValue($row['enabled'] ?? null),
            'mode' => $mode,
            'configured' => $mode !== 'live' || ($apiKeySet && $merchantSet && $livePrefix !== ''),
            'webhook_configured' => $hmacSet,
            'api_key' => $apiKeySet ? $this->mask($this->decrypt($this->stringValue($row['api_key_enc'] ?? ''))) : '',
            'api_key_configured' => $apiKeySet,
            'merchant_account' => $merchantSet ? $this->mask($this->decrypt($this->stringValue($row['merchant_account_enc'] ?? ''))) : '',
            'merchant_account_configured' => $merchantSet,
            'hmac_key' => $hmacSet ? $this->mask($this->decrypt($this->stringValue($row['hmac_key_enc'] ?? ''))) : '',
            'hmac_key_configured' => $hmacSet,
            'client_key' => $clientKeySet ? $this->mask($this->decrypt($this->stringValue($row['client_key_enc'] ?? ''))) : '',
            'client_key_configured' => $clientKeySet,
            'live_prefix' => $livePrefix,
            'return_url' => $row === null ? '' : $this->stringValue($row['return_url'] ?? ''),
            'currencies' => $row === null ? self::DEFAULT_CURRENCIES : $this->decodeCodes($row['currencies_json'] ?? null, self::DEFAULT_CURRENCIES),
            'countries' => $row === null ? self::DEFAULT_COUNTRIES : $this->decodeCodes($row['countries_json'] ?? null, self::DEFAULT_COUNTRIES),
            'min_amount_minor' => $row === null ? 0 : $this->intValue($row['min_amount_minor'] ?? 0),
            'max_amount_minor' => $row === null ? 0 : $this->intValue($row['max_amount_minor'] ?? 0),
            'auto_capture' => $row === null || $this->boolValue($row['auto_capture'] ?? null),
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
        $scope = $this->scopeFromRow($row);
        $mode = $this->stringValue($row['mode'] ?? 'sandbox');
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'provider' => self::GATEWAY,
            'gateway' => self::GATEWAY,
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'session_id' => $this->stringValue($row['session_id'] ?? ''),
            'psp_reference' => $this->stringValue($row['psp_reference'] ?? ''),
            'state' => $this->stringValue($row['state'] ?? 'pending'),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? 0),
            'captured_amount_minor' => $this->intValue($row['captured_amount_minor'] ?? 0),
            'refunded_amount_minor' => $this->intValue($row['refunded_amount_minor'] ?? 0),
            'currency' => $this->stringValue($row['currency'] ?? 'EUR'),
            'mode' => $mode,
            'reference' => $this->stringValue($row['reference'] ?? ''),
            'redirect_url' => $this->stringValue($row['redirect_url'] ?? ''),
            'client_key' => $this->publicClientKey($this->findSettings($scope), $mode),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /** @param array<string, mixed>|null $row */
    private function publicClientKey(?array $row, string $mode): string
    {
        $clientKey = $row === null ? '' : $this->decrypt($this->stringValue($row['client_key_enc'] ?? ''));
        if ($clientKey !== '') {
            return $clientKey;
        }
        return $mode !== 'live' ? self::FAKE_CLIENT_KEY : '';
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, string>
     */
    private function credentials(?array $row): array
    {
        if ($row === null) {
            return ['api_key' => '', 'merchant_account' => '', 'live_prefix' => ''];
        }
        return [
            'api_key' => $this->decrypt($this->stringValue($row['api_key_enc'] ?? '')),
            'merchant_account' => $this->decrypt($this->stringValue($row['merchant_account_enc'] ?? '')),
            'live_prefix' => $this->stringValue($row['live_prefix'] ?? ''),
        ];
    }

    private function credential(CommerceScope $scope, string $column): string
    {
        $row = $this->findSettings($scope);
        return $row === null ? '' : $this->decrypt($this->stringValue($row[$column] ?? ''));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function credentialField(array $data, string $field, ?array $current, string $column): ?string
    {
        $existing = $current === null ? null : ($current[$column] ?? null);
        $existingString = is_string($existing) ? $existing : null;
        if (!array_key_exists($field, $data)) {
            return $existingString;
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
            return $existingString;
        }
        if (strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' is too long');
        }
        try {
            return Encrypter::encrypt($value);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('APP_KEY must be configured before saving Adyen credentials', 0, $exception);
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
        if ($mode === 'test') {
            $mode = 'sandbox';
        }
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
        if ($codes === []) {
            throw new \InvalidArgumentException($field . ' must contain at least one ISO code');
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

    private static function stringOf(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return is_bool($value) ? ($value ? 'true' : 'false') : '';
    }

    private function stringValue(mixed $value): string
    {
        return self::stringOf($value) === '' && is_bool($value) ? ($value ? '1' : '0') : self::stringOf($value);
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
