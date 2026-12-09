<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SquarePayments;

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
 * Square Payments per store/channel (gateway id `square`).
 *
 * Settings, eligibility, guest-safe card payment creation (Web Payments SDK
 * source_id), capture (complete), void (cancel), refund and signed webhook
 * state mapping. All four credentials (access token, application id,
 * location id, webhook signature key) are encrypted at rest with the core
 * Encrypter (APP_KEY) and only ever returned masked from admin endpoints;
 * application id + location id are public Square identifiers and are the
 * only credentials exposed to the storefront (the Web Payments SDK needs
 * them). Sandbox mode uses a deterministic fake transport (no network,
 * stable refs) so the whole flow is testable without merchant keys;
 * production mode posts the documented Square Payments API contract and
 * has NOT been live-verified against a real Square merchant account
 * (see README).
 */
final class SquarePaymentsService
{
    public const GATEWAY = 'square';

    /**
     * Square seller countries and the location currency Square settles in.
     * Merchant-editable allowlists are seeded from this map.
     *
     * @var array<string, string>
     */
    public const COUNTRY_CURRENCY = [
        'US' => 'USD',
        'CA' => 'CAD',
        'AU' => 'AUD',
        'JP' => 'JPY',
        'GB' => 'GBP',
        'IE' => 'EUR',
        'FR' => 'EUR',
        'ES' => 'EUR',
    ];

    private const PRODUCTION_BASE = 'https://connect.squareup.com';
    private const DEFAULT_API_VERSION = '2024-10-17';

    /** Square payment/refund status => internal payment state. */
    private const STATE_MAP = [
        'APPROVED' => 'authorized',
        'PENDING' => 'pending',
        'COMPLETED' => 'captured',
        'CANCELED' => 'cancelled',
        'CANCELLED' => 'cancelled',
        'FAILED' => 'failed',
        'REJECTED' => 'failed',
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, mode, capture_mode, '
        . 'access_token_enc, application_id_enc, location_id_enc, webhook_signature_key_enc, '
        . 'webhook_notification_url, min_amount_minor, max_amount_minor, countries_json, '
        . 'currencies_json, show_on_checkout, created_at, updated_at';

    private const PAYMENT_COLUMNS = 'id, store_id, channel_id, order_id, payment_id, provider_ref, '
        . 'refund_ref, state, amount_minor, captured_amount_minor, refunded_amount_minor, '
        . 'currency, country, mode, idempotency_key, created_at, updated_at';

    /** @var null|\Closure(string, array<string, mixed>, array<string, string>, string): array<string, mixed> */
    private readonly ?\Closure $transport;

    /**
     * @param null|callable(string, array<string, mixed>, array<string, string>, string): array<string, mixed> $transport
     *        Injectable Square transport for tests; null uses the sandbox
     *        fake or the production HTTP contract depending on the mode.
     */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    public static function mapState(string $squareStatus): ?string
    {
        return self::STATE_MAP[strtoupper(trim($squareStatus))] ?? null;
    }

    /**
     * Admin settings (defaults merged), every credential masked.
     *
     * @return array<string, mixed>
     */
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
        $captureMode = array_key_exists('capture_mode', $data)
            ? $this->normalizeCaptureMode($data['capture_mode'])
            : $this->stringValue($present['capture_mode'] ?? 'automatic');
        $min = array_key_exists('min_amount_minor', $data)
            ? $this->normalizeAmount($data['min_amount_minor'], 'min_amount_minor')
            : $this->intValue($present['min_amount_minor'] ?? 0);
        $max = array_key_exists('max_amount_minor', $data)
            ? $this->normalizeAmount($data['max_amount_minor'], 'max_amount_minor')
            : $this->intValue($present['max_amount_minor'] ?? 0);
        if ($max > 0 && $min > $max) {
            throw new \InvalidArgumentException('min_amount_minor must not exceed max_amount_minor');
        }
        $notificationUrl = array_key_exists('webhook_notification_url', $data)
            ? $this->normalizeNotificationUrl($data['webhook_notification_url'])
            : $this->stringValue($present['webhook_notification_url'] ?? '');

        $row = [
            'enabled' => $this->boolField($data, 'enabled', ($present['enabled'] ?? false) === true) ? 1 : 0,
            'mode' => $mode,
            'capture_mode' => $captureMode,
            'access_token_enc' => $this->credentialField($data, 'access_token', $current, 'access_token_enc'),
            'application_id_enc' => $this->credentialField($data, 'application_id', $current, 'application_id_enc'),
            'location_id_enc' => $this->credentialField($data, 'location_id', $current, 'location_id_enc'),
            'webhook_signature_key_enc' => $this->credentialField($data, 'webhook_signature_key', $current, 'webhook_signature_key_enc'),
            'webhook_notification_url' => $notificationUrl === '' ? null : $notificationUrl,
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
            'show_on_checkout' => $this->boolField($data, 'show_on_checkout', ($present['show_on_checkout'] ?? true) === true) ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_square_settings SET enabled = ?, mode = ?, capture_mode = ?, access_token_enc = ?, '
                . 'application_id_enc = ?, location_id_enc = ?, webhook_signature_key_enc = ?, '
                . 'webhook_notification_url = ?, min_amount_minor = ?, max_amount_minor = ?, countries_json = ?, '
                . 'currencies_json = ?, show_on_checkout = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Square settings could not be saved');
            }
            $stmt->execute([
                $row['enabled'], $row['mode'], $row['capture_mode'], $row['access_token_enc'],
                $row['application_id_enc'], $row['location_id_enc'], $row['webhook_signature_key_enc'],
                $row['webhook_notification_url'], $row['min_amount_minor'], $row['max_amount_minor'],
                $row['countries_json'], $row['currencies_json'], $row['show_on_checkout'], $row['updated_at'],
                $scope->storeId, $scope->channelId, $this->stringValue($current['id'] ?? ''),
            ]);
        } else {
            try {
                Database::table('ext_square_settings')->insert($row + [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $row['updated_at'],
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Square settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload. Application id + location id are public
     * Square identifiers required by the Web Payments SDK; the access
     * token and webhook signature key never leave the backend.
     *
     * @return array<string, mixed>
     */
    public function publicData(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        $settings = $this->presentSettings($scope, $row);
        $enabled = ($settings['enabled'] ?? false) === true;
        return [
            'gateway' => self::GATEWAY,
            'label' => 'Square',
            'enabled' => $enabled,
            'mode' => $settings['mode'],
            'configured' => $settings['configured'],
            'capture_mode' => $settings['capture_mode'],
            'application_id' => $enabled ? $this->decrypt($this->stringValue($row['application_id_enc'] ?? '')) : '',
            'location_id' => $enabled ? $this->decrypt($this->stringValue($row['location_id_enc'] ?? '')) : '',
            'min_amount_minor' => $settings['min_amount_minor'],
            'max_amount_minor' => $settings['max_amount_minor'],
            'countries' => $settings['countries'],
            'currencies' => $settings['currencies'],
            'show_on_checkout' => $settings['show_on_checkout'],
        ];
    }

    /**
     * Eligibility for an amount/currency/country against the scope
     * settings and the Square country/currency pairing.
     *
     * @return array<string, mixed>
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
        if ($country !== '') {
            if (!in_array($country, $this->stringList($settings['countries'] ?? []), true)) {
                $reasons[] = 'country_not_supported';
            } elseif (isset(self::COUNTRY_CURRENCY[$country]) && self::COUNTRY_CURRENCY[$country] !== $currency) {
                // A Square location settles in its own currency only.
                $reasons[] = 'currency_country_mismatch';
            }
        }
        $min = $this->intValue($settings['min_amount_minor'] ?? 0);
        $max = $this->intValue($settings['max_amount_minor'] ?? 0);
        if ($min > 0 && $amountMinor < $min) {
            $reasons[] = 'below_minimum';
        }
        if ($max > 0 && $amountMinor > $max) {
            $reasons[] = 'above_maximum';
        }
        return [
            'gateway' => self::GATEWAY,
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'mode' => $settings['mode'],
            'capture_mode' => $settings['capture_mode'],
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'country' => $country,
            'min_amount_minor' => $min,
            'max_amount_minor' => $max,
        ];
    }

    /**
     * Guest-safe payment creation: order number + email must match inside
     * the scope; amount/currency always come from the order, never the
     * request. `source_id` is the single-use Web Payments SDK token.
     *
     * @return array<string, mixed>
     */
    public function createGuestPayment(CommerceScope $scope, string $orderNumber, string $email, string $sourceId, string $country = ''): array
    {
        $order = $this->verifiedOrder($scope, $orderNumber, $email);
        return $this->createPaymentForOrder($scope, $order, null, $sourceId, $country);
    }

    /**
     * Core checkout authorize path (payment_provider=square). Scope is
     * resolved from the order row. With a `source_id` in context the card
     * payment is created immediately; without one (core place-order does
     * not carry a card token) a pending intent is recorded and the
     * shopper completes payment through the guest-safe endpoint / checkout
     * slot form with order number + email.
     *
     * @return array<string, mixed>
     */
    public function authorize(string $orderId, string $paymentId, int $amountMinor, string $currency, string $sourceId = '', string $country = ''): array
    {
        $order = $this->orderById($orderId);
        if ($order === null) {
            throw new \RuntimeException('Square requires an order');
        }
        $scope = $this->scopeFromOrder($order);
        $check = $this->eligibility($scope, $amountMinor, $currency, $country);
        if (($check['eligible'] ?? false) !== true) {
            throw new \RuntimeException('Square not eligible: ' . implode(',', $this->stringList($check['reasons'] ?? [])));
        }
        if (trim($sourceId) !== '') {
            $payment = $this->createPaymentForOrder($scope, $order, $paymentId, $sourceId, $country);
            return [
                'state' => $payment['state'],
                'provider' => self::GATEWAY,
                'provider_ref' => $payment['provider_ref'],
                'amount_minor' => $amountMinor,
                'currency' => strtoupper($currency),
            ];
        }
        $intent = $this->recordIntent($scope, $orderId, $paymentId, $amountMinor, strtoupper($currency), $country);
        $public = $this->publicData($scope);
        return [
            'state' => 'requires_action',
            'provider' => self::GATEWAY,
            'provider_ref' => $intent['provider_ref'],
            'action' => 'square_card',
            'application_id' => $public['application_id'],
            'location_id' => $public['location_id'],
            'mode' => $public['mode'],
            'amount_minor' => $amountMinor,
            'currency' => strtoupper($currency),
        ];
    }

    /** @return array<string, mixed> */
    public function capture(string $paymentId): array
    {
        return $this->paymentActionByCoreId($paymentId, 'capture');
    }

    /** @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor): array
    {
        return $this->paymentActionByCoreId($paymentId, 'refund', $amountMinor);
    }

    /** @return array<string, mixed> */
    public function void(string $paymentId): array
    {
        return $this->paymentActionByCoreId($paymentId, 'void');
    }

    /**
     * Admin capture/refund/void by extension payment id, scope-checked.
     *
     * @return array<string, mixed>
     */
    public function adminAction(CommerceScope $scope, string $id, string $action, int $amountMinor = 0): array
    {
        $row = $this->firstRow(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE id = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [$id, $scope->storeId, $scope->channelId]
        );
        if ($row === null) {
            throw new \InvalidArgumentException('Square payment was not found in this scope');
        }
        $result = $this->paymentAction($row, $action, $amountMinor);
        if (($result['state'] ?? '') === 'failed' && isset($result['error'])) {
            throw new \RuntimeException($this->stringValue($result['error']));
        }
        $fresh = $this->firstRow('SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE id = ? LIMIT 1', [$id]);
        return $fresh === null ? $result : $this->presentPayment($fresh);
    }

    /**
     * Recent payments for the admin panel (scoped, newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function payments(CommerceScope $scope, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $payments = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $payments[] = $this->presentPayment($this->cleanRow($row));
            }
        }
        return $payments;
    }

    /**
     * Signed Square webhook. Square signs
     * `notification_url + raw_body` with HMAC-SHA256 keyed by the webhook
     * signature key and sends the base64 digest in the
     * `x-square-hmacsha256-signature` header. The notification URL must be
     * byte-identical to the subscription URL configured in Square (admin
     * setting `webhook_notification_url`). Payload follows Square's event
     * envelope: {event_id, type, data: {object: {payment|refund: {...}}}}.
     * Replays are idempotent on event_id.
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(string $rawBody, array $headers): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Square webhook payload must be JSON');
        }
        $data = $this->cleanRow($payload);
        [$providerRef, $squareStatus, $isRefund] = $this->webhookObject($data);
        $payment = $providerRef !== '' ? $this->paymentByRef($providerRef) : null;

        // Verify before revealing anything about the payment. When the
        // payment is known its scope key is authoritative; otherwise any
        // configured scope key may validate (then the event is unknown).
        $verified = false;
        if ($payment !== null) {
            $scope = $this->scopeFromPayment($payment);
            $verified = $this->signatureMatches($rawBody, $headers, $this->findSettings($scope));
        } else {
            foreach ($this->allSettingsRows() as $row) {
                if ($this->signatureMatches($rawBody, $headers, $row)) {
                    $verified = true;
                    break;
                }
            }
        }
        if (!$verified) {
            throw new \RuntimeException('Invalid Square webhook signature');
        }
        if ($payment === null) {
            throw new \RuntimeException('Square payment was not found');
        }

        $type = $this->stringValue($data['type'] ?? '');
        $state = $squareStatus !== '' ? self::mapState($squareStatus) : null;
        if ($state === null) {
            throw new \InvalidArgumentException('Unknown Square webhook status: ' . $squareStatus);
        }
        if ($isRefund && $state === 'captured') {
            // A COMPLETED refund, not a completed payment.
            $refunded = $this->intValue($payment['refunded_amount_minor'] ?? 0);
            $captured = $this->intValue($payment['captured_amount_minor'] ?? 0);
            $state = $captured > 0 && $refunded >= $captured ? 'refunded' : 'partially_refunded';
        }
        $eventId = $this->stringValue($data['event_id'] ?? '');
        if ($eventId === '') {
            $eventId = 'sha256:' . hash('sha256', $rawBody);
        }
        $existing = $this->firstRow(
            'SELECT id, state FROM ext_square_events WHERE event_id = ? LIMIT 1',
            [$eventId]
        );
        if ($existing !== null) {
            return $this->webhookResult($payment, $this->stringValue($existing['state'] ?? $state), true);
        }
        try {
            Database::table('ext_square_events')->insert([
                'id' => Ids::new(),
                'store_id' => $this->stringValue($payment['store_id'] ?? 'default'),
                'channel_id' => $this->stringValue($payment['channel_id'] ?? 'web'),
                'event_id' => $eventId,
                'event_type' => $type,
                'provider_ref' => $providerRef,
                'state' => $state,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            return $this->webhookResult($payment, $state, true);
        }
        $this->applyState($payment, $state);
        $fresh = $this->paymentByRef($providerRef) ?? $payment;
        return $this->webhookResult($fresh, $state, false);
    }

    /**
     * Gateway-contract webhook check: true when any configured scope
     * signature key validates the Square signature.
     *
     * @param array<string, mixed> $headers
     */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        foreach ($this->allSettingsRows() as $row) {
            if ($this->signatureMatches($rawBody, $headers, $row)) {
                return true;
            }
        }
        return false;
    }

    // -- internals -------------------------------------------------------

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function createPaymentForOrder(CommerceScope $scope, array $order, ?string $corePaymentId, string $sourceId, string $country): array
    {
        $sourceId = trim($sourceId);
        if ($sourceId === '' || strlen($sourceId) > 255) {
            throw new \InvalidArgumentException('source_id is required');
        }
        $orderId = $this->stringValue($order['id'] ?? '');
        $amount = $this->intValue($order['grand_total_minor'] ?? 0);
        $currency = strtoupper($this->stringValue($order['currency'] ?? 'USD'));
        $check = $this->eligibility($scope, $amount, $currency, $country);
        if (($check['eligible'] ?? false) !== true) {
            throw new \InvalidArgumentException('Square not eligible: ' . implode(',', $this->stringList($check['reasons'] ?? [])));
        }
        // Replay safety: an already-paid/authorized order returns the
        // existing payment instead of charging a second source token.
        $existing = $this->firstRow(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE order_id = ? '
            . "AND state IN ('authorized', 'captured', 'partially_refunded', 'refunded') ORDER BY created_at DESC LIMIT 1",
            [$orderId]
        );
        if ($existing !== null) {
            return $this->presentPayment($existing);
        }
        if (!in_array($this->stringValue($order['state'] ?? ''), ['pending', 'awaiting_payment'], true)) {
            throw new \InvalidArgumentException('Order is not awaiting payment');
        }
        $settingsRow = $this->findSettings($scope);
        $settings = $this->presentSettings($scope, $settingsRow);
        $mode = $this->stringValue($settings['mode'] ?? 'sandbox');
        $autocomplete = $this->stringValue($settings['capture_mode'] ?? 'automatic') !== 'manual';
        // Square idempotency keys are capped at 45 chars; the source token
        // is single-use, so binding the key to it makes retries of the
        // same attempt safe while a fresh card gets a fresh key.
        $idempotencyKey = 'sq-' . substr(hash('sha256', $orderId . '|' . $amount . '|' . $currency . '|' . $sourceId), 0, 40);
        $byKey = $this->firstRow(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE idempotency_key = ? LIMIT 1',
            [$idempotencyKey]
        );
        if ($byKey !== null && $this->stringValue($byKey['provider_ref'] ?? '') !== '') {
            return $this->presentPayment($byKey);
        }
        $paymentId = $corePaymentId !== null && $corePaymentId !== ''
            ? $corePaymentId
            : $this->ensurePayment($order, $amount, $currency);
        $result = $this->callTransport('create_payment', [
            'source_id' => $sourceId,
            'idempotency_key' => $idempotencyKey,
            'amount_money' => ['amount' => $amount, 'currency' => $currency],
            'autocomplete' => $autocomplete,
            'location_id' => $this->decrypt($this->stringValue($settingsRow['location_id_enc'] ?? '')),
            'reference_id' => $orderId,
            'note' => 'SiroCommerce order ' . $this->stringValue($order['number'] ?? $orderId),
        ], $this->credentials($settingsRow), $mode);
        $providerRef = $this->firstString($result, ['provider_ref', 'id']);
        $state = self::mapState($this->firstString($result, ['status', 'state'])) ?? 'pending';
        if ($providerRef === '') {
            throw new \RuntimeException('Square did not return a payment reference');
        }
        $now = date('Y-m-d H:i:s');
        $captured = $state === 'captured' ? $amount : 0;
        if ($byKey !== null) {
            $id = $this->stringValue($byKey['id'] ?? Ids::new());
            $stmt = Database::connection()->prepare(
                'UPDATE ext_square_payments SET payment_id = ?, provider_ref = ?, state = ?, '
                . 'captured_amount_minor = ?, country = ?, mode = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$paymentId, $providerRef, $state, $captured, strtoupper(trim($country)), $mode, $now, $id]);
            }
        } else {
            // Reuse a pending intent row for this order when one exists so
            // authorize-then-pay stays a single record.
            $intent = $this->firstRow(
                'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE order_id = ? AND state = ? '
                . 'ORDER BY created_at DESC LIMIT 1',
                [$orderId, 'pending']
            );
            if ($intent !== null) {
                $id = $this->stringValue($intent['id'] ?? Ids::new());
                $stmt = Database::connection()->prepare(
                    'UPDATE ext_square_payments SET payment_id = ?, provider_ref = ?, state = ?, '
                    . 'captured_amount_minor = ?, country = ?, mode = ?, idempotency_key = ?, updated_at = ? WHERE id = ?'
                );
                if ($stmt instanceof \PDOStatement) {
                    $stmt->execute([$paymentId, $providerRef, $state, $captured, strtoupper(trim($country)), $mode, $idempotencyKey, $now, $id]);
                }
            } else {
                $id = Ids::new();
                Database::table('ext_square_payments')->insert([
                    'id' => $id,
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'order_id' => $orderId,
                    'payment_id' => $paymentId,
                    'provider_ref' => $providerRef,
                    'refund_ref' => null,
                    'state' => $state,
                    'amount_minor' => $amount,
                    'captured_amount_minor' => $captured,
                    'refunded_amount_minor' => 0,
                    'currency' => $currency,
                    'country' => strtoupper(trim($country)),
                    'mode' => $mode,
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
        $saved = $this->firstRow('SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE id = ? LIMIT 1', [$id]);
        if ($saved === null) {
            throw new \RuntimeException('Square payment could not be saved');
        }
        // The row was inserted in its final state; apply from 'pending'
        // so first-capture side effects (order paid, event) still fire.
        $applyFrom = $saved;
        $applyFrom['state'] = 'pending';
        $this->applyState($applyFrom, $state);
        $fresh = $this->firstRow('SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE id = ? LIMIT 1', [$id]) ?? $saved;
        return $this->presentPayment($fresh);
    }

    /** @return array<string, mixed> */
    private function recordIntent(CommerceScope $scope, string $orderId, string $paymentId, int $amountMinor, string $currency, string $country): array
    {
        $existing = $this->firstRow(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE order_id = ? ORDER BY created_at DESC LIMIT 1',
            [$orderId]
        );
        if ($existing !== null) {
            return $this->presentPayment($existing);
        }
        $settings = $this->presentSettings($scope, $this->findSettings($scope));
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        Database::table('ext_square_payments')->insert([
            'id' => $id,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'order_id' => $orderId,
            'payment_id' => $paymentId !== '' ? $paymentId : null,
            'provider_ref' => null,
            'refund_ref' => null,
            'state' => 'pending',
            'amount_minor' => $amountMinor,
            'captured_amount_minor' => 0,
            'refunded_amount_minor' => 0,
            'currency' => $currency,
            'country' => strtoupper(trim($country)),
            'mode' => $this->stringValue($settings['mode'] ?? 'sandbox'),
            'idempotency_key' => 'sq-intent-' . substr(hash('sha256', $orderId . '|' . $amountMinor . '|' . $currency), 0, 32),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $saved = $this->firstRow('SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE id = ? LIMIT 1', [$id]);
        if ($saved === null) {
            throw new \RuntimeException('Square payment intent could not be saved');
        }
        return $this->presentPayment($saved);
    }

    /** @return array<string, mixed> */
    private function paymentActionByCoreId(string $paymentId, string $action, int $amountMinor = 0): array
    {
        $row = $this->firstRow(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE payment_id = ? ORDER BY created_at DESC LIMIT 1',
            [$paymentId]
        );
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Square payment was not found for this payment'];
        }
        return $this->paymentAction($row, $action, $amountMinor);
    }

    /**
     * Capture (Square complete), void (Square cancel) and refund with
     * state guards. Already-in-target-state calls are idempotent no-ops.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function paymentAction(array $row, string $action, int $amountMinor = 0): array
    {
        $state = $this->stringValue($row['state'] ?? 'pending');
        $providerRef = $this->stringValue($row['provider_ref'] ?? '');
        $amount = $this->intValue($row['amount_minor'] ?? 0);
        $captured = $this->intValue($row['captured_amount_minor'] ?? 0);
        $refunded = $this->intValue($row['refunded_amount_minor'] ?? 0);
        $fail = static fn (string $error): array => ['state' => 'failed', 'provider' => self::GATEWAY, 'provider_ref' => $providerRef, 'error' => $error];

        if ($providerRef === '') {
            return $fail('Square payment has not been created yet');
        }
        if ($action === 'capture' && $state === 'captured') {
            return $this->actionResult($row, 'captured', $amount);
        }
        if ($action === 'void' && $state === 'cancelled') {
            return $this->actionResult($row, 'cancelled', $amount);
        }
        if ($action === 'refund' && $state === 'refunded') {
            return $this->actionResult($row, 'refunded', $refunded);
        }
        if ($action === 'capture' && $state !== 'authorized') {
            return $fail('Only an authorized Square payment can be captured');
        }
        if ($action === 'void' && !in_array($state, ['authorized', 'pending'], true)) {
            return $fail('Only an authorized Square payment can be voided; refund a captured payment instead');
        }
        $refundAmount = 0;
        if ($action === 'refund') {
            if (!in_array($state, ['captured', 'partially_refunded'], true) || $captured <= 0) {
                return $fail('Only a captured Square payment can be refunded');
            }
            $refundAmount = $amountMinor > 0 ? $amountMinor : $captured - $refunded;
            if ($refundAmount <= 0 || $refundAmount > $captured - $refunded) {
                return $fail('Refund amount exceeds the captured balance');
            }
        }

        $scope = $this->scopeFromPayment($row);
        $settingsRow = $this->findSettings($scope);
        $payload = [
            'provider_ref' => $providerRef,
            'payment_id' => $providerRef,
            'idempotency_key' => 'sq-' . $action . '-' . substr(hash('sha256', $providerRef . '|' . $refundAmount . '|' . $refunded), 0, 32),
            'amount_money' => ['amount' => $refundAmount, 'currency' => $this->stringValue($row['currency'] ?? 'USD')],
            'reason' => 'SiroCommerce ' . $action,
        ];
        try {
            $result = $this->callTransport($action, $payload, $this->credentials($settingsRow), $this->stringValue($row['mode'] ?? 'sandbox'));
        } catch (\Throwable $exception) {
            return $fail($exception->getMessage());
        }
        $resultState = self::mapState($this->firstString($result, ['status', 'state']));
        if ($action === 'capture') {
            $newState = $resultState ?? 'captured';
            $this->applyState($row, $newState, $amount, $refunded);
            return $this->actionResult($row, $newState, $amount);
        }
        if ($action === 'void') {
            $newState = $resultState ?? 'cancelled';
            $this->applyState($row, $newState, $captured, $refunded);
            return $this->actionResult($row, $newState, $amount);
        }
        // Refund: Square refund status PENDING/COMPLETED both mean the
        // refund was accepted; track the money locally either way.
        $newRefunded = $refunded + $refundAmount;
        $newState = $newRefunded >= $captured ? 'refunded' : 'partially_refunded';
        $refundRef = $this->firstString($result, ['refund_ref', 'id']);
        $this->applyState($row, $newState, $captured, $newRefunded, $refundRef !== '' ? $refundRef : null);
        return $this->actionResult($row, $newState, $refundAmount);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function actionResult(array $row, string $state, int $amountMinor): array
    {
        return [
            'state' => $state,
            'provider' => self::GATEWAY,
            'provider_ref' => $this->stringValue($row['provider_ref'] ?? ''),
            'amount_minor' => $amountMinor,
            'currency' => $this->stringValue($row['currency'] ?? 'USD'),
        ];
    }

    /**
     * Persist a state transition on the extension row + core payment row,
     * mark the order paid on first capture and emit payment.captured once.
     *
     * @param array<string, mixed> $row
     */
    private function applyState(array $row, string $state, ?int $captured = null, ?int $refunded = null, ?string $refundRef = null): void
    {
        $previous = $this->stringValue($row['state'] ?? '');
        $amount = $this->intValue($row['amount_minor'] ?? 0);
        $captured ??= $state === 'captured' ? $amount : $this->intValue($row['captured_amount_minor'] ?? 0);
        $refunded ??= $state === 'refunded' ? $captured : $this->intValue($row['refunded_amount_minor'] ?? 0);
        $now = date('Y-m-d H:i:s');
        if ($refundRef !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_square_payments SET state = ?, captured_amount_minor = ?, refunded_amount_minor = ?, refund_ref = ?, updated_at = ? WHERE id = ?'
            );
            $params = [$state, $captured, $refunded, $refundRef, $now, $this->stringValue($row['id'] ?? '')];
        } else {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_square_payments SET state = ?, captured_amount_minor = ?, refunded_amount_minor = ?, updated_at = ? WHERE id = ?'
            );
            $params = [$state, $captured, $refunded, $now, $this->stringValue($row['id'] ?? '')];
        }
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute($params);
        }
        $paymentId = $this->stringValue($row['payment_id'] ?? '');
        $orderId = $this->stringValue($row['order_id'] ?? '');
        if ($paymentId !== '') {
            Database::table('payments')->where('id', $paymentId)->update([
                'state' => $state,
                'provider_ref' => $this->stringValue($row['provider_ref'] ?? ''),
                'captured_amount_minor' => $captured,
                'refunded_amount_minor' => $refunded,
            ]);
        }
        if ($orderId !== '' && $state === 'captured' && $previous !== 'captured') {
            try {
                $manager = Container::getInstance()->make(OrderManager::class);
                if ($manager instanceof OrderManager) {
                    $manager->transition($orderId, 'paid', self::GATEWAY, 'Square payment captured');
                }
            } catch (\Throwable) {
                // Order may already be paid/advanced; payment state is recorded.
            }
            Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $paymentId]);
        }
    }

    /**
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    private function webhookResult(array $payment, string $state, bool $duplicate): array
    {
        return [
            'provider' => self::GATEWAY,
            'gateway' => self::GATEWAY,
            'order_id' => $this->stringValue($payment['order_id'] ?? ''),
            'payment_id' => $this->stringValue($payment['payment_id'] ?? ''),
            'provider_ref' => $this->stringValue($payment['provider_ref'] ?? ''),
            'state' => $state,
            'duplicate' => $duplicate,
        ];
    }

    /**
     * Extract [payment_ref, status, is_refund] from a Square event
     * envelope (also accepts a flat {provider_ref, status} test shape).
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string, 2: bool}
     */
    private function webhookObject(array $data): array
    {
        $object = is_array($data['data'] ?? null) && is_array($data['data']['object'] ?? null)
            ? $this->cleanRow($data['data']['object'])
            : [];
        foreach (['payment', 'refund'] as $kind) {
            if (is_array($object[$kind] ?? null)) {
                $entity = $this->cleanRow($object[$kind]);
                $ref = $kind === 'refund'
                    ? $this->firstString($entity, ['payment_id', 'provider_ref'])
                    : $this->firstString($entity, ['id', 'provider_ref']);
                return [$ref, $this->stringValue($entity['status'] ?? ''), $kind === 'refund'];
            }
        }
        return [
            $this->firstString($data, ['provider_ref', 'payment_id', 'id']),
            $this->firstString($data, ['status', 'state']),
            str_contains($this->stringValue($data['type'] ?? ''), 'refund'),
        ];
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
        if ($mode !== 'production') {
            return self::fakeTransport($action, $payload);
        }
        return $this->liveTransport($action, $payload, $credentials);
    }

    /**
     * Deterministic sandbox transport: same input, same ref, no network.
     * A source_id containing "declined" or "fail" simulates a declined
     * card; autocomplete=false simulates an APPROVED (authorized) payment.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function fakeTransport(string $action, array $payload): array
    {
        $self = new self();
        $seed = $action . '|' . $self->stringValue($payload['idempotency_key'] ?? '')
            . '|' . $self->stringValue($payload['reference_id'] ?? '');
        $ref = $self->stringValue($payload['provider_ref'] ?? '');
        if ($action === 'create_payment') {
            $source = strtolower($self->stringValue($payload['source_id'] ?? ''));
            $status = str_contains($source, 'declined') || str_contains($source, 'fail')
                ? 'FAILED'
                : (($payload['autocomplete'] ?? true) === false ? 'APPROVED' : 'COMPLETED');
            return [
                'id' => 'sq_fake_' . substr(hash('sha256', $seed), 0, 24),
                'status' => $status,
                'mode' => 'sandbox',
                'fake' => true,
            ];
        }
        if ($action === 'refund') {
            return [
                'id' => 'sq_fake_refund_' . substr(hash('sha256', $seed), 0, 20),
                'refund_ref' => 'sq_fake_refund_' . substr(hash('sha256', $seed), 0, 20),
                'status' => 'COMPLETED',
                'mode' => 'sandbox',
                'fake' => true,
            ];
        }
        return [
            'id' => $ref,
            'status' => $action === 'capture' ? 'COMPLETED' : 'CANCELED',
            'mode' => 'sandbox',
            'fake' => true,
        ];
    }

    /**
     * Production Square Payments API adapter (NOT live-verified):
     * POST /v2/payments, /v2/payments/{id}/complete,
     * /v2/payments/{id}/cancel, POST /v2/refunds with Bearer access token
     * and a pinned Square-Version header.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function liveTransport(string $action, array $payload, array $credentials): array
    {
        $accessToken = $credentials['access_token'] ?? '';
        if ($accessToken === '') {
            throw new \RuntimeException('Square access token is not configured');
        }
        $base = rtrim(trim((string) Env::get('SQUARE_API_BASE_URL', self::PRODUCTION_BASE)), '/');
        $providerRef = rawurlencode($this->stringValue($payload['provider_ref'] ?? ''));
        [$path, $body] = match ($action) {
            'create_payment' => ['/v2/payments', [
                'source_id' => $this->stringValue($payload['source_id'] ?? ''),
                'idempotency_key' => $this->stringValue($payload['idempotency_key'] ?? ''),
                'amount_money' => is_array($payload['amount_money'] ?? null) ? $payload['amount_money'] : [],
                'autocomplete' => ($payload['autocomplete'] ?? true) !== false,
                'location_id' => $this->stringValue($payload['location_id'] ?? ''),
                'reference_id' => $this->stringValue($payload['reference_id'] ?? ''),
                'note' => $this->stringValue($payload['note'] ?? ''),
            ]],
            'capture' => ['/v2/payments/' . $providerRef . '/complete', []],
            'void' => ['/v2/payments/' . $providerRef . '/cancel', []],
            'refund' => ['/v2/refunds', [
                'idempotency_key' => $this->stringValue($payload['idempotency_key'] ?? ''),
                'payment_id' => $this->stringValue($payload['payment_id'] ?? ''),
                'amount_money' => is_array($payload['amount_money'] ?? null) ? $payload['amount_money'] : [],
                'reason' => $this->stringValue($payload['reason'] ?? ''),
            ]],
            default => throw new \RuntimeException('Unsupported Square action: ' . $action),
        };
        Http::timeout(max(1, (int) Env::get('PAYMENT_HTTP_TIMEOUT', '15')));
        $headers = [
            'Authorization' => 'Bearer ' . $accessToken,
            'Content-Type' => 'application/json',
            'Square-Version' => trim((string) Env::get('SQUARE_API_VERSION', self::DEFAULT_API_VERSION)),
        ];
        try {
            $response = Http::post($base . $path, $body, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('Square request failed');
        }
        $decoded = json_decode((string) $response->body(), true);
        $decoded = is_array($decoded) ? $this->cleanRow($decoded) : [];
        if ($response->status() >= 400) {
            throw new \RuntimeException('Square request failed: ' . $this->squareError($decoded));
        }
        foreach (['payment', 'refund'] as $kind) {
            if (is_array($decoded[$kind] ?? null)) {
                $entity = $this->cleanRow($decoded[$kind]);
                return [
                    'id' => $this->stringValue($entity['id'] ?? ''),
                    'provider_ref' => $kind === 'payment' ? $this->stringValue($entity['id'] ?? '') : '',
                    'refund_ref' => $kind === 'refund' ? $this->stringValue($entity['id'] ?? '') : '',
                    'status' => $this->stringValue($entity['status'] ?? ''),
                ];
            }
        }
        throw new \RuntimeException('Square returned an invalid response');
    }

    /** @param array<string, mixed> $decoded */
    private function squareError(array $decoded): string
    {
        $errors = $decoded['errors'] ?? null;
        if (is_array($errors) && is_array($errors[0] ?? null)) {
            $first = $this->cleanRow($errors[0]);
            $code = $this->stringValue($first['code'] ?? '');
            $detail = $this->stringValue($first['detail'] ?? '');
            $message = trim($code . ' ' . $detail);
            if ($message !== '') {
                return substr($message, 0, 200);
            }
        }
        return 'provider error';
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, string>
     */
    private function credentials(?array $row): array
    {
        if ($row === null) {
            return ['access_token' => '', 'application_id' => '', 'location_id' => ''];
        }
        return [
            'access_token' => $this->decrypt($this->stringValue($row['access_token_enc'] ?? '')),
            'application_id' => $this->decrypt($this->stringValue($row['application_id_enc'] ?? '')),
            'location_id' => $this->decrypt($this->stringValue($row['location_id_enc'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $headers
     * @param array<string, mixed>|null $settingsRow
     */
    private function signatureMatches(string $rawBody, array $headers, ?array $settingsRow): bool
    {
        if ($settingsRow === null) {
            return false;
        }
        $key = $this->decrypt($this->stringValue($settingsRow['webhook_signature_key_enc'] ?? ''));
        if ($key === '') {
            return false;
        }
        $given = '';
        foreach ($headers as $name => $value) {
            if (is_string($value) && strtolower((string) $name) === 'x-square-hmacsha256-signature') {
                $given = trim($value);
                break;
            }
        }
        if ($given === '') {
            return false;
        }
        $notificationUrl = $this->stringValue($settingsRow['webhook_notification_url'] ?? '');
        if ($notificationUrl === '') {
            $notificationUrl = trim((string) Env::get('SQUARE_WEBHOOK_NOTIFICATION_URL', ''));
        }
        $expected = base64_encode(hash_hmac('sha256', $notificationUrl . $rawBody, $key, true));
        return hash_equals($expected, $given);
    }

    /** @return list<array<string, mixed>> */
    private function allSettingsRows(): array
    {
        $stmt = Database::connection()->query(
            'SELECT ' . self::SETTINGS_COLUMNS . " FROM ext_square_settings WHERE webhook_signature_key_enc IS NOT NULL AND webhook_signature_key_enc <> ''"
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $this->cleanRow($row);
            }
        }
        return $rows;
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
        if (!in_array($this->stringValue($order['state'] ?? ''), ['pending', 'awaiting_payment', 'paid'], true)) {
            throw new \InvalidArgumentException('Order is not awaiting payment');
        }
        // 'paid' passes here so a replay returns the existing Square
        // payment; createPaymentForOrder refuses a fresh charge then.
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
            'idempotency_key' => 'sq-pay-' . substr(hash('sha256', $orderId . '|' . $amountMinor), 0, 32),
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

    /** @param array<string, mixed> $payment */
    private function scopeFromPayment(array $payment): CommerceScope
    {
        return new CommerceScope(
            $this->stringValue($payment['store_id'] ?? 'default'),
            $this->stringValue($payment['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($payment['currency'] ?? 'USD')
        );
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_square_settings WHERE store_id = ? AND channel_id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId]
        );
    }

    /** @return array<string, mixed>|null */
    private function paymentByRef(string $providerRef): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::PAYMENT_COLUMNS . ' FROM ext_square_payments WHERE provider_ref = ? LIMIT 1',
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
        $credential = function (string $column) use ($row): array {
            $set = $row !== null && $this->stringValue($row[$column] ?? '') !== '';
            return [$set, $set ? $this->mask($this->decrypt($this->stringValue($row[$column] ?? ''))) : ''];
        };
        [$accessSet, $accessMasked] = $credential('access_token_enc');
        [$appSet, $appMasked] = $credential('application_id_enc');
        [$locationSet, $locationMasked] = $credential('location_id_enc');
        [$webhookSet, $webhookMasked] = $credential('webhook_signature_key_enc');
        $defaultCountries = array_keys(self::COUNTRY_CURRENCY);
        $defaultCurrencies = array_values(array_unique(array_values(self::COUNTRY_CURRENCY)));
        return [
            'gateway' => self::GATEWAY,
            'label' => 'Square',
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => $row !== null && $this->boolValue($row['enabled'] ?? null),
            'mode' => $mode,
            'capture_mode' => $row === null ? 'automatic' : $this->stringValue($row['capture_mode'] ?? 'automatic'),
            'configured' => $mode !== 'production' || ($accessSet && $appSet && $locationSet),
            'access_token' => $accessMasked,
            'access_token_configured' => $accessSet,
            'application_id' => $appMasked,
            'application_id_configured' => $appSet,
            'location_id' => $locationMasked,
            'location_id_configured' => $locationSet,
            'webhook_signature_key' => $webhookMasked,
            'webhook_signature_key_configured' => $webhookSet,
            'webhook_notification_url' => $row === null ? '' : $this->stringValue($row['webhook_notification_url'] ?? ''),
            'min_amount_minor' => $row === null ? 0 : $this->intValue($row['min_amount_minor'] ?? 0),
            'max_amount_minor' => $row === null ? 0 : $this->intValue($row['max_amount_minor'] ?? 0),
            'countries' => $row === null ? $defaultCountries : $this->decodeCodes($row['countries_json'] ?? null, $defaultCountries),
            'currencies' => $row === null ? $defaultCurrencies : $this->decodeCodes($row['currencies_json'] ?? null, $defaultCurrencies),
            'show_on_checkout' => $row === null || $this->boolValue($row['show_on_checkout'] ?? null),
            'created_at' => $row !== null && is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => $row !== null && is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentPayment(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'gateway' => self::GATEWAY,
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'provider_ref' => $this->stringValue($row['provider_ref'] ?? ''),
            'refund_ref' => $this->stringValue($row['refund_ref'] ?? ''),
            'state' => $this->stringValue($row['state'] ?? 'pending'),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? 0),
            'captured_amount_minor' => $this->intValue($row['captured_amount_minor'] ?? 0),
            'refunded_amount_minor' => $this->intValue($row['refunded_amount_minor'] ?? 0),
            'currency' => $this->stringValue($row['currency'] ?? 'USD'),
            'country' => $this->stringValue($row['country'] ?? ''),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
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
            throw new \InvalidArgumentException('APP_KEY must be configured before saving Square credentials', 0, $exception);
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
        if ($mode === 'live') {
            $mode = 'production';
        }
        if (!in_array($mode, ['sandbox', 'production'], true)) {
            throw new \InvalidArgumentException('mode must be sandbox or production');
        }
        return $mode;
    }

    private function normalizeCaptureMode(mixed $value): string
    {
        $mode = strtolower(trim($this->stringValue($value)));
        if (!in_array($mode, ['automatic', 'manual'], true)) {
            throw new \InvalidArgumentException('capture_mode must be automatic or manual');
        }
        return $mode;
    }

    private function normalizeNotificationUrl(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('webhook_notification_url must be a string');
        }
        $url = trim($value);
        if ($url === '') {
            return '';
        }
        if (strlen($url) > 512 || preg_match('#^https://[^\s]+$#', $url) !== 1) {
            throw new \InvalidArgumentException('webhook_notification_url must be an https URL');
        }
        return $url;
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
