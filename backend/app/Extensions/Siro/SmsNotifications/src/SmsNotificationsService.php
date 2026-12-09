<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SmsNotifications;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;

/**
 * SMS notifications for order events + OTP, scoped by store/channel.
 *
 * Original implementation. Provider contract follows the public
 * Twilio / Vonage SMS API shapes; a deterministic `fake` provider
 * (sandbox) records messages locally with stable ids and never touches
 * the network, so the whole flow can be dogfooded without keys.
 *
 * NOT live-verified: no Twilio/Vonage merchant keys were available in
 * this environment. The live HTTP adapters are covered by
 * fake-transport contract tests only; a merchant must add real keys
 * (stored encrypted, shown masked) and send a test SMS before relying
 * on delivery.
 *
 * Safety rules enforced here:
 *  - No consent, no SMS: order/OTP messages require an opted-in
 *    consent row for the phone in this scope. Opt-out (storefront,
 *    admin, or an inbound STOP webhook) stops everything immediately.
 *  - E.164 phone validation, per-phone hourly rate limit and a
 *    per-scope daily cap (anti SMS-pumping / spam).
 *  - Idempotency: one message row per scope+order+event+phone
 *    (unique dedupe key); replayed core events never re-send.
 *  - Retry with exponential backoff (max 5 attempts), admin-triggered
 *    processing of due retries; delivery log is admin-visible with
 *    masked phone numbers.
 *  - OTP codes are HMAC-hashed at rest, expire in 5 minutes, allow 5
 *    verify attempts, and the rendered OTP body is never stored or
 *    logged. Provider secrets never appear in errors or responses.
 *  - Status webhooks require an HMAC-SHA256 signature over the raw
 *    body with the configured webhook secret (or the shared-secret
 *    header); a bad signature is rejected before any state change.
 */
final class SmsNotificationsService
{
    public const PROVIDER_FAKE = 'fake';
    public const PROVIDER_TWILIO = 'twilio';
    public const PROVIDER_VONAGE = 'vonage';

    public const MAX_ATTEMPTS = 5;
    public const OTP_TTL_SECONDS = 300;
    public const OTP_MAX_ATTEMPTS = 5;
    public const OTP_PER_HOUR = 3;

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, provider, sender_id, store_name, '
        . 'default_country_code, twilio_account_sid, twilio_auth_token_enc, vonage_api_key_enc, '
        . 'vonage_api_secret_enc, webhook_secret_enc, events_json, templates_json, otp_enabled, '
        . 'rate_limit_per_hour, daily_cap, created_at, updated_at';

    private const CONSENT_COLUMNS = 'id, store_id, channel_id, phone_e164, customer_id, cart_id, order_id, '
        . 'locale, status, source, consent_at, opt_out_at, created_at, updated_at';

    private const MESSAGE_COLUMNS = 'id, store_id, channel_id, order_id, customer_id, phone_e164, event_type, '
        . 'locale, provider, status, body, dedupe_key, provider_message_id, attempts, next_retry_at, '
        . 'last_error, sent_at, created_at, updated_at';

    /** @var \Closure(string, string, array<string, string>, ?string): HttpResponse|null */
    private readonly ?\Closure $transport;

    /** @var \Closure(): string|null */
    private readonly ?\Closure $otpCodeGenerator;

    /**
     * @param \Closure(string, string, array<string, string>, ?string): HttpResponse|null $transport
     *        Injectable provider transport for tests; null uses curl for
     *        twilio/vonage and the deterministic fake for provider=fake.
     * @param \Closure(): string|null $otpCodeGenerator Test seam; null uses random_int.
     */
    public function __construct(?\Closure $transport = null, ?\Closure $otpCodeGenerator = null)
    {
        $this->transport = $transport;
        $this->otpCodeGenerator = $otpCodeGenerator;
        class_exists(\Siro\Core\Http::class);
    }

    // -- settings -----------------------------------------------------------

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * Idempotent upsert; missing fields and masked credential
     * placeholders keep current values, empty string clears explicitly.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, false),
            'provider' => $this->providerField($data, $current),
            'sender_id' => $this->senderField($data, $current),
            'store_name' => $this->textField($data, 'store_name', $current, 128),
            'default_country_code' => $this->countryCodeField($data, $current),
            'twilio_account_sid' => $this->textField($data, 'twilio_account_sid', $current, 64, '/^[A-Za-z0-9_-]+$/'),
            'twilio_auth_token_enc' => $this->keyField($data, 'twilio_auth_token', $current, 'twilio_auth_token_enc'),
            'vonage_api_key_enc' => $this->keyField($data, 'vonage_api_key', $current, 'vonage_api_key_enc'),
            'vonage_api_secret_enc' => $this->keyField($data, 'vonage_api_secret', $current, 'vonage_api_secret_enc'),
            'webhook_secret_enc' => $this->keyField($data, 'webhook_secret', $current, 'webhook_secret_enc'),
            'events_json' => $this->eventsField($data, $current),
            'templates_json' => $this->templatesField($data, $current),
            'otp_enabled' => $this->boolField($data, 'otp_enabled', $current, false),
            'rate_limit_per_hour' => $this->intField($data, 'rate_limit_per_hour', $current, 10, 1, 100),
            'daily_cap' => $this->intField($data, 'daily_cap', $current, 1000, 1, 100000),
        ];

        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $this->updateSettings($scope, $values, $now);
        } else {
            try {
                Database::table('ext_sms_settings')->insert(array_merge($values, [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'otp_enabled' => $values['otp_enabled'] ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('SMS settings could not be saved', 0, $exception);
                }
                $this->updateSettings($scope, $values, $now);
            }
        }

        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('SMS settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $row = $this->findSettings($scope);
        $messages = ['queued' => 0, 'sent' => 0, 'delivered' => 0, 'failed' => 0, 'undelivered' => 0, 'rate_limited' => 0];
        $stmt = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM ext_sms_messages WHERE store_id = ? AND channel_id = ? GROUP BY status'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $countRow) {
                if (!is_array($countRow)) {
                    continue;
                }
                $countRow = Arr::row($countRow);
                if (array_key_exists(Arr::str($countRow, 'status'), $messages)) {
                    $messages[Arr::str($countRow, 'status')] = Arr::int($countRow, 'total');
                }
            }
        }
        $consents = ['opted_in' => 0, 'opted_out' => 0];
        $consentStmt = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM ext_sms_consents WHERE store_id = ? AND channel_id = ? GROUP BY status'
        );
        if ($consentStmt instanceof \PDOStatement) {
            $consentStmt->execute([$scope->storeId, $scope->channelId]);
            foreach ($consentStmt->fetchAll(\PDO::FETCH_ASSOC) as $countRow) {
                if (!is_array($countRow)) {
                    continue;
                }
                $countRow = Arr::row($countRow);
                if (array_key_exists(Arr::str($countRow, 'status'), $consents)) {
                    $consents[Arr::str($countRow, 'status')] = Arr::int($countRow, 'total');
                }
            }
        }
        return [
            'enabled' => $settings['enabled'],
            'provider' => $settings['provider'],
            'configured' => $row !== null && $this->isConfigured($row),
            'sandbox' => Arr::str($settings, 'provider') === self::PROVIDER_FAKE,
            'otp_enabled' => $settings['otp_enabled'],
            'events' => $settings['events'],
            'messages' => $messages,
            'consents' => $consents,
        ];
    }

    /**
     * Storefront-safe config: whether to render the opt-in slot.
     * Never carries credentials or templates.
     *
     * @return array<string, mixed>
     */
    public function publicConfig(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
            return ['enabled' => false, 'otp_enabled' => false, 'events' => $this->defaultEvents(), 'default_country_code' => ''];
        }
        return [
            'enabled' => true,
            'otp_enabled' => $this->boolValue($row['otp_enabled'] ?? null),
            'events' => $this->eventsOf($row),
            'default_country_code' => Arr::str($row, 'default_country_code'),
        ];
    }

    // -- consent --------------------------------------------------------------

    /**
     * Record an explicit opt-in. Consent must be affirmatively given
     * ($consent === true); anything else is rejected and nothing is
     * stored. Re-opting-in after an opt-out requires this fresh call.
     *
     * @return array<string, mixed>
     */
    public function optIn(
        CommerceScope $scope,
        string $phone,
        string $locale,
        bool $consent,
        string $source = 'checkout',
        ?string $cartId = null,
        ?string $customerId = null
    ): array {
        $settings = $this->findSettings($scope);
        if ($settings === null || !$this->boolValue($settings['enabled'] ?? null)) {
            throw new \RuntimeException('SMS notifications are disabled for this scope');
        }
        if (!$consent) {
            throw new \InvalidArgumentException('sms consent required');
        }
        $phone = $this->normalizePhone($phone, Arr::str($settings, 'default_country_code'));
        $locale = $this->normalizeLocale($locale);
        $source = $this->normalizeSource($source);
        $cartId = $cartId !== null && trim($cartId) !== '' ? substr(trim($cartId), 0, 64) : null;
        $now = date('Y-m-d H:i:s');
        $existing = $this->findConsent($scope, $phone);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_sms_consents SET status = ?, locale = ?, source = ?, consent_at = ?, opt_out_at = NULL, '
                . 'customer_id = COALESCE(?, customer_id), cart_id = COALESCE(?, cart_id), updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute(['opted_in', $locale, $source, $now, $customerId, $cartId, $now, Arr::str($existing, 'id')]);
            }
        } else {
            try {
                Database::table('ext_sms_consents')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'phone_e164' => $phone,
                    'customer_id' => $customerId,
                    'cart_id' => $cartId,
                    'order_id' => null,
                    'locale' => $locale,
                    'status' => 'opted_in',
                    'source' => $source,
                    'consent_at' => $now,
                    'opt_out_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findConsent($scope, $phone) === null) {
                    throw new \RuntimeException('SMS consent could not be saved', 0, $exception);
                }
                return $this->optIn($scope, $phone, $locale, true, $source, $cartId, $customerId);
            }
        }
        $saved = $this->findConsent($scope, $phone);
        if ($saved === null) {
            throw new \RuntimeException('SMS consent could not be saved');
        }
        return $this->presentConsent($saved);
    }

    /**
     * Opt a phone out. Always allowed (even when settings are
     * disabled): stopping messages must never depend on merchant
     * configuration. Creates a tombstone for unknown phones so a
     * later accidental opt-in from another flow cannot resurrect
     * sends without a fresh explicit consent.
     *
     * @return array<string, mixed>
     */
    public function optOut(CommerceScope $scope, string $phone, string $source = 'storefront'): array
    {
        $settings = $this->findSettings($scope);
        $phone = $this->normalizePhone($phone, $settings !== null ? Arr::str($settings, 'default_country_code') : '');
        $source = $this->normalizeSource($source);
        $now = date('Y-m-d H:i:s');
        $existing = $this->findConsent($scope, $phone);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_sms_consents SET status = ?, source = ?, opt_out_at = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute(['opted_out', $source, $now, $now, Arr::str($existing, 'id')]);
            }
        } else {
            Database::table('ext_sms_consents')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'phone_e164' => $phone,
                'customer_id' => null,
                'cart_id' => null,
                'order_id' => null,
                'locale' => $scope->locale,
                'status' => 'opted_out',
                'source' => $source,
                'consent_at' => null,
                'opt_out_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $saved = $this->findConsent($scope, $phone);
        if ($saved === null) {
            throw new \RuntimeException('SMS opt-out could not be saved');
        }
        return $this->presentConsent($saved);
    }

    /** @return array<string, mixed>|null */
    public function consentForCustomer(CommerceScope $scope, string $customerId): ?array
    {
        if (trim($customerId) === '') {
            return null;
        }
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::CONSENT_COLUMNS . ' FROM ext_sms_consents '
            . 'WHERE store_id = ? AND channel_id = ? AND customer_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, trim($customerId)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->presentConsent(Arr::row($row)) : null;
    }

    // -- order events (core Event listeners) ----------------------------------

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onOrderPlaced(array $payload): array
    {
        return $this->handleOrderEvent('placed', Arr::str($payload, 'order_id'), $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onPaymentCaptured(array $payload): array
    {
        return $this->handleOrderEvent('paid', Arr::str($payload, 'order_id'), $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onFulfillmentShipped(array $payload): array
    {
        $orderId = $this->orderIdForFulfillment(Arr::str($payload, 'fulfillment_id'));
        return $this->handleOrderEvent('shipped', $orderId, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onFulfillmentDelivered(array $payload): array
    {
        $orderId = $this->orderIdForFulfillment(Arr::str($payload, 'fulfillment_id'));
        return $this->handleOrderEvent('delivered', $orderId, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onOrderTransitioned(array $payload): array
    {
        if (Arr::str($payload, 'to') !== 'cancelled') {
            return ['sent' => false, 'reason' => 'ignored_transition'];
        }
        return $this->handleOrderEvent('cancelled', Arr::str($payload, 'order_id'), $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function onOrderRefunded(array $payload): array
    {
        return $this->handleOrderEvent('refunded', Arr::str($payload, 'order_id'), $payload);
    }

    /**
     * Shared order-event pipeline. Never throws: a listener failure
     * must not break checkout/payment/fulfillment in core. The return
     * value is for tests and admin diagnostics.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handleOrderEvent(string $event, string $orderId, array $payload = []): array
    {
        try {
            if (!in_array($event, SmsTemplates::EVENTS, true) || $orderId === '') {
                return ['sent' => false, 'reason' => 'unknown_event_or_order'];
            }
            $order = $this->findOrder($orderId);
            if ($order === null) {
                return ['sent' => false, 'reason' => 'order_not_found'];
            }
            $scope = new CommerceScope(
                Arr::str($order, 'store_id') !== '' ? Arr::str($order, 'store_id') : CommerceScope::DEFAULT_STORE_ID,
                Arr::str($order, 'channel_id') !== '' ? Arr::str($order, 'channel_id') : CommerceScope::DEFAULT_CHANNEL_ID,
                CommerceScope::DEFAULT_LOCALE,
                Arr::str($order, 'currency', CommerceScope::DEFAULT_CURRENCY)
            );
            $settings = $this->findSettings($scope);
            if ($settings === null || !$this->boolValue($settings['enabled'] ?? null)) {
                return ['sent' => false, 'reason' => 'disabled'];
            }
            if (($this->eventsOf($settings)[$event] ?? false) !== true) {
                return ['sent' => false, 'reason' => 'event_disabled'];
            }
            if (!$this->isConfigured($settings)) {
                return ['sent' => false, 'reason' => 'not_configured'];
            }

            $consent = $this->resolveConsent($scope, $order, $payload);
            if ($consent === null) {
                return ['sent' => false, 'reason' => 'no_consent'];
            }
            if (Arr::str($consent, 'status') !== 'opted_in') {
                return ['sent' => false, 'reason' => 'opted_out'];
            }
            // Bind the consent to this order so later events (paid,
            // shipped, ...) resolve the same phone for guests too.
            if (Arr::str($consent, 'order_id') !== $orderId) {
                $stmt = Database::connection()->prepare(
                    'UPDATE ext_sms_consents SET order_id = ?, updated_at = ? WHERE id = ?'
                );
                if ($stmt instanceof \PDOStatement) {
                    $stmt->execute([$orderId, date('Y-m-d H:i:s'), Arr::str($consent, 'id')]);
                }
            }

            $locale = $this->normalizeLocale(Arr::str($consent, 'locale', 'en'));
            $currency = strtoupper(Arr::str($order, 'currency', 'USD'));
            $minorUnit = $this->minorUnit($order, $currency);
            $vars = [
                'store_name' => Arr::str($settings, 'store_name') !== '' ? Arr::str($settings, 'store_name') : 'Store',
                'order_number' => Arr::str($order, 'number'),
                'total' => $this->formatMoney(Arr::int($order, 'grand_total_minor'), $currency, $minorUnit),
                'amount' => $this->formatMoney(
                    Arr::int($payload, 'amount_minor', Arr::int($order, 'grand_total_minor')),
                    $currency,
                    $minorUnit
                ),
                'tracking' => $this->trackingFor($payload),
            ];
            $body = SmsTemplates::render($this->templatesOf($settings), $event, $locale, $vars);
            $phone = Arr::str($consent, 'phone_e164');
            $dedupeKey = hash('sha256', implode('|', [
                $scope->storeId, $scope->channelId, $orderId, $event, $phone,
            ]));
            $result = $this->dispatch(
                $scope,
                $settings,
                $phone,
                $event,
                $locale,
                $body,
                $dedupeKey,
                $orderId,
                Arr::nullableStr($order, 'customer_id')
            );
            return ['sent' => ($result['status'] ?? '') === 'sent'] + $result;
        } catch (\Throwable $exception) {
            return ['sent' => false, 'reason' => 'error', 'error' => substr($exception->getMessage(), 0, 256)];
        }
    }

    // -- test send + OTP ---------------------------------------------------------

    /**
     * Admin test-send to a number the merchant types in. Bypasses
     * consent (it is the merchant's own verification), but still
     * rate-limited and logged. Requires enabled + configured settings.
     *
     * @return array<string, mixed>
     */
    public function sendTest(CommerceScope $scope, string $phone, string $locale = 'en'): array
    {
        $settings = $this->requireEnabledConfigured($scope);
        $phone = $this->normalizePhone($phone, Arr::str($settings, 'default_country_code'));
        $locale = $this->normalizeLocale($locale);
        $body = SmsTemplates::render($this->templatesOf($settings), 'test', $locale, [
            'store_name' => Arr::str($settings, 'store_name') !== '' ? Arr::str($settings, 'store_name') : 'Store',
        ]);
        return $this->dispatch($scope, $settings, $phone, 'test', $locale, $body, null, null, null);
    }

    /**
     * Send a one-time verification code. Requires otp_enabled and an
     * opted-in consent for the phone (OTP here verifies known
     * customers; it is not an anonymous signup channel, which keeps
     * SMS-pumping abuse bounded). The code is returned nowhere: only
     * its HMAC is stored and the message body is not logged.
     *
     * @return array<string, mixed>
     */
    public function sendOtp(CommerceScope $scope, string $phone, string $locale = 'en'): array
    {
        $settings = $this->requireEnabledConfigured($scope);
        if (!$this->boolValue($settings['otp_enabled'] ?? null)) {
            throw new \RuntimeException('SMS OTP is disabled for this scope');
        }
        $phone = $this->normalizePhone($phone, Arr::str($settings, 'default_country_code'));
        $consent = $this->findConsent($scope, $phone);
        if ($consent === null || Arr::str($consent, 'status') !== 'opted_in') {
            throw new \InvalidArgumentException('sms consent required');
        }
        $since = date('Y-m-d H:i:s', time() - 3600);
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_sms_otp WHERE store_id = ? AND channel_id = ? AND phone_e164 = ? AND created_at >= ?'
        );
        $recent = 0;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $phone, $since]);
            $recent = (int) $stmt->fetchColumn();
        }
        if ($recent >= self::OTP_PER_HOUR) {
            throw new \DomainException('OTP rate limit exceeded for this phone');
        }
        $locale = $this->normalizeLocale($locale !== '' ? $locale : Arr::str($consent, 'locale', 'en'));
        $code = $this->otpCodeGenerator !== null
            ? ($this->otpCodeGenerator)()
            : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            throw new \RuntimeException('OTP code generation failed');
        }
        $now = date('Y-m-d H:i:s');
        Database::table('ext_sms_otp')->insert([
            'id' => Ids::new(),
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'phone_e164' => $phone,
            'code_hash' => SecretBox::hmac($scope->storeId . '|' . $scope->channelId . '|' . $phone . '|' . $code),
            'attempts' => 0,
            'expires_at' => date('Y-m-d H:i:s', time() + self::OTP_TTL_SECONDS),
            'consumed_at' => null,
            'created_at' => $now,
        ]);
        $body = SmsTemplates::render($this->templatesOf($settings), 'otp', $locale, [
            'store_name' => Arr::str($settings, 'store_name') !== '' ? Arr::str($settings, 'store_name') : 'Store',
            'code' => $code,
        ]);
        $result = $this->dispatch($scope, $settings, $phone, 'otp', $locale, $body, null, null, Arr::nullableStr($consent, 'customer_id'), false);
        return [
            'sent' => ($result['status'] ?? '') === 'sent',
            'status' => $result['status'] ?? 'failed',
            'expires_in' => self::OTP_TTL_SECONDS,
            'phone' => $this->maskPhone($phone),
        ];
    }

    /** @return array{valid: bool, reason: string} */
    public function verifyOtp(CommerceScope $scope, string $phone, string $code): array
    {
        $settings = $this->findSettings($scope);
        try {
            $phone = $this->normalizePhone($phone, $settings !== null ? Arr::str($settings, 'default_country_code') : '');
        } catch (\InvalidArgumentException) {
            return ['valid' => false, 'reason' => 'invalid_phone'];
        }
        if (preg_match('/^\d{6}$/', trim($code)) !== 1) {
            return ['valid' => false, 'reason' => 'invalid_code'];
        }
        $stmt = Database::connection()->prepare(
            'SELECT id, code_hash, attempts, expires_at, consumed_at FROM ext_sms_otp '
            . 'WHERE store_id = ? AND channel_id = ? AND phone_e164 = ? ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return ['valid' => false, 'reason' => 'not_found'];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $phone]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['valid' => false, 'reason' => 'not_found'];
        }
        $row = Arr::row($row);
        if (Arr::str($row, 'consumed_at') !== '') {
            return ['valid' => false, 'reason' => 'consumed'];
        }
        if (Arr::str($row, 'expires_at') !== '' && strtotime(Arr::str($row, 'expires_at')) < time()) {
            return ['valid' => false, 'reason' => 'expired'];
        }
        if (Arr::int($row, 'attempts') >= self::OTP_MAX_ATTEMPTS) {
            return ['valid' => false, 'reason' => 'too_many_attempts'];
        }
        $expected = SecretBox::hmac($scope->storeId . '|' . $scope->channelId . '|' . $phone . '|' . trim($code));
        if (!hash_equals(Arr::str($row, 'code_hash'), $expected)) {
            $update = Database::connection()->prepare('UPDATE ext_sms_otp SET attempts = attempts + 1 WHERE id = ?');
            if ($update instanceof \PDOStatement) {
                $update->execute([Arr::str($row, 'id')]);
            }
            return ['valid' => false, 'reason' => 'mismatch'];
        }
        $consume = Database::connection()->prepare('UPDATE ext_sms_otp SET consumed_at = ? WHERE id = ?');
        if ($consume instanceof \PDOStatement) {
            $consume->execute([date('Y-m-d H:i:s'), Arr::str($row, 'id')]);
        }
        return ['valid' => true, 'reason' => 'ok'];
    }

    // -- webhook ----------------------------------------------------------------

    /**
     * Provider status / inbound webhook. Contract (relay-friendly):
     * header `X-Sms-Signature: sha256=<hex HMAC-SHA256 of the raw body
     * with the webhook secret>` or header `X-Webhook-Secret: <secret>`.
     * Body JSON either:
     *   {"provider_message_id": "...", "status": "delivered|failed|undelivered|sent"}
     *   {"type": "inbound", "from": "+84...", "text": "STOP"}
     * A bad signature is rejected before any state change. Replays of
     * the same status are idempotent; delivered is terminal.
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function handleWebhook(CommerceScope $scope, string $rawBody, array $headers): array
    {
        $settings = $this->findSettings($scope);
        if ($settings === null) {
            throw new \RuntimeException('SMS notifications are not configured for this scope');
        }
        $secret = SecretBox::decrypt(Arr::str($settings, 'webhook_secret_enc'));
        if ($secret === '') {
            throw new \RuntimeException('Webhook secret is not configured');
        }
        if (!$this->webhookSignatureMatches($rawBody, $headers, $secret)) {
            throw new \DomainException('Invalid webhook signature');
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Webhook payload must be JSON');
        }
        $data = Arr::row($payload);

        if (Arr::str($data, 'type') === 'inbound') {
            $from = Arr::str($data, 'from');
            $text = strtoupper(trim(Arr::str($data, 'text')));
            if (in_array($text, ['STOP', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT'], true) && $from !== '') {
                $result = $this->optOut($scope, $from, 'webhook_stop');
                return ['handled' => 'opt_out', 'status' => $result['status']];
            }
            return ['handled' => 'ignored'];
        }

        $providerMessageId = Arr::str($data, 'provider_message_id');
        $status = strtolower(trim(Arr::str($data, 'status')));
        if ($providerMessageId === '' || !in_array($status, ['sent', 'delivered', 'failed', 'undelivered'], true)) {
            throw new \InvalidArgumentException('Webhook requires provider_message_id and a known status');
        }
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ' FROM ext_sms_messages '
            . 'WHERE store_id = ? AND channel_id = ? AND provider_message_id = ? ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Message lookup failed');
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $providerMessageId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['handled' => 'unknown_message', 'status' => $status];
        }
        $row = Arr::row($row);
        $current = Arr::str($row, 'status');
        if ($current === 'delivered' || $current === $status) {
            return ['handled' => 'status', 'id' => Arr::str($row, 'id'), 'status' => $current, 'duplicate' => true];
        }
        $update = Database::connection()->prepare(
            'UPDATE ext_sms_messages SET status = ?, updated_at = ? WHERE id = ?'
        );
        if ($update instanceof \PDOStatement) {
            $update->execute([$status, date('Y-m-d H:i:s'), Arr::str($row, 'id')]);
        }
        return ['handled' => 'status', 'id' => Arr::str($row, 'id'), 'status' => $status, 'duplicate' => false];
    }

    /** @param array<string, mixed> $headers */
    private function webhookSignatureMatches(string $rawBody, array $headers, string $secret): bool
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (is_string($value)) {
                $normalized[strtolower($name)] = trim($value);
            }
        }
        $shared = $normalized['x-webhook-secret'] ?? '';
        if ($shared !== '' && hash_equals($secret, $shared)) {
            return true;
        }
        $signature = $normalized['x-sms-signature'] ?? '';
        if (str_starts_with(strtolower($signature), 'sha256=')) {
            $signature = substr($signature, 7);
        }
        if ($signature === '') {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower($signature));
    }

    // -- admin log / retry ---------------------------------------------------------

    /**
     * @return array{messages: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function messages(CommerceScope $scope, int $limit = 50, int $offset = 0, string $status = '', string $eventType = ''): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $where = 'store_id = ? AND channel_id = ?';
        $params = [$scope->storeId, $scope->channelId];
        if ($status !== '') {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        if ($eventType !== '') {
            $where .= ' AND event_type = ?';
            $params[] = $eventType;
        }
        $total = 0;
        $countStmt = Database::connection()->prepare('SELECT COUNT(*) FROM ext_sms_messages WHERE ' . $where);
        if ($countStmt instanceof \PDOStatement) {
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();
        }
        $messages = [];
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ' FROM ext_sms_messages WHERE ' . $where
            . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([...$params, $limit, $offset]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $messages[] = $this->presentMessage(Arr::row($row));
                }
            }
        }
        return ['messages' => $messages, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /**
     * @return array{consents: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function consents(CommerceScope $scope, int $limit = 50, int $offset = 0, string $status = ''): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $where = 'store_id = ? AND channel_id = ?';
        $params = [$scope->storeId, $scope->channelId];
        if ($status !== '') {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        $total = 0;
        $countStmt = Database::connection()->prepare('SELECT COUNT(*) FROM ext_sms_consents WHERE ' . $where);
        if ($countStmt instanceof \PDOStatement) {
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();
        }
        $consents = [];
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::CONSENT_COLUMNS . ' FROM ext_sms_consents WHERE ' . $where
            . ' ORDER BY updated_at DESC, id DESC LIMIT ? OFFSET ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([...$params, $limit, $offset]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $consents[] = $this->presentConsent(Arr::row($row));
                }
            }
        }
        return ['consents' => $consents, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /**
     * Re-attempt one failed / rate-limited / queued message. Consent
     * is re-checked (an opt-out since the first attempt wins), the
     * rate limit still applies, and attempts are capped.
     *
     * @return array<string, mixed>
     */
    public function retryMessage(CommerceScope $scope, string $messageId): array
    {
        $settings = $this->requireEnabledConfigured($scope);
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ' FROM ext_sms_messages WHERE id = ? AND store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Message lookup failed');
        }
        $stmt->execute([$messageId, $scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new \InvalidArgumentException('Message not found');
        }
        $row = Arr::row($row);
        if (!in_array(Arr::str($row, 'status'), ['failed', 'rate_limited', 'queued'], true)) {
            throw new \InvalidArgumentException('Only failed, rate-limited or queued messages can be retried');
        }
        if (Arr::int($row, 'attempts') >= self::MAX_ATTEMPTS) {
            throw new \InvalidArgumentException('Message has reached the maximum retry attempts');
        }
        if (Arr::str($row, 'event_type') === 'otp') {
            throw new \InvalidArgumentException('OTP messages cannot be retried; request a new code');
        }
        $phone = Arr::str($row, 'phone_e164');
        if (Arr::str($row, 'event_type') !== 'test') {
            $consent = $this->findConsent($scope, $phone);
            if ($consent === null || Arr::str($consent, 'status') !== 'opted_in') {
                throw new \InvalidArgumentException('sms consent required');
            }
        }
        if ($this->rateLimited($scope, $settings, $phone)) {
            throw new \DomainException('SMS rate limit exceeded for this phone');
        }
        return $this->attemptSend($scope, $settings, $row);
    }

    /**
     * Process due retries (next_retry_at in the past). Admin-triggered
     * in v1; wire to cron/scheduler for unattended operation.
     *
     * @return array{processed: int, sent: int, failed: int}
     */
    public function processDueRetries(CommerceScope $scope, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT id FROM ext_sms_messages WHERE store_id = ? AND channel_id = ? '
            . "AND status IN ('failed', 'queued') AND next_retry_at IS NOT NULL AND next_retry_at <= ? "
            . 'AND attempts < ? ORDER BY next_retry_at ASC LIMIT ?'
        );
        $ids = [];
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, date('Y-m-d H:i:s'), self::MAX_ATTEMPTS, $limit]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $ids[] = Arr::str(Arr::row($row), 'id');
                }
            }
        }
        $sent = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $result = $this->retryMessage($scope, $id);
                if (($result['status'] ?? '') === 'sent') {
                    $sent++;
                } else {
                    $failed++;
                }
            } catch (\Throwable) {
                $failed++;
            }
        }
        return ['processed' => count($ids), 'sent' => $sent, 'failed' => $failed];
    }

    // -- dispatch + providers -------------------------------------------------------

    /**
     * Create the delivery-log row (dedupe-safe) and attempt one send.
     * $storeBody=false for OTP: the rendered body is used for the
     * provider call only and never persisted.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function dispatch(
        CommerceScope $scope,
        array $settings,
        string $phone,
        string $eventType,
        string $locale,
        string $body,
        ?string $dedupeKey,
        ?string $orderId,
        ?string $customerId,
        bool $storeBody = true
    ): array {
        if ($dedupeKey !== null) {
            $existing = $this->findMessageByDedupe($dedupeKey);
            if ($existing !== null) {
                return $this->presentMessage($existing) + ['duplicate' => true];
            }
        }
        $now = date('Y-m-d H:i:s');
        $rateLimited = $this->rateLimited($scope, $settings, $phone);
        $id = Ids::new();
        try {
            Database::table('ext_sms_messages')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'order_id' => $orderId,
                'customer_id' => $customerId,
                'phone_e164' => $phone,
                'event_type' => $eventType,
                'locale' => $locale,
                'provider' => Arr::str($settings, 'provider', self::PROVIDER_FAKE),
                'status' => $rateLimited ? 'rate_limited' : 'queued',
                'body' => $storeBody ? $body : '',
                'dedupe_key' => $dedupeKey,
                'provider_message_id' => '',
                'attempts' => 0,
                'next_retry_at' => $rateLimited ? date('Y-m-d H:i:s', time() + 3600) : null,
                'last_error' => $rateLimited ? 'rate limit exceeded' : '',
                'sent_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            if ($dedupeKey !== null) {
                $existing = $this->findMessageByDedupe($dedupeKey);
                if ($existing !== null) {
                    return $this->presentMessage($existing) + ['duplicate' => true];
                }
            }
            throw new \RuntimeException('SMS message could not be recorded', 0, $exception);
        }
        $row = $this->findMessage($id);
        if ($row === null) {
            throw new \RuntimeException('SMS message could not be recorded');
        }
        if ($rateLimited) {
            return $this->presentMessage($row) + ['duplicate' => false];
        }
        // OTP retry is impossible by design (body not stored), so the
        // in-memory body is passed for this single attempt only.
        if (!$storeBody) {
            $row['_ephemeral_body'] = $body;
        }
        return $this->attemptSend($scope, $settings, $row) + ['duplicate' => false];
    }

    /**
     * One provider attempt against an existing log row; updates
     * status/attempts/backoff in place.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function attemptSend(CommerceScope $scope, array $settings, array $row): array
    {
        $attempts = Arr::int($row, 'attempts') + 1;
        $body = Arr::str($row, '_ephemeral_body') !== '' ? Arr::str($row, '_ephemeral_body') : Arr::str($row, 'body');
        $now = date('Y-m-d H:i:s');
        try {
            $providerMessageId = $this->sendViaProvider($scope, $settings, Arr::str($row, 'phone_e164'), $body, Arr::str($row, 'id'));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_sms_messages SET status = ?, provider = ?, provider_message_id = ?, attempts = ?, '
                . 'next_retry_at = NULL, last_error = ?, sent_at = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([
                    'sent', Arr::str($settings, 'provider', self::PROVIDER_FAKE), $providerMessageId,
                    $attempts, '', $now, $now, Arr::str($row, 'id'),
                ]);
            }
        } catch (\Throwable $exception) {
            $terminal = $attempts >= self::MAX_ATTEMPTS;
            $nextRetry = $terminal ? null : date('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** ($attempts - 1))));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_sms_messages SET status = ?, provider = ?, attempts = ?, next_retry_at = ?, '
                . 'last_error = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([
                    'failed', Arr::str($settings, 'provider', self::PROVIDER_FAKE), $attempts,
                    $nextRetry, substr($this->sanitizeError($exception->getMessage()), 0, 512), $now, Arr::str($row, 'id'),
                ]);
            }
        }
        $saved = $this->findMessage(Arr::str($row, 'id'));
        if ($saved === null) {
            throw new \RuntimeException('SMS message could not be recorded');
        }
        return $this->presentMessage($saved);
    }

    /**
     * Provider call. Returns the provider message id.
     * fake: deterministic, no network. twilio/vonage: live HTTP
     * contract, NOT live-verified (see class docblock).
     *
     * @param array<string, mixed> $settings
     */
    private function sendViaProvider(CommerceScope $scope, array $settings, string $phone, string $body, string $messageId): string
    {
        $provider = Arr::str($settings, 'provider', self::PROVIDER_FAKE);
        $sender = Arr::str($settings, 'sender_id');
        if ($provider === self::PROVIDER_FAKE) {
            return self::fakeMessageId($scope->storeId, $scope->channelId, $messageId, $phone);
        }
        if ($provider === self::PROVIDER_TWILIO) {
            $accountSid = Arr::str($settings, 'twilio_account_sid');
            $token = SecretBox::decrypt(Arr::str($settings, 'twilio_auth_token_enc'));
            $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($accountSid) . '/Messages.json';
            $form = http_build_query(self::twilioPayload($sender, $phone, $body));
            $response = $this->sendHttp('POST', $url, [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
                'Authorization' => 'Basic ' . base64_encode($accountSid . ':' . $token),
            ], $form);
            $this->assertProviderOk($response, 'twilio');
            $decoded = json_decode($response->body(), true);
            $sid = is_array($decoded) ? Arr::str(Arr::row($decoded), 'sid') : '';
            return $sid !== '' ? $sid : 'twilio_' . substr(hash('sha256', $messageId), 0, 24);
        }
        // Vonage (Nexmo) SMS API.
        $apiKey = SecretBox::decrypt(Arr::str($settings, 'vonage_api_key_enc'));
        $apiSecret = SecretBox::decrypt(Arr::str($settings, 'vonage_api_secret_enc'));
        $payload = self::vonagePayload($apiKey, $apiSecret, $sender, $phone, $body);
        $response = $this->sendHttp('POST', 'https://rest.nexmo.com/sms/json', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertProviderOk($response, 'vonage');
        $decoded = json_decode($response->body(), true);
        $messageIdOut = '';
        if (is_array($decoded)) {
            $messages = $decoded['messages'] ?? null;
            if (is_array($messages) && isset($messages[0]) && is_array($messages[0])) {
                $first = Arr::row($messages[0]);
                if (Arr::str($first, 'status') !== '' && Arr::str($first, 'status') !== '0') {
                    throw new \RuntimeException('vonage send failed with status ' . Arr::str($first, 'status'));
                }
                $messageIdOut = Arr::str($first, 'message-id');
            }
        }
        return $messageIdOut !== '' ? $messageIdOut : 'vonage_' . substr(hash('sha256', $messageId), 0, 24);
    }

    // -- payload mapping (public for contract tests) ---------------------------

    /** @return array<string, string> */
    public static function twilioPayload(string $sender, string $phone, string $body): array
    {
        return ['From' => $sender, 'To' => $phone, 'Body' => $body];
    }

    /** @return array<string, string> */
    public static function vonagePayload(string $apiKey, string $apiSecret, string $sender, string $phone, string $body): array
    {
        return [
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'from' => $sender,
            'to' => ltrim($phone, '+'),
            'text' => $body,
            'type' => 'unicode',
        ];
    }

    /** Deterministic sandbox id: same message row, same id, no network. */
    public static function fakeMessageId(string $storeId, string $channelId, string $messageId, string $phone): string
    {
        return 'fake_' . substr(hash('sha256', implode('|', [$storeId, $channelId, $messageId, $phone])), 0, 24);
    }

    public static function maskPhone(string $phone): string
    {
        if (strlen($phone) <= 7) {
            return '••••';
        }
        return substr($phone, 0, 3) . '•••••' . substr($phone, -3);
    }

    /**
     * Normalize to E.164. Accepts spaces/dashes/parentheses, a leading
     * 00 international prefix, or a national number starting with 0
     * when the merchant configured a default country code (+84 etc).
     */
    public function normalizePhone(string $phone, string $defaultCountryCode = ''): string
    {
        if (strlen($phone) > 32) {
            throw new \InvalidArgumentException('phone must be in E.164 format, for example +84901234567');
        }
        $clean = (string) preg_replace('/[\s\-().]/', '', trim($phone));
        if (str_starts_with($clean, '00')) {
            $clean = '+' . substr($clean, 2);
        } elseif (str_starts_with($clean, '0') && $defaultCountryCode !== '') {
            $clean = $defaultCountryCode . substr($clean, 1);
        }
        if (preg_match('/^\+[1-9]\d{7,14}$/', $clean) !== 1) {
            throw new \InvalidArgumentException('phone must be in E.164 format, for example +84901234567');
        }
        return $clean;
    }

    /**
     * @param non-empty-string $method
     * @param array<string, string> $headers
     */
    private function sendHttp(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize SMS provider request');
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body ?? '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => 8000,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
        ]);
        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($responseBody)) {
            throw new \RuntimeException('SMS provider request failed: ' . $error);
        }
        return new HttpResponse($status, $responseBody, '');
    }

    private function assertProviderOk(HttpResponse $response, string $provider): void
    {
        if ($response->status() >= 200 && $response->status() < 300) {
            return;
        }
        // Never include the provider response body: it can echo
        // request data. Status code only.
        throw new \RuntimeException($provider . ' send failed with status ' . (string) $response->status());
    }

    private function sanitizeError(string $message): string
    {
        // Defensive: strip anything that looks like a credential or a
        // full phone number from persisted errors.
        $clean = (string) preg_replace('/\+[1-9]\d{7,14}/', '+••••', $message);
        return (string) preg_replace('/(api_key|api_secret|auth_token|password|secret)=[^\s&]+/i', '$1=••••', $clean);
    }

    // -- rate limit ---------------------------------------------------------------

    /** @param array<string, mixed> $settings */
    private function rateLimited(CommerceScope $scope, array $settings, string $phone): bool
    {
        $perHour = max(1, Arr::int($settings, 'rate_limit_per_hour', 10));
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_sms_messages WHERE store_id = ? AND channel_id = ? AND phone_e164 = ? '
            . "AND status IN ('queued', 'sent', 'delivered', 'failed') AND created_at >= ?"
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $phone, date('Y-m-d H:i:s', time() - 3600)]);
            if ((int) $stmt->fetchColumn() >= $perHour) {
                return true;
            }
        }
        $dailyCap = max(1, Arr::int($settings, 'daily_cap', 1000));
        $dayStmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_sms_messages WHERE store_id = ? AND channel_id = ? '
            . "AND status IN ('queued', 'sent', 'delivered', 'failed') AND created_at >= ?"
        );
        if ($dayStmt instanceof \PDOStatement) {
            $dayStmt->execute([$scope->storeId, $scope->channelId, date('Y-m-d 00:00:00')]);
            if ((int) $dayStmt->fetchColumn() >= $dailyCap) {
                return true;
            }
        }
        return false;
    }

    // -- lookups ---------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_sms_settings WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? Arr::row($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findConsent(CommerceScope $scope, string $phone): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::CONSENT_COLUMNS . ' FROM ext_sms_consents '
            . 'WHERE store_id = ? AND channel_id = ? AND phone_e164 = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $phone]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? Arr::row($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findMessage(string $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ' FROM ext_sms_messages WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? Arr::row($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findMessageByDedupe(string $dedupeKey): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::MESSAGE_COLUMNS . ' FROM ext_sms_messages WHERE dedupe_key = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$dedupeKey]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? Arr::row($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findOrder(string $orderId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, number, customer_id, currency, grand_total_minor, minor_unit, state, store_id, channel_id '
            . 'FROM orders WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? Arr::row($row) : null;
    }

    private function orderIdForFulfillment(string $fulfillmentId): string
    {
        if ($fulfillmentId === '') {
            return '';
        }
        $stmt = Database::connection()->prepare(
            'SELECT order_id FROM fulfillment_orders WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return '';
        }
        $stmt->execute([$fulfillmentId]);
        $value = $stmt->fetchColumn();
        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $payload */
    private function trackingFor(array $payload): string
    {
        $packageId = Arr::str($payload, 'package_id');
        if ($packageId === '') {
            return '';
        }
        try {
            $stmt = Database::connection()->prepare('SELECT tracking FROM packages WHERE id = ? LIMIT 1');
            if (!$stmt instanceof \PDOStatement) {
                return '';
            }
            $stmt->execute([$packageId]);
            $value = $stmt->fetchColumn();
            return is_string($value) ? $value : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Consent resolution order: bound to this order, then the
     * checkout cart (guest flow), then the customer account.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function resolveConsent(CommerceScope $scope, array $order, array $payload): ?array
    {
        $candidates = [
            ['order_id', Arr::str($order, 'id')],
            ['cart_id', Arr::str($payload, 'cart_id')],
            ['customer_id', Arr::str($order, 'customer_id') !== '' ? Arr::str($order, 'customer_id') : Arr::str($payload, 'customer_id')],
        ];
        foreach ($candidates as [$column, $value]) {
            if ($value === '') {
                continue;
            }
            $stmt = Database::connection()->prepare(
                'SELECT ' . self::CONSENT_COLUMNS . ' FROM ext_sms_consents '
                . 'WHERE store_id = ? AND channel_id = ? AND ' . $column . ' = ? '
                . 'ORDER BY updated_at DESC, id DESC LIMIT 1'
            );
            if (!$stmt instanceof \PDOStatement) {
                continue;
            }
            $stmt->execute([$scope->storeId, $scope->channelId, $value]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return Arr::row($row);
            }
        }
        return null;
    }

    // -- settings helpers --------------------------------------------------------------

    /** @return array<string, mixed> */
    private function requireEnabledConfigured(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
            throw new \RuntimeException('SMS notifications are disabled for this scope');
        }
        if (!$this->isConfigured($row)) {
            throw new \RuntimeException('SMS provider is not fully configured');
        }
        return $row;
    }

    /** @param array<string, mixed> $row */
    private function isConfigured(array $row): bool
    {
        $provider = Arr::str($row, 'provider', self::PROVIDER_FAKE);
        if ($provider === self::PROVIDER_FAKE) {
            return true;
        }
        if (Arr::str($row, 'sender_id') === '') {
            return false;
        }
        if ($provider === self::PROVIDER_TWILIO) {
            return Arr::str($row, 'twilio_account_sid') !== ''
                && SecretBox::decrypt(Arr::str($row, 'twilio_auth_token_enc')) !== '';
        }
        return SecretBox::decrypt(Arr::str($row, 'vonage_api_key_enc')) !== ''
            && SecretBox::decrypt(Arr::str($row, 'vonage_api_secret_enc')) !== '';
    }

    /** @return array<string, bool> */
    private function defaultEvents(): array
    {
        $events = [];
        foreach (SmsTemplates::EVENTS as $event) {
            $events[$event] = true;
        }
        return $events;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, bool>
     */
    private function eventsOf(array $row): array
    {
        $events = $this->defaultEvents();
        $decoded = json_decode(Arr::str($row, 'events_json'), true);
        if (is_array($decoded)) {
            foreach ($events as $event => $default) {
                $value = $decoded[$event] ?? null;
                if (is_bool($value)) {
                    $events[$event] = $value;
                }
            }
        }
        return $events;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, array<string, string>>
     */
    private function templatesOf(array $row): array
    {
        $decoded = json_decode(Arr::str($row, 'templates_json'), true);
        return SmsTemplates::merged(is_array($decoded) ? Arr::row($decoded) : []);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function updateSettings(CommerceScope $scope, array $values, string $now): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_sms_settings SET enabled = ?, provider = ?, sender_id = ?, store_name = ?, '
            . 'default_country_code = ?, twilio_account_sid = ?, twilio_auth_token_enc = ?, '
            . 'vonage_api_key_enc = ?, vonage_api_secret_enc = ?, webhook_secret_enc = ?, events_json = ?, '
            . 'templates_json = ?, otp_enabled = ?, rate_limit_per_hour = ?, daily_cap = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('SMS settings could not be saved');
        }
        $stmt->execute([
            ($values['enabled'] ?? false) === true ? 1 : 0,
            Arr::str($values, 'provider'),
            Arr::str($values, 'sender_id'),
            Arr::str($values, 'store_name'),
            Arr::str($values, 'default_country_code'),
            Arr::str($values, 'twilio_account_sid'),
            Arr::str($values, 'twilio_auth_token_enc'),
            Arr::str($values, 'vonage_api_key_enc'),
            Arr::str($values, 'vonage_api_secret_enc'),
            Arr::str($values, 'webhook_secret_enc'),
            is_string($values['events_json'] ?? null) ? $values['events_json'] : null,
            is_string($values['templates_json'] ?? null) ? $values['templates_json'] : null,
            ($values['otp_enabled'] ?? false) === true ? 1 : 0,
            Arr::int($values, 'rate_limit_per_hour', 10),
            Arr::int($values, 'daily_cap', 1000),
            $now,
            $scope->storeId,
            $scope->channelId,
        ]);
    }

    // -- presentation ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'provider' => self::PROVIDER_FAKE,
            'sandbox' => true,
            'sender_id' => '',
            'store_name' => '',
            'default_country_code' => '',
            'twilio_account_sid' => '',
            'twilio_auth_token' => '',
            'has_twilio_auth_token' => false,
            'vonage_api_key' => '',
            'has_vonage_api_key' => false,
            'vonage_api_secret' => '',
            'has_vonage_api_secret' => false,
            'webhook_secret' => '',
            'has_webhook_secret' => false,
            'events' => $this->defaultEvents(),
            'templates' => SmsTemplates::defaults(),
            'otp_enabled' => false,
            'rate_limit_per_hour' => 10,
            'daily_cap' => 1000,
            'configured' => false,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'provider' => Arr::str($row, 'provider', self::PROVIDER_FAKE),
            'sandbox' => Arr::str($row, 'provider', self::PROVIDER_FAKE) === self::PROVIDER_FAKE,
            'sender_id' => Arr::str($row, 'sender_id'),
            'store_name' => Arr::str($row, 'store_name'),
            'default_country_code' => Arr::str($row, 'default_country_code'),
            'twilio_account_sid' => Arr::str($row, 'twilio_account_sid'),
            'twilio_auth_token' => SecretBox::mask(Arr::str($row, 'twilio_auth_token_enc')),
            'has_twilio_auth_token' => Arr::str($row, 'twilio_auth_token_enc') !== '',
            'vonage_api_key' => SecretBox::mask(Arr::str($row, 'vonage_api_key_enc')),
            'has_vonage_api_key' => Arr::str($row, 'vonage_api_key_enc') !== '',
            'vonage_api_secret' => SecretBox::mask(Arr::str($row, 'vonage_api_secret_enc')),
            'has_vonage_api_secret' => Arr::str($row, 'vonage_api_secret_enc') !== '',
            'webhook_secret' => SecretBox::mask(Arr::str($row, 'webhook_secret_enc')),
            'has_webhook_secret' => Arr::str($row, 'webhook_secret_enc') !== '',
            'events' => $this->eventsOf($row),
            'templates' => $this->templatesOf($row),
            'otp_enabled' => $this->boolValue($row['otp_enabled'] ?? null),
            'rate_limit_per_hour' => Arr::int($row, 'rate_limit_per_hour', 10),
            'daily_cap' => Arr::int($row, 'daily_cap', 1000),
            'configured' => $this->isConfigured($row),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentConsent(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'phone' => self::maskPhone(Arr::str($row, 'phone_e164')),
            'customer_id' => Arr::nullableStr($row, 'customer_id'),
            'locale' => Arr::str($row, 'locale', 'en'),
            'status' => Arr::str($row, 'status'),
            'source' => Arr::str($row, 'source'),
            'consent_at' => is_string($row['consent_at'] ?? null) ? $row['consent_at'] : null,
            'opt_out_at' => is_string($row['opt_out_at'] ?? null) ? $row['opt_out_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentMessage(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'order_id' => Arr::nullableStr($row, 'order_id'),
            'phone' => self::maskPhone(Arr::str($row, 'phone_e164')),
            'event_type' => Arr::str($row, 'event_type'),
            'locale' => Arr::str($row, 'locale', 'en'),
            'provider' => Arr::str($row, 'provider', self::PROVIDER_FAKE),
            'status' => Arr::str($row, 'status'),
            'body' => Arr::str($row, 'event_type') === 'otp' ? '' : Arr::str($row, 'body'),
            'provider_message_id' => Arr::str($row, 'provider_message_id'),
            'attempts' => Arr::int($row, 'attempts'),
            'next_retry_at' => is_string($row['next_retry_at'] ?? null) ? $row['next_retry_at'] : null,
            'last_error' => Arr::str($row, 'last_error'),
            'sent_at' => is_string($row['sent_at'] ?? null) ? $row['sent_at'] : null,
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
        ];
    }

    // -- field normalization -----------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $field, ?array $current, bool $default): bool
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? $this->boolValue($current[$field] ?? null) : $default;
        }
        $value = $data[$field];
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

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function providerField(array $data, ?array $current): string
    {
        if (!array_key_exists('provider', $data)) {
            return $current !== null ? Arr::str($current, 'provider', self::PROVIDER_FAKE) : self::PROVIDER_FAKE;
        }
        $value = $data['provider'];
        if (!is_string($value)
            || !in_array(strtolower(trim($value)), [self::PROVIDER_FAKE, self::PROVIDER_TWILIO, self::PROVIDER_VONAGE], true)) {
            throw new \InvalidArgumentException('provider must be fake, twilio or vonage');
        }
        return strtolower(trim($value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function senderField(array $data, ?array $current): string
    {
        $value = $this->textField($data, 'sender_id', $current, 32);
        if ($value === '') {
            return '';
        }
        // Alphanumeric sender IDs (max 11 chars per GSM rules) or an
        // E.164 number the provider owns.
        if (preg_match('/^\+[1-9]\d{7,14}$/', $value) === 1) {
            return $value;
        }
        if (preg_match('/^[A-Za-z0-9 ]{1,11}$/', $value) === 1 && preg_match('/[A-Za-z]/', $value) === 1) {
            return trim($value);
        }
        throw new \InvalidArgumentException('sender_id must be an alphanumeric sender ID (max 11 chars) or an E.164 number');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function countryCodeField(array $data, ?array $current): string
    {
        $value = $this->textField($data, 'default_country_code', $current, 8);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\+[1-9]\d{0,3}$/', $value) !== 1) {
            throw new \InvalidArgumentException('default_country_code must look like +84 or +1');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function textField(array $data, string $field, ?array $current, int $maxLength, string $pattern = ''): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $field) : '';
        }
        $value = $data[$field];
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException($field . ' must be at most ' . $maxLength . ' characters');
        }
        if ($pattern !== '' && preg_match($pattern, $value) !== 1) {
            throw new \InvalidArgumentException($field . ' has an invalid format');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function keyField(array $data, string $field, ?array $current, string $column): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $column) : '';
        }
        $value = $data[$field];
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if (SecretBox::isMaskedPlaceholder($value)) {
            return $current !== null ? Arr::str($current, $column) : '';
        }
        if (strlen($value) < 8 || strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' must be 8-512 characters');
        }
        return SecretBox::encrypt($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function intField(array $data, string $field, ?array $current, int $default, int $min, int $max): int
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::int($current, $field, $default) : $default;
        }
        $value = $data[$field];
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($field . ' must be an integer between ' . $min . ' and ' . $max);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function eventsField(array $data, ?array $current): ?string
    {
        if (!array_key_exists('events', $data)) {
            return $current !== null && Arr::str($current, 'events_json') !== ''
                ? Arr::str($current, 'events_json')
                : null;
        }
        $value = $data['events'];
        if (!is_array($value)) {
            throw new \InvalidArgumentException('events must be an object keyed by event name');
        }
        $events = $this->defaultEvents();
        foreach ($value as $event => $enabled) {
            if (!is_string($event) || !array_key_exists($event, $events)) {
                throw new \InvalidArgumentException('events contains an unknown event: ' . (string) $event);
            }
            if (!is_bool($enabled)) {
                throw new \InvalidArgumentException('events.' . $event . ' must be a boolean');
            }
            $events[$event] = $enabled;
        }
        return json_encode($events, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function templatesField(array $data, ?array $current): ?string
    {
        if (!array_key_exists('templates', $data)) {
            return $current !== null && Arr::str($current, 'templates_json') !== ''
                ? Arr::str($current, 'templates_json')
                : null;
        }
        $value = $data['templates'];
        if (!is_array($value)) {
            throw new \InvalidArgumentException('templates must be an object keyed by event name');
        }
        $clean = SmsTemplates::validateOverrides(Arr::row($value));
        return $clean === [] ? null : json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function normalizeLocale(string $locale): string
    {
        $locale = strtolower(trim($locale));
        return in_array($locale, SmsTemplates::LOCALES, true) ? $locale : 'en';
    }

    private function normalizeSource(string $source): string
    {
        $source = trim($source) === '' ? 'checkout' : substr(trim($source), 0, 32);
        if (preg_match('/^[A-Za-z0-9_-]+$/', $source) !== 1) {
            throw new \InvalidArgumentException('source is invalid');
        }
        return $source;
    }

    /** @param array<string, mixed> $order */
    private function minorUnit(array $order, string $currency): int
    {
        $stored = Arr::int($order, 'minor_unit');
        if ($stored > 0) {
            return min(3, $stored);
        }
        return in_array($currency, ['VND', 'JPY'], true) ? 0 : 2;
    }

    private function formatMoney(int $minor, string $currency, int $minorUnit): string
    {
        $major = $minor / (10 ** $minorUnit);
        return number_format($major, $minorUnit, '.', ',') . ' ' . $currency;
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }
}
