<?php

declare(strict_types=1);

namespace App\Extensions\Siro\EmailMarketingSync;

use App\Modules\Consent\Application\ConsentService;
use App\Repositories\ConsentRecordRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;

/**
     * Email marketing sync (Klaviyo / Mailchimp) scoped by store/channel.
 *
     * This complements — never duplicates — core marketing automation and the
     * Email Capture Popup plugin: capture/consent stay where they are, this
     * plugin only mirrors consented subscribers and commerce events to the
     * merchant's external email platform.
 *
     * Consent/GDPR rules enforced here:
     *  - A subscriber is synced ONLY with marketing consent: either the core
     *    ConsentService confirms it (customer preference / session ledger),
     *    the email-capture row carries consented_at, or the subscribe call
     *    carries an explicit marketing_consent=true opt-in that we record
     *    with a timestamp. No consent, no sync, no stored profile.
     *  - Events (placed order / viewed product) sync only for subscribers
     *    already consented in this scope.
     *  - An unsubscribe webhook (shared-secret authenticated) marks the
     *    subscriber unsubscribed locally; later syncs skip them until a
     *    fresh explicit opt-in arrives.
 *
     * Provider keys are stored encrypted (SecretBox) and returned masked.
     * The transport closure mirrors the search plugin so tests inject a
     * fake; no live provider call happens in tests.
     */
final class EmailMarketingSyncService
{
    public const PROVIDER_KLAVIYO = 'klaviyo';
    public const PROVIDER_MAILCHIMP = 'mailchimp';
    public const EVENT_PLACED_ORDER = 'placed_order';
    public const EVENT_VIEWED_PRODUCT = 'viewed_product';
    public const MAX_SYNC_BATCH = 500;

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, provider, klaviyo_api_key_enc, '
        . 'klaviyo_list_id, mailchimp_api_key_enc, mailchimp_audience_id, mailchimp_server_prefix, '
        . 'double_opt_in, webhook_secret_enc, created_at, updated_at';

    private const SUBSCRIBER_COLUMNS = 'id, store_id, channel_id, email, provider, status, source, '
        . 'consent_at, last_synced_at, last_error, created_at, updated_at';

    /** @var \Closure(string, string, array<string, string>, ?string): HttpResponse|null */
    private readonly ?\Closure $transport;
    private readonly ConsentService $consent;

    /** @param \Closure(string, string, array<string, string>, ?string): HttpResponse|null $transport */
    public function __construct(?\Closure $transport = null, ?ConsentService $consent = null)
    {
        $this->transport = $transport;
        $this->consent = $consent ?? new ConsentService(new ConsentRecordRepository());
        class_exists(\Siro\Core\Http::class);
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * Idempotent upsert; missing fields and masked key placeholders keep
     * current values, empty string clears a key/field explicitly.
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
            'klaviyo_api_key_enc' => $this->keyField($data, 'klaviyo_api_key', $current, 'klaviyo_api_key_enc'),
            'klaviyo_list_id' => $this->textField($data, 'klaviyo_list_id', $current, '/^[A-Za-z0-9_-]{1,64}$/', 'klaviyo_list_id must be 1-64 letters, digits, dashes or underscores'),
            'mailchimp_api_key_enc' => $this->keyField($data, 'mailchimp_api_key', $current, 'mailchimp_api_key_enc'),
            'mailchimp_audience_id' => $this->textField($data, 'mailchimp_audience_id', $current, '/^[A-Za-z0-9_-]{1,64}$/', 'mailchimp_audience_id must be 1-64 letters, digits, dashes or underscores'),
            'mailchimp_server_prefix' => $this->textField($data, 'mailchimp_server_prefix', $current, '/^[a-z]{2}\d{1,3}$/', 'mailchimp_server_prefix must look like us1 or eu12'),
            'double_opt_in' => $this->boolField($data, 'double_opt_in', $current, true),
            'webhook_secret_enc' => $this->keyField($data, 'webhook_secret', $current, 'webhook_secret_enc'),
        ];

        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $this->updateSettings($scope, $values, $now);
        } else {
            try {
                Database::table('ext_email_marketing_sync')->insert(array_merge($values, [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'double_opt_in' => $values['double_opt_in'] ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Email marketing settings could not be saved', 0, $exception);
                }
                $this->updateSettings($scope, $values, $now);
            }
        }

        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Email marketing settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $row = $this->findSettings($scope);
        $counts = ['pending' => 0, 'subscribed' => 0, 'unsubscribed' => 0, 'failed' => 0];
        $stmt = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM ext_email_marketing_subscribers '
            . 'WHERE store_id = ? AND channel_id = ? GROUP BY status'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $countRow) {
                if (!is_array($countRow)) {
                    continue;
                }
                $countRow = $this->cleanRow($countRow);
                if (array_key_exists(Arr::str($countRow, 'status'), $counts)) {
                    $counts[Arr::str($countRow, 'status')] = Arr::int($countRow, 'total');
                }
            }
        }
        $events = 0;
        $eventStmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_email_marketing_events WHERE store_id = ? AND channel_id = ?'
        );
        if ($eventStmt instanceof \PDOStatement) {
            $eventStmt->execute([$scope->storeId, $scope->channelId]);
            $events = (int) $eventStmt->fetchColumn();
        }
        return [
            'enabled' => $settings['enabled'],
            'provider' => $settings['provider'],
            'configured' => $row !== null && $this->isConfigured($row),
            'double_opt_in' => $settings['double_opt_in'],
            'subscribers' => $counts,
            'events_synced' => $events,
        ];
    }

    /**
     * Sync one subscriber to the configured provider. Consent is
     * mandatory (see class docblock). Re-subscribing an already synced
     * email is idempotent and makes no provider call; a previously
     * unsubscribed email needs a fresh explicit opt-in.
     *
     * @return array<string, mixed>
     */
    public function subscribe(
        CommerceScope $scope,
        string $email,
        string $source = 'manual',
        bool $explicitConsent = false,
        ?string $customerId = null,
        ?string $sessionId = null
    ): array {
        $settings = $this->requireConfigured($scope);
        $email = $this->normalizeEmail($email);
        $source = $this->normalizeSource($source);
        $provider = Arr::str($settings, 'provider');

        $existing = $this->findSubscriber($scope, $email, $provider);
        if ($existing !== null
            && in_array(Arr::str($existing, 'status'), ['subscribed', 'pending'], true)
            && Arr::str($existing, 'consent_at') !== '') {
            return $this->presentSubscriber($existing) + ['already_synced' => true];
        }
        if ($existing !== null && Arr::str($existing, 'status') === 'unsubscribed' && !$explicitConsent) {
            throw new \InvalidArgumentException('marketing consent required: subscriber previously unsubscribed');
        }
        if (!$this->hasConsent($explicitConsent, $customerId, $sessionId)) {
            throw new \InvalidArgumentException('marketing consent required');
        }

        $now = date('Y-m-d H:i:s');
        $doubleOptIn = $this->boolValue($settings['double_opt_in'] ?? null);
        $status = $doubleOptIn ? 'pending' : 'subscribed';
        $error = '';
        try {
            $this->pushSubscriber($settings, $email, $source, $doubleOptIn);
        } catch (\Throwable $exception) {
            $status = 'failed';
            $error = substr($exception->getMessage(), 0, 512);
        }

        $row = $this->upsertSubscriber($scope, $email, $provider, $status, $source, $now, $error);
        return $this->presentSubscriber($row) + ['already_synced' => false];
    }

    /**
     * Bulk-sync consented email-capture subscribers in scope. Rows
     * without consented_at are never touched. When the capture plugin
     * table is absent the result reports capture_available=false.
     *
     * @return array{capture_available: bool, synced: int, skipped: int, failed: int}
     */
    public function syncFromEmailCapture(CommerceScope $scope, int $limit = 100): array
    {
        $settings = $this->requireConfigured($scope);
        $limit = max(1, min(self::MAX_SYNC_BATCH, $limit));
        try {
            $stmt = Database::connection()->prepare(
                'SELECT email, source FROM ext_email_capture_subscribers '
                . 'WHERE store_id = ? AND channel_id = ? AND consented_at IS NOT NULL '
                . 'ORDER BY created_at ASC, id ASC LIMIT ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                return ['capture_available' => false, 'synced' => 0, 'skipped' => 0, 'failed' => 0];
            }
            $stmt->execute([$scope->storeId, $scope->channelId, $limit]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return ['capture_available' => false, 'synced' => 0, 'skipped' => 0, 'failed' => 0];
        }

        $synced = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($rows as $captureRow) {
            if (!is_array($captureRow)) {
                continue;
            }
            $email = Arr::str($this->cleanRow($captureRow), 'email');
            $existing = $this->findSubscriber($scope, $email, Arr::str($settings, 'provider'));
            if ($existing !== null && in_array(Arr::str($existing, 'status'), ['subscribed', 'pending', 'unsubscribed'], true)) {
                $skipped++;
                continue;
            }
            // consented_at on the capture row is the recorded opt-in.
            $result = $this->subscribe($scope, $email, 'email_capture', true);
            if (($result['status'] ?? '') === 'failed') {
                $failed++;
            } else {
                $synced++;
            }
        }
        return ['capture_available' => true, 'synced' => $synced, 'skipped' => $skipped, 'failed' => $failed];
    }

    /**
     * Sync a commerce event for an already-consented subscriber.
     * Properties are passed through after scalar filtering; value is
     * sent in major units to Klaviyo and kept as minor units in
     * properties for both providers.
     *
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    public function trackEvent(
        CommerceScope $scope,
        string $email,
        string $eventType,
        array $properties = [],
        ?int $valueMinor = null,
        string $currency = ''
    ): array {
        $settings = $this->requireConfigured($scope);
        $email = $this->normalizeEmail($email);
        if (!in_array($eventType, [self::EVENT_PLACED_ORDER, self::EVENT_VIEWED_PRODUCT], true)) {
            throw new \InvalidArgumentException('event_type must be placed_order or viewed_product');
        }
        $provider = Arr::str($settings, 'provider');
        $subscriber = $this->findSubscriber($scope, $email, $provider);
        if ($subscriber === null
            || !in_array(Arr::str($subscriber, 'status'), ['subscribed', 'pending'], true)
            || Arr::str($subscriber, 'consent_at') === '') {
            throw new \InvalidArgumentException('marketing consent required: no consented subscriber for this email');
        }

        $cleanProperties = $this->cleanProperties($properties);
        if ($valueMinor !== null) {
            $cleanProperties['value_minor'] = $valueMinor;
        }
        if ($currency !== '') {
            $cleanProperties['currency'] = strtoupper(substr(trim($currency), 0, 3));
        }

        $status = 'sent';
        $error = '';
        try {
            $this->pushEvent($settings, $email, $eventType, $cleanProperties, $valueMinor);
        } catch (\Throwable $exception) {
            $status = 'failed';
            $error = substr($exception->getMessage(), 0, 512);
        }

        $id = Ids::new();
        Database::table('ext_email_marketing_events')->insert([
            'id' => $id,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'email' => $email,
            'provider' => $provider,
            'event_type' => $eventType,
            'status' => $status,
            'last_error' => $error,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return [
            'id' => $id,
            'email' => $email,
            'provider' => $provider,
            'event_type' => $eventType,
            'status' => $status,
            'error' => $error,
        ];
    }

    /**
     * Provider unsubscribe webhook contract: the caller presents the
     * shared secret configured in settings (X-Webhook-Secret header).
     * Marks/creates a local tombstone so future syncs skip the email.
     * No provider call is made — the event originated at the provider.
     *
     * @return array<string, mixed>
     */
    public function unsubscribeWebhook(CommerceScope $scope, string $email, string $presentedSecret): array
    {
        $settings = $this->findSettings($scope);
        if ($settings === null) {
            throw new \RuntimeException('Email marketing sync is not configured for this scope');
        }
        $secret = SecretBox::decrypt(Arr::str($settings, 'webhook_secret_enc'));
        if ($secret === '') {
            throw new \RuntimeException('Webhook secret is not configured');
        }
        if ($presentedSecret === '' || !hash_equals($secret, $presentedSecret)) {
            throw new \DomainException('Invalid webhook secret');
        }
        $email = $this->normalizeEmail($email);
        $provider = Arr::str($settings, 'provider');
        $existing = $this->findSubscriber($scope, $email, $provider);
        $consentAt = $existing !== null && Arr::str($existing, 'consent_at') !== ''
            ? Arr::str($existing, 'consent_at')
            : null;
        $row = $this->upsertSubscriber($scope, $email, $provider, 'unsubscribed', 'webhook', $consentAt, '');
        return $this->presentSubscriber($row);
    }

    /**
     * Admin-initiated unsubscribe: tells the provider, then marks the
     * local row unsubscribed. Provider failure keeps the local status
     * and surfaces the error instead of pretending success.
     *
     * @return array<string, mixed>
     */
    public function unsubscribe(CommerceScope $scope, string $email): array
    {
        $settings = $this->requireConfigured($scope);
        $email = $this->normalizeEmail($email);
        $provider = Arr::str($settings, 'provider');
        $existing = $this->findSubscriber($scope, $email, $provider);
        if ($existing === null) {
            throw new \InvalidArgumentException('No subscriber found for this email');
        }
        $this->pushUnsubscribe($settings, $email);
        $consentAt = Arr::str($existing, 'consent_at') !== '' ? Arr::str($existing, 'consent_at') : null;
        $row = $this->upsertSubscriber($scope, $email, $provider, 'unsubscribed', Arr::str($existing, 'source'), $consentAt, '');
        return $this->presentSubscriber($row);
    }

    // -- payload mapping (public for contract tests) ----------------------

    /** @return array<string, mixed> */
    public function klaviyoSubscribePayload(string $listId, string $email, string $source): array
    {
        return [
            'data' => [
                'type' => 'profile-subscription-bulk-create-job',
                'attributes' => [
                    'custom_source' => $source,
                    'subscriptions' => [[
                        'channels' => ['email' => ['MARKETING']],
                        'profile' => ['data' => ['type' => 'profile', 'attributes' => ['email' => $email]]],
                    ]],
                ],
                'relationships' => [
                    'list' => ['data' => ['type' => 'list', 'id' => $listId]],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function mailchimpMemberPayload(string $email, bool $doubleOptIn): array
    {
        $status = $doubleOptIn ? 'pending' : 'subscribed';
        return [
            'email_address' => $email,
            'status_if_new' => $status,
            'status' => $status,
            'marketing_permissions' => [],
        ];
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    public function klaviyoEventPayload(string $email, string $eventType, array $properties, ?int $valueMinor): array
    {
        $attributes = [
            'properties' => $properties,
            'metric' => ['data' => ['type' => 'metric', 'attributes' => ['name' => $this->metricName($eventType)]]],
            'profile' => ['data' => ['type' => 'profile', 'attributes' => ['email' => $email]]],
        ];
        if ($valueMinor !== null) {
            $attributes['value'] = $valueMinor / 100;
        }
        return ['data' => ['type' => 'event', 'attributes' => $attributes]];
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    public function mailchimpEventPayload(string $eventType, array $properties): array
    {
        return ['name' => $eventType, 'properties' => $properties];
    }

    public function mailchimpMemberHash(string $email): string
    {
        return md5(strtolower(trim($email)));
    }

    private function metricName(string $eventType): string
    {
        return $eventType === self::EVENT_PLACED_ORDER ? 'Placed Order' : 'Viewed Product';
    }

    // -- provider calls -----------------------------------------------------

    /** @param array<string, mixed> $settings */
    private function pushSubscriber(array $settings, string $email, string $source, bool $doubleOptIn): void
    {
        if (Arr::str($settings, 'provider') === self::PROVIDER_MAILCHIMP) {
            $url = $this->mailchimpBase($settings) . '/lists/'
                . rawurlencode(Arr::str($settings, 'mailchimp_audience_id'))
                . '/members/' . $this->mailchimpMemberHash($email);
            $body = json_encode($this->mailchimpMemberPayload($email, $doubleOptIn), JSON_THROW_ON_ERROR);
            $this->assertOk($this->send('PUT', $url, $this->mailchimpHeaders($settings), $body), 'mailchimp subscribe');
            return;
        }
        // Klaviyo double opt-in is a list-level setting in Klaviyo itself;
        // the local row still records pending until the profile confirms.
        $payload = $this->klaviyoSubscribePayload(Arr::str($settings, 'klaviyo_list_id'), $email, $source);
        $this->assertOk(
            $this->send('POST', 'https://a.klaviyo.com/api/profile-subscription-bulk-create-jobs/', $this->klaviyoHeaders($settings), json_encode($payload, JSON_THROW_ON_ERROR)),
            'klaviyo subscribe'
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $properties
     */
    private function pushEvent(array $settings, string $email, string $eventType, array $properties, ?int $valueMinor): void
    {
        if (Arr::str($settings, 'provider') === self::PROVIDER_MAILCHIMP) {
            $url = $this->mailchimpBase($settings) . '/lists/'
                . rawurlencode(Arr::str($settings, 'mailchimp_audience_id'))
                . '/members/' . $this->mailchimpMemberHash($email) . '/events';
            $body = json_encode($this->mailchimpEventPayload($eventType, $properties), JSON_THROW_ON_ERROR);
            $this->assertOk($this->send('POST', $url, $this->mailchimpHeaders($settings), $body), 'mailchimp event');
            return;
        }
        $payload = $this->klaviyoEventPayload($email, $eventType, $properties, $valueMinor);
        $this->assertOk(
            $this->send('POST', 'https://a.klaviyo.com/api/events/', $this->klaviyoHeaders($settings), json_encode($payload, JSON_THROW_ON_ERROR)),
            'klaviyo event'
        );
    }

    /** @param array<string, mixed> $settings */
    private function pushUnsubscribe(array $settings, string $email): void
    {
        if (Arr::str($settings, 'provider') === self::PROVIDER_MAILCHIMP) {
            $url = $this->mailchimpBase($settings) . '/lists/'
                . rawurlencode(Arr::str($settings, 'mailchimp_audience_id'))
                . '/members/' . $this->mailchimpMemberHash($email);
            $this->assertOk(
                $this->send('PATCH', $url, $this->mailchimpHeaders($settings), json_encode(['status' => 'unsubscribed'], JSON_THROW_ON_ERROR)),
                'mailchimp unsubscribe'
            );
            return;
        }
        $payload = [
            'data' => [
                'type' => 'profile-suppression-bulk-create-job',
                'attributes' => [
                    'suppressions' => [[
                        'profile' => ['data' => ['type' => 'profile', 'attributes' => ['email' => $email]]],
                    ]],
                ],
            ],
        ];
        $this->assertOk(
            $this->send('POST', 'https://a.klaviyo.com/api/profile-suppression-bulk-create-jobs/', $this->klaviyoHeaders($settings), json_encode($payload, JSON_THROW_ON_ERROR)),
            'klaviyo unsubscribe'
        );
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private function klaviyoHeaders(array $settings): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Klaviyo-API-Key ' . SecretBox::decrypt(Arr::str($settings, 'klaviyo_api_key_enc')),
            'revision' => '2024-10-15',
        ];
    }

    /** @param array<string, mixed> $settings */
    private function mailchimpBase(array $settings): string
    {
        return 'https://' . Arr::str($settings, 'mailchimp_server_prefix') . '.api.mailchimp.com/3.0';
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private function mailchimpHeaders(array $settings): array
    {
        $key = SecretBox::decrypt(Arr::str($settings, 'mailchimp_api_key_enc'));
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Basic ' . base64_encode('siro:' . $key),
        ];
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }
        if ($method === '') {
            throw new \RuntimeException('HTTP method is required');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize email marketing request');
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body ?? '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
        ]);
        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($responseBody)) {
            throw new \RuntimeException('Email marketing request failed: ' . $error);
        }
        return new HttpResponse($status, $responseBody, '');
    }

    private function assertOk(HttpResponse $response, string $action): void
    {
        if ($response->status() >= 200 && $response->status() < 300) {
            return;
        }
        throw new \RuntimeException($action . ' failed with status ' . (string) $response->status());
    }

    // -- consent + normalization ---------------------------------------------

    private function hasConsent(bool $explicitConsent, ?string $customerId, ?string $sessionId): bool
    {
        if ($customerId !== null && trim($customerId) !== '') {
            return $this->consent->hasMarketingConsent(trim($customerId));
        }
        if ($sessionId !== null && trim($sessionId) !== '') {
            return $this->consent->hasMarketingConsent(null, trim($sessionId));
        }
        return $explicitConsent;
    }

    private function normalizeEmail(string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('email is invalid');
        }
        return $email;
    }

    private function normalizeSource(string $source): string
    {
        $source = trim($source) === '' ? 'manual' : substr(trim($source), 0, 32);
        if (preg_match('/^[A-Za-z0-9_-]+$/', $source) !== 1) {
            throw new \InvalidArgumentException('source is invalid');
        }
        return $source;
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private function cleanProperties(array $properties): array
    {
        $clean = [];
        foreach ($properties as $key => $value) {
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $key) !== 1) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $clean[$key] = is_string($value) ? substr($value, 0, 512) : $value;
            }
        }
        return array_slice($clean, 0, 50, true);
    }

    // -- persistence ----------------------------------------------------------

    /** @return array<string, mixed> */
    private function requireConfigured(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
            throw new \RuntimeException('Email marketing sync is disabled for this scope');
        }
        if (!$this->isConfigured($row)) {
            throw new \RuntimeException('Email marketing provider is not fully configured');
        }
        return $row;
    }

    /** @param array<string, mixed> $row */
    private function isConfigured(array $row): bool
    {
        if (Arr::str($row, 'provider') === self::PROVIDER_MAILCHIMP) {
            return Arr::str($row, 'mailchimp_audience_id') !== ''
                && Arr::str($row, 'mailchimp_server_prefix') !== ''
                && SecretBox::decrypt(Arr::str($row, 'mailchimp_api_key_enc')) !== '';
        }
        return Arr::str($row, 'klaviyo_list_id') !== ''
            && SecretBox::decrypt(Arr::str($row, 'klaviyo_api_key_enc')) !== '';
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_email_marketing_sync WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findSubscriber(CommerceScope $scope, string $email, string $provider): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SUBSCRIBER_COLUMNS . ' FROM ext_email_marketing_subscribers '
            . 'WHERE store_id = ? AND channel_id = ? AND email = ? AND provider = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $email, $provider]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed> */
    private function upsertSubscriber(
        CommerceScope $scope,
        string $email,
        string $provider,
        string $status,
        string $source,
        ?string $consentAt,
        string $error
    ): array {
        $now = date('Y-m-d H:i:s');
        $existing = $this->findSubscriber($scope, $email, $provider);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_email_marketing_subscribers SET status = ?, source = ?, consent_at = ?, '
                . 'last_synced_at = ?, last_error = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$status, $source, $consentAt, $now, $error, $now, Arr::str($existing, 'id')]);
            }
        } else {
            try {
                Database::table('ext_email_marketing_subscribers')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'email' => $email,
                    'provider' => $provider,
                    'status' => $status,
                    'source' => $source,
                    'consent_at' => $consentAt,
                    'last_synced_at' => $now,
                    'last_error' => $error,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSubscriber($scope, $email, $provider) === null) {
                    throw new \RuntimeException('Subscriber could not be saved', 0, $exception);
                }
                return $this->upsertSubscriber($scope, $email, $provider, $status, $source, $consentAt, $error);
            }
        }
        $saved = $this->findSubscriber($scope, $email, $provider);
        if ($saved === null) {
            throw new \RuntimeException('Subscriber could not be saved');
        }
        return $saved;
    }

    /** @param array<string, mixed> $values */
    private function updateSettings(CommerceScope $scope, array $values, string $now): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_email_marketing_sync SET enabled = ?, provider = ?, klaviyo_api_key_enc = ?, '
            . 'klaviyo_list_id = ?, mailchimp_api_key_enc = ?, mailchimp_audience_id = ?, '
            . 'mailchimp_server_prefix = ?, double_opt_in = ?, webhook_secret_enc = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Email marketing settings could not be saved');
        }
        $stmt->execute([
            ($values['enabled'] ?? false) === true ? 1 : 0,
            Arr::str($values, 'provider'),
            Arr::str($values, 'klaviyo_api_key_enc'),
            Arr::str($values, 'klaviyo_list_id'),
            Arr::str($values, 'mailchimp_api_key_enc'),
            Arr::str($values, 'mailchimp_audience_id'),
            Arr::str($values, 'mailchimp_server_prefix'),
            ($values['double_opt_in'] ?? true) === true ? 1 : 0,
            Arr::str($values, 'webhook_secret_enc'),
            $now,
            $scope->storeId,
            $scope->channelId,
        ]);
    }

    /**
     * @param array<int|string, mixed> $row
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

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'provider' => self::PROVIDER_KLAVIYO,
            'klaviyo_api_key' => '',
            'has_klaviyo_api_key' => false,
            'klaviyo_list_id' => '',
            'mailchimp_api_key' => '',
            'has_mailchimp_api_key' => false,
            'mailchimp_audience_id' => '',
            'mailchimp_server_prefix' => '',
            'double_opt_in' => true,
            'webhook_secret' => '',
            'has_webhook_secret' => false,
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
            'provider' => Arr::str($row, 'provider'),
            'klaviyo_api_key' => SecretBox::mask(Arr::str($row, 'klaviyo_api_key_enc')),
            'has_klaviyo_api_key' => Arr::str($row, 'klaviyo_api_key_enc') !== '',
            'klaviyo_list_id' => Arr::str($row, 'klaviyo_list_id'),
            'mailchimp_api_key' => SecretBox::mask(Arr::str($row, 'mailchimp_api_key_enc')),
            'has_mailchimp_api_key' => Arr::str($row, 'mailchimp_api_key_enc') !== '',
            'mailchimp_audience_id' => Arr::str($row, 'mailchimp_audience_id'),
            'mailchimp_server_prefix' => Arr::str($row, 'mailchimp_server_prefix'),
            'double_opt_in' => $this->boolValue($row['double_opt_in'] ?? null),
            'webhook_secret' => SecretBox::mask(Arr::str($row, 'webhook_secret_enc')),
            'has_webhook_secret' => Arr::str($row, 'webhook_secret_enc') !== '',
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSubscriber(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'email' => Arr::str($row, 'email'),
            'provider' => Arr::str($row, 'provider'),
            'status' => Arr::str($row, 'status'),
            'source' => Arr::str($row, 'source'),
            'consent_at' => is_string($row['consent_at'] ?? null) ? $row['consent_at'] : null,
            'last_synced_at' => is_string($row['last_synced_at'] ?? null) ? $row['last_synced_at'] : null,
            'last_error' => Arr::str($row, 'last_error'),
        ];
    }

    // -- field normalization ---------------------------------------------------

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
            return $current !== null ? Arr::str($current, 'provider') : self::PROVIDER_KLAVIYO;
        }
        $value = $data['provider'];
        if (!is_string($value) || !in_array(strtolower(trim($value)), [self::PROVIDER_KLAVIYO, self::PROVIDER_MAILCHIMP], true)) {
            throw new \InvalidArgumentException('provider must be klaviyo or mailchimp');
        }
        return strtolower(trim($value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function textField(array $data, string $field, ?array $current, string $pattern, string $message): string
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
        if (preg_match($pattern, $value) !== 1) {
            throw new \InvalidArgumentException($message);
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
