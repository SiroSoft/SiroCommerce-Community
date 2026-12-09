<?php

declare(strict_types=1);

namespace App\Extensions\Siro\RazorpayPayments;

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
 * Razorpay Payments per store/channel.
 *
 * Order creation (Razorpay Orders API), Checkout.js contract, checkout
 * signature verification (HMAC-SHA256 of "razorpay_order_id|razorpay_payment_id"
 * keyed by the key secret), signed webhooks (X-Razorpay-Signature, HMAC-SHA256
 * of the raw body keyed by the webhook secret) with event idempotency, plus
 * capture/refund. Credentials (key id, key secret, webhook secret) are
 * encrypted at rest with the core Encrypter (APP_KEY) and only ever returned
 * masked to admin; the key id alone is public by design and is exposed in
 * the checkout contract (Checkout.js needs it).
 *
 * Test mode runs a deterministic fake transport (no network, stable
 * `order_fake_*` / `pay_fake_*` / `rfnd_fake_*` refs) so the whole flow is
 * testable without Razorpay keys. Live mode posts the documented Razorpay
 * API contract to https://api.razorpay.com/v1 with HTTP Basic
 * key_id:key_secret and has NOT been live-verified against a real merchant
 * account (see README).
 */
final class RazorpayService
{
    public const GATEWAY = 'razorpay';

    /** Key id returned by the fake test transport when none is configured. */
    public const FAKE_KEY_ID = 'rzp_test_sirofake';

    /**
     * Default currency allowlist (merchant-editable). Zero-decimal and
     * three-decimal currencies are deliberately excluded: amounts are passed
     * to Razorpay in minor units as-is, so those currencies need a merchant
     * review before being added.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = [
        'INR', 'USD', 'EUR', 'GBP', 'AED', 'SGD', 'AUD', 'CAD', 'MYR', 'SAR',
        'QAR', 'THB', 'HKD', 'NZD', 'CHF', 'SEK', 'NOK', 'DKK', 'ZAR', 'BRL',
        'MXN', 'PHP',
    ];

    /** Razorpay webhook event => internal payment state. */
    private const EVENT_MAP = [
        'payment.authorized' => 'authorized',
        'payment.captured' => 'captured',
        'payment.failed' => 'failed',
        'order.paid' => 'captured',
        'refund.processed' => 'refund_processed',
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, mode, key_id_enc, key_secret_enc, '
        . 'webhook_secret_enc, currencies_json, min_amount_minor, max_amount_minor, auto_capture, '
        . 'show_on_checkout, created_at, updated_at';

    private const ORDER_COLUMNS = 'id, store_id, channel_id, order_id, payment_id, razorpay_order_id, '
        . 'razorpay_payment_id, state, amount_minor, captured_amount_minor, refunded_amount_minor, '
        . 'currency, mode, receipt, idempotency_key, created_at, updated_at';

    /** @var null|\Closure(string, array<string, mixed>, array<string, string>, string): array<string, mixed> */
    private readonly ?\Closure $transport;

    /**
     * @param null|callable(string, array<string, mixed>, array<string, string>, string): array<string, mixed> $transport
     *        Injectable provider transport for tests; null uses the test fake
     *        or the live Razorpay API depending on the configured mode.
     */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    /** Internal state for a Razorpay webhook event, null when unmapped. */
    public static function mapEvent(string $event): ?string
    {
        return self::EVENT_MAP[strtolower(trim($event))] ?? null;
    }

    /** Checkout signature Razorpay returns to the handler: HMAC-SHA256(order|payment). */
    public static function checkoutSignature(string $razorpayOrderId, string $razorpayPaymentId, string $keySecret): string
    {
        return hash_hmac('sha256', $razorpayOrderId . '|' . $razorpayPaymentId, $keySecret);
    }

    /**
     * Admin settings (defaults merged), credentials masked.
     *
     * @return array<string, mixed>
     */
    public function settings(CommerceScope $scope): array
    {
        return $this->presentSettings($scope, $this->findSettings($scope));
    }

    /**
     * Idempotent upsert of the scope settings row. Omitted fields keep their
     * current value; an empty credential string clears it; a masked value
     * (containing •) keeps the stored secret so admin round-trips are safe.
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
            : $this->stringValue($present['mode'] ?? 'test');
        $min = array_key_exists('min_amount_minor', $data)
            ? $this->normalizeAmount($data['min_amount_minor'], 'min_amount_minor')
            : $this->intValue($present['min_amount_minor'] ?? 0);
        $max = array_key_exists('max_amount_minor', $data)
            ? $this->normalizeAmount($data['max_amount_minor'], 'max_amount_minor')
            : $this->intValue($present['max_amount_minor'] ?? 0);
        if ($max > 0 && $min > $max) {
            throw new \InvalidArgumentException('min_amount_minor must not exceed max_amount_minor');
        }

        $keyIdEnc = $this->credentialField($data, 'key_id', $current, 'key_id_enc');
        $keyId = $keyIdEnc === null ? '' : $this->decrypt($keyIdEnc);
        if ($keyId !== '') {
            $this->validateKeyId($keyId, $mode);
        }

        $row = [
            'enabled' => $this->boolField($data, 'enabled', ($present['enabled'] ?? false) === true) ? 1 : 0,
            'mode' => $mode,
            'key_id_enc' => $keyIdEnc,
            'key_secret_enc' => $this->credentialField($data, 'key_secret', $current, 'key_secret_enc'),
            'webhook_secret_enc' => $this->credentialField($data, 'webhook_secret', $current, 'webhook_secret_enc'),
            'currencies_json' => json_encode(
                array_key_exists('currencies', $data)
                    ? $this->normalizeCodes($data['currencies'], 'currencies', 3)
                    : $this->stringList($present['currencies'] ?? []),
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
                'UPDATE ext_razorpay_settings SET enabled = ?, mode = ?, key_id_enc = ?, key_secret_enc = ?, '
                . 'webhook_secret_enc = ?, currencies_json = ?, min_amount_minor = ?, max_amount_minor = ?, '
                . 'auto_capture = ?, show_on_checkout = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Razorpay settings could not be saved');
            }
            $stmt->execute([
                $row['enabled'], $row['mode'], $row['key_id_enc'], $row['key_secret_enc'],
                $row['webhook_secret_enc'], $row['currencies_json'], $row['min_amount_minor'],
                $row['max_amount_minor'], $row['auto_capture'], $row['show_on_checkout'], $row['updated_at'],
                $scope->storeId, $scope->channelId, $this->stringValue($current['id'] ?? ''),
            ]);
        } else {
            try {
                Database::table('ext_razorpay_settings')->insert($row + [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $row['updated_at'],
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Razorpay settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload. The key id is public by design (Checkout.js
     * needs it) and is only exposed while enabled; secrets never leave.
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
            'label' => 'Razorpay',
            'enabled' => $enabled,
            'mode' => $settings['mode'],
            'configured' => $settings['configured'],
            'key_id' => $enabled ? $this->publicKeyId($row, $this->stringValue($settings['mode'] ?? 'test')) : '',
            'currencies' => $settings['currencies'],
            'min_amount_minor' => $settings['min_amount_minor'],
            'max_amount_minor' => $settings['max_amount_minor'],
            'auto_capture' => $settings['auto_capture'],
            'show_on_checkout' => $settings['show_on_checkout'],
        ];
    }

    /**
     * Eligibility for an amount/currency. Razorpay's own floor is 100 minor
     * units for INR (₹1); the effective minimum is the higher of the
     * configured minimum and that floor.
     *
     * @return array{amount_minor: int, currency: string, eligible: bool, reasons: list<string>, mode: string, min_amount_minor: int, max_amount_minor: int}
     */
    public function eligibility(CommerceScope $scope, int $amountMinor, string $currency): array
    {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('amount_minor must be a positive integer');
        }
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency must be a 3-letter ISO code');
        }
        $settings = $this->presentSettings($scope, $this->findSettings($scope));
        $effectiveMin = max(
            $this->intValue($settings['min_amount_minor'] ?? 0),
            $currency === 'INR' ? 100 : 1
        );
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
        if ($amountMinor < $effectiveMin) {
            $reasons[] = 'below_minimum';
        }
        if ($max > 0 && $amountMinor > $max) {
            $reasons[] = 'above_maximum';
        }
        return [
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'mode' => $this->stringValue($settings['mode'] ?? 'test'),
            'min_amount_minor' => $effectiveMin,
            'max_amount_minor' => $max,
        ];
    }

    /**
     * Guest-safe Razorpay order creation: order number + email must match
     * inside the scope; amount/currency come from the order. Returns the
     * Checkout.js contract (key_id, amount, currency, order_id).
     *
     * @return array<string, mixed>
     */
    public function createOrder(CommerceScope $scope, string $orderNumber, string $email): array
    {
        $order = $this->verifiedOrder($scope, $orderNumber, $email);
        $amount = $this->intValue($order['grand_total_minor'] ?? 0);
        $currency = strtoupper($this->stringValue($order['currency'] ?? 'INR'));
        $this->assertEligible($scope, $amount, $currency);
        $paymentId = $this->ensurePayment($order, $amount, $currency);
        $receipt = $this->stringValue($order['number'] ?? '');
        return $this->openOrder(
            $scope,
            $this->stringValue($order['id'] ?? ''),
            $paymentId,
            $amount,
            $currency,
            $receipt !== '' ? $receipt : $this->stringValue($order['id'] ?? '')
        );
    }

    /**
     * Core checkout authorize path (payment_provider=razorpay). Scope is
     * resolved from the order row; the return carries the Checkout.js
     * contract for the storefront to open Razorpay Checkout.
     *
     * @return array<string, mixed>
     */
    public function authorize(string $orderId, string $paymentId, int $amountMinor, string $currency): array
    {
        $order = $this->orderById($orderId);
        if ($order === null) {
            throw new \RuntimeException('Razorpay requires an order');
        }
        $scope = $this->scopeFromOrder($order);
        $currency = strtoupper($currency);
        $this->assertEligible($scope, $amountMinor, $currency);
        $receipt = $this->stringValue($order['number'] ?? '');
        $created = $this->openOrder(
            $scope,
            $orderId,
            $paymentId,
            $amountMinor,
            $currency,
            $receipt !== '' ? $receipt : $orderId
        );
        return [
            'state' => 'requires_action',
            'provider' => self::GATEWAY,
            'provider_ref' => $created['razorpay_order_id'],
            'razorpay_order_id' => $created['razorpay_order_id'],
            'key_id' => $created['key_id'],
            'checkout' => $created['checkout'],
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ];
    }

    /**
     * Verify the Checkout.js handler response. The signature is the proof of
     * payment; on success the payment is recorded as authorized (manual
     * capture) or captured (auto capture, matching payment_capture=1 on the
     * Razorpay order). Replays with the same payment id are idempotent.
     *
     * @return array<string, mixed>
     */
    public function verifyCheckout(string $razorpayOrderId, string $razorpayPaymentId, string $signature): array
    {
        $razorpayOrderId = trim($razorpayOrderId);
        $razorpayPaymentId = trim($razorpayPaymentId);
        $signature = strtolower(trim($signature));
        if ($razorpayOrderId === '' || $razorpayPaymentId === '' || $signature === '') {
            throw new \InvalidArgumentException('razorpay_order_id, razorpay_payment_id and razorpay_signature are required');
        }
        $row = $this->orderRowByRazorpayId($razorpayOrderId);
        if ($row === null) {
            throw new \RuntimeException('Razorpay order was not found');
        }
        $scope = $this->scopeFromRow($row);
        $secret = $this->credential($scope, 'key_secret_enc');
        if ($secret === '') {
            throw new \RuntimeException('Razorpay key secret is not configured');
        }
        $expected = self::checkoutSignature($razorpayOrderId, $razorpayPaymentId, $secret);
        if (!hash_equals($expected, $signature)) {
            throw new \RuntimeException('Invalid Razorpay checkout signature');
        }
        $existingPayment = $this->stringValue($row['razorpay_payment_id'] ?? '');
        if ($existingPayment !== '' && $existingPayment !== $razorpayPaymentId) {
            throw new \InvalidArgumentException('Razorpay order is already bound to another payment');
        }
        $state = $this->stringValue($row['state'] ?? 'pending');
        // A valid signature can be replayed forever, so verification must
        // never regress a settled payment: once authorized/captured (or
        // refunded/cancelled/failed) the same payment is a duplicate.
        if ($existingPayment === $razorpayPaymentId
            && in_array($state, ['authorized', 'captured', 'partially_refunded', 'refunded', 'cancelled', 'failed'], true)) {
            return $this->presentOrder($row) + ['verified' => true, 'duplicate' => true];
        }
        if (!in_array($state, ['pending', 'authorized'], true)) {
            throw new \InvalidArgumentException('Razorpay order is not verifiable in state ' . $state);
        }
        $settings = $this->presentSettings($scope, $this->findSettings($scope));
        $target = ($settings['auto_capture'] ?? true) === true ? 'captured' : 'authorized';
        $this->applyState($row, $target, $razorpayPaymentId);
        $fresh = $this->orderRowByRazorpayId($razorpayOrderId) ?? $row;
        return $this->presentOrder($fresh) + ['verified' => true, 'duplicate' => false];
    }

    /** @return array<string, mixed> */
    public function capture(string $paymentId): array
    {
        $row = $this->orderRowByPaymentId($paymentId);
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay order was not found for this payment'];
        }
        $state = $this->stringValue($row['state'] ?? '');
        if ($state === 'captured') {
            return $this->actionResult($row, 'captured');
        }
        $razorpayPaymentId = $this->stringValue($row['razorpay_payment_id'] ?? '');
        if ($razorpayPaymentId === '' || !in_array($state, ['pending', 'authorized'], true)) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay payment is not capturable in state ' . $state];
        }
        try {
            $result = $this->callTransport('capture', [
                'razorpay_payment_id' => $razorpayPaymentId,
                'razorpay_order_id' => $this->stringValue($row['razorpay_order_id'] ?? ''),
                'amount' => $this->intValue($row['amount_minor'] ?? 0),
                'currency' => $this->stringValue($row['currency'] ?? 'INR'),
                'idempotency_key' => 'razorpay-capture-' . $paymentId,
            ], $this->scopeFromRow($row), $this->stringValue($row['mode'] ?? 'test'));
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => $exception->getMessage()];
        }
        $status = strtolower($this->firstString($result, ['status', 'state']));
        if ($status !== '' && $status !== 'captured') {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay capture returned status ' . $status];
        }
        $this->applyState($row, 'captured', $razorpayPaymentId);
        return $this->actionResult($this->orderRowByPaymentId($paymentId) ?? $row, 'captured');
    }

    /** @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor): array
    {
        $row = $this->orderRowByPaymentId($paymentId);
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay order was not found for this payment'];
        }
        $state = $this->stringValue($row['state'] ?? '');
        $captured = $this->intValue($row['captured_amount_minor'] ?? 0);
        if ($captured <= 0) {
            $captured = $state === 'captured' || $state === 'partially_refunded'
                ? $this->intValue($row['amount_minor'] ?? 0)
                : 0;
        }
        $refunded = $this->intValue($row['refunded_amount_minor'] ?? 0);
        if ($amountMinor <= 0 || !in_array($state, ['captured', 'partially_refunded'], true)) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay payment is not refundable in state ' . $state];
        }
        if ($refunded + $amountMinor > $captured) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Refund amount exceeds the captured amount'];
        }
        $razorpayPaymentId = $this->stringValue($row['razorpay_payment_id'] ?? '');
        try {
            $result = $this->callTransport('refund', [
                'razorpay_payment_id' => $razorpayPaymentId,
                'razorpay_order_id' => $this->stringValue($row['razorpay_order_id'] ?? ''),
                'amount' => $amountMinor,
                'currency' => $this->stringValue($row['currency'] ?? 'INR'),
                'speed' => 'normal',
                'idempotency_key' => 'razorpay-refund-' . $paymentId . '-' . $refunded . '-' . $amountMinor,
            ], $this->scopeFromRow($row), $this->stringValue($row['mode'] ?? 'test'));
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => $exception->getMessage()];
        }
        $newRefunded = $refunded + $amountMinor;
        $target = $newRefunded >= $captured ? 'refunded' : 'partially_refunded';
        // Record the provider refund id so the refund.processed webhook for
        // this same refund does not count the amount a second time.
        $refundId = $this->firstString($result, ['id', 'refund_id']);
        if ($refundId !== '') {
            $this->recordRefundMarker($row, $refundId, $razorpayPaymentId, $target);
        }
        $this->applyState($row, $target, $razorpayPaymentId, $newRefunded);
        $fresh = $this->orderRowByPaymentId($paymentId) ?? $row;
        return $this->actionResult($fresh, $target) + [
            'refund_id' => $this->firstString($result, ['id', 'refund_id']),
            'refunded_amount_minor' => $newRefunded,
        ];
    }

    /** @return array<string, mixed> */
    public function cancel(string $paymentId): array
    {
        $row = $this->orderRowByPaymentId($paymentId);
        if ($row === null) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay order was not found for this payment'];
        }
        $state = $this->stringValue($row['state'] ?? '');
        if ($state === 'cancelled') {
            return $this->actionResult($row, 'cancelled');
        }
        if (!in_array($state, ['pending', 'authorized', 'failed'], true)) {
            return ['state' => 'failed', 'provider' => self::GATEWAY, 'error' => 'Razorpay payment cannot be cancelled in state ' . $state];
        }
        // Razorpay has no void for an authorized payment in this contract;
        // cancelling before capture is a local state change (the authorization
        // expires on Razorpay's side). Documented in the README.
        $this->applyState($row, 'cancelled', $this->stringValue($row['razorpay_payment_id'] ?? ''));
        return $this->actionResult($this->orderRowByPaymentId($paymentId) ?? $row, 'cancelled');
    }

    /**
     * Signed webhook. Contract: header X-Razorpay-Signature carries hex
     * HMAC-SHA256 of the raw body keyed by the webhook secret; the event id
     * comes from X-Razorpay-Event-Id when present, else a hash of the body.
     * Replays are idempotent per scope + event id. Unmapped events are
     * acknowledged (200, ignored) after signature verification so Razorpay
     * stops retrying events this plugin does not consume.
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(string $rawBody, array $headers): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Razorpay webhook payload must be JSON');
        }
        $data = $this->cleanRow($payload);
        $event = strtolower(trim($this->stringValue($data['event'] ?? '')));
        if ($event === '') {
            throw new \InvalidArgumentException('Razorpay webhook event is required');
        }
        $entity = $this->webhookEntity($data);
        $razorpayOrderId = $this->firstString($entity, ['order_id']);
        $razorpayPaymentId = $this->firstString($entity, ['payment_id']);
        if ($razorpayPaymentId === '' && str_starts_with($event, 'payment.')) {
            $razorpayPaymentId = $this->firstString($entity, ['id']);
        }
        if ($razorpayOrderId === '' && $event === 'order.paid') {
            $razorpayOrderId = $this->firstString($entity, ['id']);
        }
        $row = $razorpayOrderId !== '' ? $this->orderRowByRazorpayId($razorpayOrderId) : null;
        if ($row === null && $razorpayOrderId === '' && $razorpayPaymentId !== '') {
            $row = $this->firstRow(
                'SELECT ' . self::ORDER_COLUMNS . ' FROM ext_razorpay_orders WHERE razorpay_payment_id = ? ORDER BY created_at DESC LIMIT 1',
                [$razorpayPaymentId]
            );
        }
        if ($row === null) {
            // Unknown order (e.g. created outside this store, or a dispute for
            // a payment we never recorded): acknowledge a correctly signed
            // webhook as ignored so Razorpay stops retrying it, and reject
            // unsigned ones without revealing whether the order exists.
            if ($this->verifyWebhook($rawBody, $headers)) {
                return $this->webhookResult(
                    ['razorpay_order_id' => $razorpayOrderId, 'razorpay_payment_id' => $razorpayPaymentId],
                    $event,
                    'ignored',
                    false,
                    true
                );
            }
            throw new \RuntimeException('Invalid Razorpay webhook signature');
        }
        $scope = $this->scopeFromRow($row);
        $secret = $this->credential($scope, 'webhook_secret_enc');
        if ($secret === '' || !$this->webhookSignatureMatches($rawBody, $headers, $secret)) {
            throw new \RuntimeException('Invalid Razorpay webhook signature');
        }
        $this->assertWebhookAmount($row, $entity, $event);

        $eventId = $this->headerValue($headers, 'x-razorpay-event-id');
        if ($eventId === '') {
            $eventId = 'sha256:' . hash('sha256', $rawBody);
        }
        $mapped = self::mapEvent($event);
        $existing = $this->firstRow(
            'SELECT id, state FROM ext_razorpay_events WHERE store_id = ? AND channel_id = ? AND event_id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId, $eventId]
        );
        if ($existing !== null) {
            return $this->webhookResult($row, $event, $this->stringValue($existing['state'] ?? ''), true, $mapped === null);
        }
        $state = $mapped ?? $this->stringValue($row['state'] ?? 'pending');
        try {
            Database::table('ext_razorpay_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'event_id' => $eventId,
                'event_type' => $event,
                'razorpay_order_id' => $this->stringValue($row['razorpay_order_id'] ?? ''),
                'razorpay_payment_id' => $razorpayPaymentId !== '' ? $razorpayPaymentId : null,
                'state' => $state,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            return $this->webhookResult($row, $event, $state, true, $mapped === null);
        }
        // Webhooks can arrive out of order (Razorpay retries): a weaker or
        // older event must never regress a settled payment, and a refund
        // already recorded via the gateway must not be counted again.
        $current = $this->stringValue($row['state'] ?? 'pending');
        $ignored = $mapped === null;
        if ($mapped === 'refund_processed') {
            $refundId = $this->firstString($entity, ['id']);
            if (!in_array($current, ['captured', 'partially_refunded'], true)
                || ($refundId !== '' && $this->refundMarkerExists($row, $refundId))) {
                $state = $current;
                $ignored = true;
            } else {
                $captured = max(
                    $this->intValue($row['captured_amount_minor'] ?? 0),
                    $this->intValue($row['amount_minor'] ?? 0)
                );
                $refunded = min(
                    $captured,
                    $this->intValue($row['refunded_amount_minor'] ?? 0) + $this->intValue($entity['amount'] ?? 0)
                );
                $state = $refunded >= $captured && $captured > 0 ? 'refunded' : 'partially_refunded';
                if ($refundId !== '') {
                    $this->recordRefundMarker($row, $refundId, $razorpayPaymentId, $state);
                }
                $this->applyState($row, $state, $razorpayPaymentId, $refunded);
            }
        } elseif ($mapped !== null) {
            $allowed = match ($mapped) {
                'authorized' => ['pending'],
                'failed' => ['pending', 'authorized'],
                'captured' => ['pending', 'authorized', 'failed', 'cancelled'],
                default => [],
            };
            if (in_array($current, $allowed, true)) {
                $this->applyState($row, $mapped, $razorpayPaymentId);
            } else {
                $state = $current;
                $ignored = true;
            }
        }
        $fresh = $this->orderRowByRazorpayId($this->stringValue($row['razorpay_order_id'] ?? '')) ?? $row;
        return $this->webhookResult($fresh, $event, $state, false, $ignored);
    }

    /**
     * Gateway-contract webhook check: true when any configured webhook
     * secret validates the signature.
     *
     * @param array<string, mixed> $headers
     */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $rows = Database::connection()->query(
            "SELECT webhook_secret_enc FROM ext_razorpay_settings WHERE webhook_secret_enc IS NOT NULL AND webhook_secret_enc <> ''"
        );
        if (!$rows instanceof \PDOStatement) {
            return false;
        }
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $secret = $this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''));
            if ($secret !== '' && $this->webhookSignatureMatches($rawBody, $headers, $secret)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Recent Razorpay orders for the admin panel (scoped, newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function orders(CommerceScope $scope, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM ext_razorpay_orders WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit))
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $orders = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $orders[] = $this->presentOrder($this->cleanRow($row));
            }
        }
        return $orders;
    }

    // -- internals -------------------------------------------------------

    private function assertEligible(CommerceScope $scope, int $amountMinor, string $currency): void
    {
        $check = $this->eligibility($scope, $amountMinor, $currency);
        if ($check['eligible'] !== true) {
            throw new \RuntimeException('Razorpay not eligible: ' . implode(',', $check['reasons']));
        }
    }

    /** @return array<string, mixed> */
    private function openOrder(CommerceScope $scope, string $orderId, ?string $paymentId, int $amountMinor, string $currency, string $receipt): array
    {
        $settingsRow = $this->findSettings($scope);
        $settings = $this->presentSettings($scope, $settingsRow);
        $mode = $this->stringValue($settings['mode'] ?? 'test');
        $idempotencyKey = 'razorpay-' . $orderId . '-' . $amountMinor . '-' . $currency;
        $existing = $this->firstRow(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM ext_razorpay_orders WHERE idempotency_key = ? LIMIT 1',
            [$idempotencyKey]
        );
        if ($existing !== null && in_array($this->stringValue($existing['state'] ?? ''), ['pending', 'authorized', 'captured'], true)) {
            return $this->presentOrder($existing);
        }
        $result = $this->callTransport('create_order', [
            'amount' => $amountMinor,
            'currency' => $currency,
            'receipt' => substr($receipt, 0, 40),
            'payment_capture' => ($settings['auto_capture'] ?? true) === true ? 1 : 0,
            'notes' => ['order_id' => $orderId, 'payment_id' => $paymentId ?? ''],
            'idempotency_key' => $idempotencyKey,
        ], $scope, $mode);
        $razorpayOrderId = $this->firstString($result, ['id', 'razorpay_order_id', 'order_id']);
        if ($razorpayOrderId === '') {
            throw new \RuntimeException('Razorpay did not return an order id');
        }
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        if ($existing !== null) {
            $id = $this->stringValue($existing['id'] ?? $id);
            $stmt = Database::connection()->prepare(
                'UPDATE ext_razorpay_orders SET payment_id = ?, razorpay_order_id = ?, razorpay_payment_id = NULL, '
                . 'state = ?, captured_amount_minor = 0, refunded_amount_minor = 0, mode = ?, receipt = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$paymentId, $razorpayOrderId, 'pending', $mode, substr($receipt, 0, 64), $now, $id]);
            }
        } else {
            Database::table('ext_razorpay_orders')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'razorpay_order_id' => $razorpayOrderId,
                'razorpay_payment_id' => null,
                'state' => 'pending',
                'amount_minor' => $amountMinor,
                'captured_amount_minor' => 0,
                'refunded_amount_minor' => 0,
                'currency' => $currency,
                'mode' => $mode,
                'receipt' => substr($receipt, 0, 64),
                'idempotency_key' => $idempotencyKey,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if ($paymentId !== null && $paymentId !== '') {
            Database::table('payments')->where('id', $paymentId)->update(['provider_ref' => $razorpayOrderId]);
        }
        $saved = $this->firstRow('SELECT ' . self::ORDER_COLUMNS . ' FROM ext_razorpay_orders WHERE id = ? LIMIT 1', [$id]);
        if ($saved === null) {
            throw new \RuntimeException('Razorpay order could not be saved');
        }
        return $this->presentOrder($saved);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function applyState(array $row, string $state, string $razorpayPaymentId, ?int $refundedTotal = null): void
    {
        $previous = $this->stringValue($row['state'] ?? '');
        $amount = $this->intValue($row['amount_minor'] ?? 0);
        $captured = $this->intValue($row['captured_amount_minor'] ?? 0);
        if ($state === 'captured') {
            $captured = $amount;
        }
        $refunded = $refundedTotal ?? $this->intValue($row['refunded_amount_minor'] ?? 0);
        $paymentRef = $razorpayPaymentId !== ''
            ? $razorpayPaymentId
            : $this->stringValue($row['razorpay_payment_id'] ?? '');
        $stmt = Database::connection()->prepare(
            'UPDATE ext_razorpay_orders SET state = ?, razorpay_payment_id = ?, captured_amount_minor = ?, '
            . 'refunded_amount_minor = ?, updated_at = ? WHERE id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([
                $state,
                $paymentRef !== '' ? $paymentRef : null,
                $captured,
                $refunded,
                date('Y-m-d H:i:s'),
                $this->stringValue($row['id'] ?? ''),
            ]);
        }
        $paymentId = $this->stringValue($row['payment_id'] ?? '');
        $orderId = $this->stringValue($row['order_id'] ?? '');
        if ($paymentId !== '') {
            $update = [
                'state' => $state,
                'provider_ref' => $paymentRef !== '' ? $paymentRef : $this->stringValue($row['razorpay_order_id'] ?? ''),
            ];
            if ($state === 'captured' || $captured > 0) {
                $update['captured_amount_minor'] = $captured;
            }
            if ($refunded > 0) {
                $update['refunded_amount_minor'] = $refunded;
            }
            try {
                Database::table('payments')->where('id', $paymentId)->update($update);
            } catch (\Throwable) {
                // Older payment schemas may lack refunded_amount_minor.
                unset($update['refunded_amount_minor']);
                Database::table('payments')->where('id', $paymentId)->update($update);
            }
        }
        if ($orderId !== '' && $state === 'captured' && $previous !== 'captured') {
            try {
                $manager = Container::getInstance()->make(OrderManager::class);
                if ($manager instanceof OrderManager) {
                    $manager->transition($orderId, 'paid', self::GATEWAY, 'Razorpay payment captured');
                }
            } catch (\Throwable) {
                // Order may already be paid/advanced; payment state is recorded.
            }
            Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $paymentId]);
        }
    }

    /** @param array<string, mixed> $row */
    private function refundMarkerExists(array $row, string $refundId): bool
    {
        return $this->firstRow(
            'SELECT id FROM ext_razorpay_events WHERE store_id = ? AND channel_id = ? AND event_id = ? LIMIT 1',
            [
                $this->stringValue($row['store_id'] ?? ''),
                $this->stringValue($row['channel_id'] ?? ''),
                'refund:' . $refundId,
            ]
        ) !== null;
    }

    /** @param array<string, mixed> $row */
    private function recordRefundMarker(array $row, string $refundId, string $razorpayPaymentId, string $state): void
    {
        try {
            Database::table('ext_razorpay_events')->insert([
                'id' => Ids::new(),
                'store_id' => $this->stringValue($row['store_id'] ?? ''),
                'channel_id' => $this->stringValue($row['channel_id'] ?? ''),
                'event_id' => 'refund:' . $refundId,
                'event_type' => 'refund.processed',
                'razorpay_order_id' => $this->stringValue($row['razorpay_order_id'] ?? ''),
                'razorpay_payment_id' => $razorpayPaymentId !== '' ? $razorpayPaymentId : null,
                'state' => $state,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Marker already recorded (unique scope + event id).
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
            'provider_ref' => $this->stringValue($row['razorpay_payment_id'] ?? '') !== ''
                ? $this->stringValue($row['razorpay_payment_id'] ?? '')
                : $this->stringValue($row['razorpay_order_id'] ?? ''),
            'razorpay_order_id' => $this->stringValue($row['razorpay_order_id'] ?? ''),
            'razorpay_payment_id' => $this->stringValue($row['razorpay_payment_id'] ?? ''),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? 0),
            'currency' => $this->stringValue($row['currency'] ?? 'INR'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function webhookResult(array $row, string $event, string $state, bool $duplicate, bool $ignored): array
    {
        return [
            'provider' => self::GATEWAY,
            'event' => $event,
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'razorpay_order_id' => $this->stringValue($row['razorpay_order_id'] ?? ''),
            'razorpay_payment_id' => $this->stringValue($row['razorpay_payment_id'] ?? ''),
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
     * Deterministic test transport: same input, same refs, no network.
     * Refs carry a `fake` marker so a test order can never be mistaken for
     * a real Razorpay order/payment.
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
            . '|' . $self->stringValue($payload['razorpay_payment_id'] ?? '');
        $hash = substr(hash('sha256', $seed), 0, 24);
        return match ($action) {
            'create_order' => [
                'id' => 'order_fake_' . $hash,
                'entity' => 'order',
                'amount' => $self->intValue($payload['amount'] ?? 0),
                'currency' => $self->stringValue($payload['currency'] ?? 'INR'),
                'receipt' => $self->stringValue($payload['receipt'] ?? ''),
                'status' => 'created',
                'mode' => 'test',
                'fake' => true,
            ],
            'capture' => [
                'id' => $self->stringValue($payload['razorpay_payment_id'] ?? ''),
                'entity' => 'payment',
                'amount' => $self->intValue($payload['amount'] ?? 0),
                'currency' => $self->stringValue($payload['currency'] ?? 'INR'),
                'status' => 'captured',
                'mode' => 'test',
                'fake' => true,
            ],
            'refund' => [
                'id' => 'rfnd_fake_' . $hash,
                'entity' => 'refund',
                'payment_id' => $self->stringValue($payload['razorpay_payment_id'] ?? ''),
                'amount' => $self->intValue($payload['amount'] ?? 0),
                'currency' => $self->stringValue($payload['currency'] ?? 'INR'),
                'status' => 'processed',
                'mode' => 'test',
                'fake' => true,
            ],
            default => ['status' => 'created', 'mode' => 'test', 'fake' => true],
        };
    }

    /**
     * Live Razorpay API adapter (NOT live-verified): JSON POST with HTTP
     * Basic key_id:key_secret to the Orders / Payments endpoints.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $credentials
     * @return array<string, mixed>
     */
    private function liveTransport(string $action, array $payload, array $credentials): array
    {
        $keyId = $credentials['key_id'] ?? '';
        $keySecret = $credentials['key_secret'] ?? '';
        if ($keyId === '' || $keySecret === '') {
            throw new \RuntimeException('Razorpay credentials are not configured');
        }
        $base = rtrim(trim((string) Env::get('RAZORPAY_API_BASE_URL', 'https://api.razorpay.com/v1')), '/');
        $paymentId = rawurlencode($this->stringValue($payload['razorpay_payment_id'] ?? ''));
        [$path, $body] = match ($action) {
            'create_order' => ['/orders', [
                'amount' => $this->intValue($payload['amount'] ?? 0),
                'currency' => $this->stringValue($payload['currency'] ?? 'INR'),
                'receipt' => $this->stringValue($payload['receipt'] ?? ''),
                'payment_capture' => $this->intValue($payload['payment_capture'] ?? 1),
                'notes' => is_array($payload['notes'] ?? null) ? $payload['notes'] : [],
            ]],
            'capture' => ['/payments/' . $paymentId . '/capture', [
                'amount' => $this->intValue($payload['amount'] ?? 0),
                'currency' => $this->stringValue($payload['currency'] ?? 'INR'),
            ]],
            'refund' => ['/payments/' . $paymentId . '/refund', [
                'amount' => $this->intValue($payload['amount'] ?? 0),
                'speed' => $this->stringValue($payload['speed'] ?? 'normal'),
                'notes' => ['idempotency_key' => $this->stringValue($payload['idempotency_key'] ?? '')],
            ]],
            default => throw new \RuntimeException('Unsupported Razorpay action: ' . $action),
        };
        Http::timeout(max(1, (int) Env::get('PAYMENT_HTTP_TIMEOUT', '15')));
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($keyId . ':' . $keySecret),
            'Content-Type' => 'application/json',
        ];
        try {
            $response = Http::post($base . $path, $body, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('Razorpay request failed');
        }
        $decoded = json_decode((string) $response->body(), true);
        if ($response->status() >= 400) {
            $code = '';
            if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
                $code = $this->stringValue($decoded['error']['code'] ?? '');
            }
            throw new \RuntimeException('Razorpay request failed' . ($code !== '' ? ' (' . $code . ')' : ''));
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('Razorpay returned an invalid response');
        }
        return $this->cleanRow($decoded);
    }

    /**
     * Razorpay webhook payload entity: payload.payment.entity,
     * payload.order.entity or payload.refund.entity depending on the event.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function webhookEntity(array $data): array
    {
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        foreach (['payment', 'order', 'refund'] as $kind) {
            $node = $payload[$kind] ?? null;
            if (is_array($node) && is_array($node['entity'] ?? null)) {
                return $this->cleanRow($node['entity']);
            }
        }
        return [];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $entity
     */
    private function assertWebhookAmount(array $row, array $entity, string $event): void
    {
        if (!in_array($event, ['payment.authorized', 'payment.captured', 'order.paid'], true)) {
            return;
        }
        $amount = $entity['amount'] ?? null;
        if ((is_int($amount) || (is_string($amount) && is_numeric($amount)))
            && (int) $amount !== $this->intValue($row['amount_minor'] ?? 0)) {
            throw new \InvalidArgumentException('Razorpay webhook amount does not match the order amount');
        }
        $currency = strtoupper($this->stringValue($entity['currency'] ?? ''));
        if ($currency !== '' && $currency !== strtoupper($this->stringValue($row['currency'] ?? ''))) {
            throw new \InvalidArgumentException('Razorpay webhook currency does not match the order currency');
        }
    }

    /** @param array<string, mixed> $headers */
    private function headerValue(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (is_string($value) && strtolower((string) $key) === $name) {
                return trim($value);
            }
        }
        return '';
    }

    /** @param array<string, mixed> $headers */
    private function webhookSignatureMatches(string $rawBody, array $headers, string $secret): bool
    {
        $given = $this->headerValue($headers, 'x-razorpay-signature');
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
            'idempotency_key' => 'razorpay-pay-' . $orderId . '-' . $amountMinor,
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
            strtoupper($this->stringValue($order['currency'] ?? 'INR'))
        );
    }

    /** @param array<string, mixed> $row */
    private function scopeFromRow(array $row): CommerceScope
    {
        return new CommerceScope(
            $this->stringValue($row['store_id'] ?? 'default'),
            $this->stringValue($row['channel_id'] ?? 'web'),
            'en',
            $this->stringValue($row['currency'] ?? 'INR')
        );
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_razorpay_settings WHERE store_id = ? AND channel_id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId]
        );
    }

    /** @return array<string, mixed>|null */
    private function orderRowByRazorpayId(string $razorpayOrderId): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM ext_razorpay_orders WHERE razorpay_order_id = ? LIMIT 1',
            [$razorpayOrderId]
        );
    }

    /** @return array<string, mixed>|null */
    private function orderRowByPaymentId(string $paymentId): ?array
    {
        return $this->firstRow(
            'SELECT ' . self::ORDER_COLUMNS . ' FROM ext_razorpay_orders WHERE payment_id = ? ORDER BY created_at DESC LIMIT 1',
            [$paymentId]
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function presentSettings(CommerceScope $scope, ?array $row): array
    {
        $mode = $row === null ? 'test' : $this->stringValue($row['mode'] ?? 'test');
        $keyIdSet = $row !== null && $this->stringValue($row['key_id_enc'] ?? '') !== '';
        $keySecretSet = $row !== null && $this->stringValue($row['key_secret_enc'] ?? '') !== '';
        $webhookSet = $row !== null && $this->stringValue($row['webhook_secret_enc'] ?? '') !== '';
        return [
            'provider' => self::GATEWAY,
            'gateway' => self::GATEWAY,
            'label' => 'Razorpay',
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => $row !== null && $this->boolValue($row['enabled'] ?? null),
            'mode' => $mode,
            'configured' => $mode !== 'live' || ($keyIdSet && $keySecretSet),
            'webhook_configured' => $webhookSet,
            'key_id' => $keyIdSet ? $this->mask($this->decrypt($this->stringValue($row['key_id_enc'] ?? ''))) : '',
            'key_id_configured' => $keyIdSet,
            'key_secret' => $keySecretSet ? $this->mask($this->decrypt($this->stringValue($row['key_secret_enc'] ?? ''))) : '',
            'key_secret_configured' => $keySecretSet,
            'webhook_secret' => $webhookSet ? $this->mask($this->decrypt($this->stringValue($row['webhook_secret_enc'] ?? ''))) : '',
            'webhook_secret_configured' => $webhookSet,
            'currencies' => $row === null ? self::DEFAULT_CURRENCIES : $this->decodeCodes($row['currencies_json'] ?? null),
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
    private function presentOrder(array $row): array
    {
        $scope = $this->scopeFromRow($row);
        $mode = $this->stringValue($row['mode'] ?? 'test');
        $keyId = $this->publicKeyId($this->findSettings($scope), $mode);
        $amount = $this->intValue($row['amount_minor'] ?? 0);
        $currency = $this->stringValue($row['currency'] ?? 'INR');
        $razorpayOrderId = $this->stringValue($row['razorpay_order_id'] ?? '');
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'provider' => self::GATEWAY,
            'gateway' => self::GATEWAY,
            'order_id' => $this->stringValue($row['order_id'] ?? ''),
            'payment_id' => $this->stringValue($row['payment_id'] ?? ''),
            'razorpay_order_id' => $razorpayOrderId,
            'razorpay_payment_id' => $this->stringValue($row['razorpay_payment_id'] ?? ''),
            'state' => $this->stringValue($row['state'] ?? 'pending'),
            'amount_minor' => $amount,
            'captured_amount_minor' => $this->intValue($row['captured_amount_minor'] ?? 0),
            'refunded_amount_minor' => $this->intValue($row['refunded_amount_minor'] ?? 0),
            'currency' => $currency,
            'mode' => $mode,
            'receipt' => $this->stringValue($row['receipt'] ?? ''),
            'key_id' => $keyId,
            'checkout' => [
                'key_id' => $keyId,
                'amount' => $amount,
                'currency' => $currency,
                'order_id' => $razorpayOrderId,
                'name' => 'Razorpay',
                'description' => 'Order ' . $this->stringValue($row['receipt'] ?? ''),
            ],
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /** @param array<string, mixed>|null $row */
    private function publicKeyId(?array $row, string $mode): string
    {
        $keyId = $row === null ? '' : $this->decrypt($this->stringValue($row['key_id_enc'] ?? ''));
        if ($keyId !== '') {
            return $keyId;
        }
        return $mode !== 'live' ? self::FAKE_KEY_ID : '';
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, string>
     */
    private function credentials(?array $row): array
    {
        if ($row === null) {
            return ['key_id' => '', 'key_secret' => ''];
        }
        return [
            'key_id' => $this->decrypt($this->stringValue($row['key_id_enc'] ?? '')),
            'key_secret' => $this->decrypt($this->stringValue($row['key_secret_enc'] ?? '')),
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
            throw new \InvalidArgumentException('APP_KEY must be configured before saving Razorpay credentials', 0, $exception);
        }
    }

    private function validateKeyId(string $keyId, string $mode): void
    {
        if (preg_match('/^rzp_(test|live)_[A-Za-z0-9]+$/', $keyId, $matches) !== 1) {
            throw new \InvalidArgumentException('key_id must look like rzp_test_… or rzp_live_…');
        }
        if ($matches[1] !== $mode) {
            throw new \InvalidArgumentException('key_id is a ' . $matches[1] . ' key but mode is ' . $mode);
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
        if (!in_array($mode, ['test', 'live'], true)) {
            throw new \InvalidArgumentException('mode must be test or live');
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

    /** @return list<string> */
    private function decodeCodes(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return self::DEFAULT_CURRENCIES;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $this->stringList($decoded) : self::DEFAULT_CURRENCIES;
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
