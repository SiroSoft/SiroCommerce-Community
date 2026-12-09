<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShippoShipping;

use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped Shippo multi-carrier shipping: settings with an
 * encrypted API token, rate quote, label purchase, label refund/cancel,
 * tracking lookup and tracking webhooks.
 *
 * Transport selection: with a stored token the HTTP transport talks to
 * api.goshippo.com (NOT live-verified yet — verify with a Shippo test
 * token first); without one the deterministic fake transport answers with
 * `source: fake` so wiring and UX can be exercised offline. Credentials
 * are encrypted at rest (SecretBox) and NEVER returned in full — API
 * responses carry only a masked form (`••••last4`) and a `*_set` flag.
 * Sending the masked value (or omitting the field) keeps the stored
 * secret; `clear_credentials: true` wipes token + webhook secret.
 *
 * Mode guard: a `shippo_test_…` token only saves in test mode and a
 * `shippo_live_…` token only in live mode, so a live token cannot be
 * pasted into a test configuration by mistake (or vice versa).
 */
final class ShippoService
{
    /** @var list<string> carriers offered by the fake catalog / settings filter */
    public const CARRIERS = ['usps', 'ups', 'fedex', 'dhl_express'];

    /** @var array<string, string> */
    public const CARRIER_LABELS = [
        'usps' => 'USPS',
        'ups' => 'UPS',
        'fedex' => 'FedEx',
        'dhl_express' => 'DHL Express',
    ];

    /** @var list<string> */
    public const LABEL_FILE_TYPES = ['PDF', 'PDF_4X6', 'PNG', 'ZPLII'];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, mode, api_token_enc, webhook_secret_enc, '
        . 'origin_name, origin_street1, origin_city, origin_state, origin_postal_code, origin_country, '
        . 'origin_phone, origin_email, carriers_json, label_file_type, created_at, updated_at';

    private const SHIPMENT_COLUMNS = 'id, store_id, channel_id, order_ref, shippo_shipment_id, shippo_rate_id, '
        . 'shippo_transaction_id, carrier, service, service_label, tracking_number, tracking_status, label_url, '
        . 'destination_country, destination_postal_code, status, refund_status, amount_minor, currency, source, '
        . 'mode, created_at, updated_at';

    /**
     * @param ShippoTransport|null $transportOverride test seam; null = pick
     *        fake vs HTTP from the stored token on every call.
     */
    public function __construct(private readonly ?ShippoTransport $transportOverride = null)
    {
    }

    // -------------------------------------------------------------- settings

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        return $this->present($row) + [
            'live_verified' => false,
            'transport' => $this->transportName($row),
            'available_carriers' => $this->carrierList($this->decodeCarriers($row)),
            'webhook_path' => '/api/ext/siro/shippo-shipping/webhook/' . $scope->storeId . '/' . $scope->channelId,
        ];
    }

    /**
     * Idempotent partial upsert of the single settings row for the scope.
     * Missing fields keep current values.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $base = $current ?? $this->defaults($scope);

        $enabled = array_key_exists('enabled', $data)
            ? $this->normalizeBool($data['enabled'], 'enabled')
            : $this->boolValue($base['enabled'] ?? null);
        $mode = array_key_exists('mode', $data)
            ? $this->normalizeMode($data['mode'])
            : $this->stringValue($base['mode'] ?? 'test');
        $labelFileType = array_key_exists('label_file_type', $data)
            ? $this->normalizeLabelFileType($data['label_file_type'])
            : $this->stringValue($base['label_file_type'] ?? 'PDF');
        $carriers = array_key_exists('carriers', $data)
            ? $this->normalizeCarriers($data['carriers'])
            : $this->decodeCarriers($base);

        $clear = ($data['clear_credentials'] ?? null) === true;
        $apiTokenEnc = $clear ? '' : $this->normalizeCredential(
            $data,
            'api_token',
            $this->stringValue($base['api_token_enc'] ?? ''),
        );
        $webhookSecretEnc = $clear ? '' : $this->normalizeCredential(
            $data,
            'webhook_secret',
            $this->stringValue($base['webhook_secret_enc'] ?? ''),
        );
        $this->assertTokenMatchesMode($mode, SecretBox::decrypt($apiTokenEnc));

        $origin = [];
        foreach ([
            'origin_name' => 128, 'origin_street1' => 255, 'origin_city' => 128,
            'origin_state' => 64, 'origin_postal_code' => 32, 'origin_phone' => 64,
            'origin_email' => 191,
        ] as $field => $max) {
            $origin[$field] = array_key_exists($field, $data)
                ? $this->normalizeShortString($data[$field], $field, $max)
                : $this->stringValue($base[$field] ?? '');
        }
        $originCountry = array_key_exists('origin_country', $data)
            ? $this->normalizeCountry($data['origin_country'], 'origin_country', true)
            : $this->stringValue($base['origin_country'] ?? '');
        if ($origin['origin_email'] !== '' && filter_var($origin['origin_email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('origin_email must be a valid email address');
        }

        $now = date('Y-m-d H:i:s');
        $values = [
            'enabled' => $enabled ? 1 : 0,
            'mode' => $mode,
            'api_token_enc' => $apiTokenEnc,
            'webhook_secret_enc' => $webhookSecretEnc,
            ...$origin,
            'origin_country' => $originCountry,
            'carriers_json' => json_encode($carriers, JSON_THROW_ON_ERROR),
            'label_file_type' => $labelFileType,
            'updated_at' => $now,
        ];
        if ($current !== null) {
            $assignments = implode(', ', array_map(static fn (string $key): string => $key . ' = ?', array_keys($values)));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_shippo_settings SET ' . $assignments . ' WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Shippo settings could not be saved');
            }
            $stmt->execute([...array_values($values), $scope->storeId, $scope->channelId]);
            return $this->settings($scope);
        }
        try {
            Database::table('ext_shippo_settings')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                ...$values,
                'created_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            if ($this->findSettings($scope) === null) {
                throw new \RuntimeException('Shippo settings could not be saved', 0, $exception);
            }
            return $this->save($scope, $data);
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload: whether Shippo rates are on, and which
     * carriers may appear. Never carries credentials or origin address.
     *
     * @return array{enabled: bool, carriers: list<array<string, mixed>>, source: string}
     */
    public function publicData(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
            return ['enabled' => false, 'carriers' => [], 'source' => 'fake'];
        }
        $selected = $this->decodeCarriers($row);
        $carriers = [];
        foreach (self::CARRIERS as $carrier) {
            if ($selected !== [] && !in_array($carrier, $selected, true)) {
                continue;
            }
            $carriers[] = ['carrier' => $carrier, 'label' => self::CARRIER_LABELS[$carrier]];
        }
        return [
            'enabled' => true,
            'carriers' => $carriers,
            'source' => $this->transportName($row) === 'http' ? 'shippo' : 'fake',
        ];
    }

    // ----------------------------------------------------------------- quote

    /**
     * Rate quote. Admin test quotes work while disabled (flagged
     * `shippo_enabled: false`) so a merchant can verify wiring before
     * enabling; public quotes return no rates while disabled.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function quote(CommerceScope $scope, array $input, bool $adminTest): array
    {
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        $enabled = $this->boolValue($row['enabled'] ?? null);
        $shipment = $this->normalizeShipment($scope, $row, $input);
        if (!$enabled && !$adminTest) {
            return [
                'rates' => [],
                'shippo_enabled' => false,
                'origin_country' => $shipment['origin_country'],
                'destination_country' => $shipment['destination_country'],
                'currency' => $shipment['currency'],
                'source' => $this->transportName($row) === 'http' ? 'shippo' : 'fake',
                'live_verified' => false,
            ];
        }
        $rates = $this->transport($row)->quote($this->internalSettings($row), $shipment);
        foreach ($rates as $index => $rate) {
            $rates[$index]['shippo_enabled'] = $enabled;
        }
        return [
            'rates' => $rates,
            'shippo_enabled' => $enabled,
            'origin_country' => $shipment['origin_country'],
            'destination_country' => $shipment['destination_country'],
            'billable_weight_g' => FakeShippoTransport::billableWeightGrams($shipment),
            'zone' => FakeShippoTransport::zone(
                $this->stringValue($shipment['origin_country'] ?? ''),
                $this->stringValue($shipment['destination_country'] ?? ''),
            ),
            'currency' => $shipment['currency'],
            'source' => $this->transportName($row) === 'http' ? 'shippo' : 'fake',
            'mode' => $this->stringValue($row['mode'] ?? 'test'),
            'live_verified' => false,
        ];
    }

    // ---------------------------------------------------------------- labels

    /**
     * Label purchase. Replaying with the same scope + order_ref returns the
     * existing shipment instead of buying a second label (backed by a
     * unique index on scope + order_ref; an absent order_ref is stored as
     * NULL so it never collides). Accepts a rate_id from a quote on its
     * own — carrier/service are NOT required with it: the fake transport
     * resolves carrier/service/amount by matching the rate_id in a fresh
     * quote for the same shipment fields, the HTTP transport buys that
     * rate directly (a fresh quote would mint different rate ids).
     * Without a rate_id, carrier + service are required and a fresh quote
     * resolves the rate.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function purchaseLabel(CommerceScope $scope, array $input): array
    {
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        $shipment = $this->normalizeShipment($scope, $row, $input);
        $orderRef = $input['order_ref'] ?? null;
        $shipment['order_ref'] = is_string($orderRef) ? trim($orderRef) : '';
        if (strlen($shipment['order_ref']) > 64) {
            throw new \InvalidArgumentException('order_ref must be at most 64 characters');
        }
        if ($shipment['order_ref'] !== '') {
            $existing = $this->findShipmentByOrderRef($scope, $shipment['order_ref']);
            if ($existing !== null) {
                return $this->presentShipment($existing) + ['replayed' => true];
            }
        }

        $rateId = $input['rate_id'] ?? null;
        $shipment['rate_id'] = is_string($rateId) ? trim($rateId) : '';
        if (strlen($shipment['rate_id']) > 64) {
            throw new \InvalidArgumentException('rate_id must be at most 64 characters');
        }
        $shipment['carrier'] = $this->optionalCarrier($input['carrier'] ?? null) ?? '';
        $service = $input['service'] ?? null;
        $shipment['service'] = is_string($service) ? trim($service) : '';
        $shipment['service_label'] = '';
        $shipment['amount_minor'] = 0;

        $transport = $this->transport($row);
        $internal = $this->internalSettings($row);
        if ($shipment['rate_id'] === '') {
            // No rate_id: carrier + service select the rate via a fresh quote.
            // With a rate_id the transport resolves/buys it directly (see
            // FakeShippoTransport / HttpShippoTransport::purchaseLabel), so
            // carrier + service stay optional hints there.
            if ($shipment['carrier'] === '' || $shipment['service'] === '') {
                throw new \InvalidArgumentException('carrier and service are required when rate_id is not given');
            }
            $matched = null;
            foreach ($transport->quote($internal, $shipment) as $rate) {
                if (($rate['carrier'] ?? null) === $shipment['carrier'] && ($rate['service'] ?? null) === $shipment['service']) {
                    $matched = $rate;
                    break;
                }
            }
            if ($matched === null) {
                throw new \InvalidArgumentException('service is not offered by carrier ' . $shipment['carrier']);
            }
            $shipment['rate_id'] = $this->stringValue($matched['rate_id'] ?? '');
            $shipment['service_label'] = $this->stringValue($matched['service_label'] ?? '');
            $shipment['amount_minor'] = is_int($matched['amount_minor'] ?? null) ? $matched['amount_minor'] : 0;
        }

        $label = $transport->purchaseLabel($internal, $shipment);
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        try {
            Database::table('ext_shippo_shipments')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                // NULL (not '') so the unique scope+order_ref index only
                // constrains real order refs.
                'order_ref' => $shipment['order_ref'] !== '' ? $shipment['order_ref'] : null,
                'shippo_shipment_id' => $this->stringValue($label['shipment_id'] ?? ''),
                'shippo_rate_id' => $this->stringValue($label['rate_id'] ?? '') ?: $shipment['rate_id'],
                'shippo_transaction_id' => $this->stringValue($label['transaction_id'] ?? ''),
                'carrier' => $this->stringValue($label['carrier'] ?? '') ?: $shipment['carrier'],
                'service' => $this->stringValue($label['service'] ?? '') ?: $shipment['service'],
                'service_label' => $this->stringValue($label['service_label'] ?? '') ?: $shipment['service_label'],
                'tracking_number' => $this->stringValue($label['tracking_number'] ?? ''),
                'tracking_status' => 'pre_transit',
                'label_url' => $this->stringValue($label['label_url'] ?? ''),
                'destination_country' => $shipment['destination_country'],
                'destination_postal_code' => $shipment['destination_postal_code'],
                'status' => $this->stringValue($label['status'] ?? '') ?: 'label_purchased',
                'refund_status' => '',
                'amount_minor' => is_int($label['amount_minor'] ?? null) ? $label['amount_minor'] : $shipment['amount_minor'],
                'currency' => $this->stringValue($label['currency'] ?? '') ?: $shipment['currency'],
                'source' => $this->stringValue($label['source'] ?? '') ?: 'fake',
                'mode' => $this->stringValue($label['mode'] ?? '') ?: 'test',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            // Concurrent purchase with the same order_ref won the unique
            // index: replay its shipment instead of erroring (the label
            // bought above cannot be un-bought here; refund is manual).
            if ($shipment['order_ref'] !== '' && $this->isDuplicateKey($exception)) {
                $existing = $this->findShipmentByOrderRef($scope, $shipment['order_ref']);
                if ($existing !== null) {
                    return $this->presentShipment($existing) + ['replayed' => true];
                }
            }
            throw $exception;
        }
        $saved = $this->findShipment($scope, $id);
        if ($saved === null) {
            throw new \RuntimeException('Shipment could not be saved');
        }
        return $this->presentShipment($saved) + [
            'label_format' => $this->stringValue($label['label_format'] ?? 'PDF'),
            'replayed' => false,
        ];
    }

    /**
     * Refund / cancel a purchased label by shipment id, tracking number or
     * Shippo transaction id. Already-refunded shipments replay without a
     * second refund call.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function refundLabel(CommerceScope $scope, array $input): array
    {
        $shipment = $this->resolveShipment($scope, $input);
        $status = $this->stringValue($shipment['status'] ?? '');
        if (in_array($status, ['refunded', 'refund_requested', 'cancelled'], true)) {
            return $this->presentShipment($shipment) + ['replayed' => true];
        }
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        $result = $this->transport($row)->refund($this->internalSettings($row), $shipment);
        $refundStatus = strtoupper($this->stringValue($result['status'] ?? 'PENDING'));
        $newStatus = $refundStatus === 'SUCCESS' ? 'refunded' : 'refund_requested';
        if ($refundStatus === 'ERROR') {
            throw new \RuntimeException('Shippo refund was rejected by the carrier');
        }
        $stmt = Database::connection()->prepare(
            'UPDATE ext_shippo_shipments SET status = ?, refund_status = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$newStatus, $refundStatus, date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $this->stringValue($shipment['id'] ?? '')]);
        }
        $saved = $this->findShipment($scope, $this->stringValue($shipment['id'] ?? ''));
        return $this->presentShipment($saved ?? $shipment) + [
            'refund_id' => $this->stringValue($result['refund_id'] ?? ''),
            'replayed' => false,
        ];
    }

    /**
     * @param array<string, mixed> $input {carrier, tracking_number}
     * @return array<string, mixed>
     */
    public function track(CommerceScope $scope, array $input): array
    {
        $carrier = $this->requireCarrier($input['carrier'] ?? null);
        $trackingNumber = $this->requireTrackingNumber($input['tracking_number'] ?? null);
        $row = $this->findSettings($scope) ?? $this->defaults($scope);
        $result = $this->transport($row)->track($this->internalSettings($row), $carrier, $trackingNumber);
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        if ($status !== '') {
            $this->applyTrackingStatus($scope, $trackingNumber, $status);
        }
        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function shipments(CommerceScope $scope, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SHIPMENT_COLUMNS . ' FROM ext_shippo_shipments '
            . 'WHERE store_id = ? AND channel_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $out[] = $this->presentShipment($this->cleanRow($row));
            }
        }
        return $out;
    }

    // --------------------------------------------------------------- webhook

    /**
     * Tracking webhook (Shippo `track_updated` and friends).
     *
     * Shippo does not sign webhooks, so authenticity is a shared secret the
     * merchant puts in the webhook URL (`?secret=…`, since Shippo cannot
     * send custom headers) or an `X-Shippo-Webhook-Secret` header. The
     * secret is stored encrypted; when none is configured the webhook is
     * rejected (fail closed) instead of trusting anonymous payloads.
     *
     * Idempotency: every accepted event is recorded under a dedupe key
     * (sha256 of event type + tracking number + status + status date +
     * object id) with a unique constraint; a replay returns
     * `duplicate: true` and does not re-apply the status.
     *
     * @param array<string, mixed> $payload decoded JSON body
     * @return array<string, mixed>
     */
    public function handleWebhook(CommerceScope $scope, array $payload, string $providedSecret): array
    {
        $row = $this->findSettings($scope);
        $storedSecret = $row !== null ? SecretBox::decrypt($this->stringValue($row['webhook_secret_enc'] ?? '')) : '';
        if ($storedSecret === '') {
            throw new \RuntimeException('webhook secret is not configured');
        }
        if ($providedSecret === '' || !hash_equals($storedSecret, $providedSecret)) {
            throw new \RuntimeException('webhook secret mismatch');
        }

        $eventType = $this->stringValue($payload['event'] ?? '');
        $data = is_array($payload['data'] ?? null) ? $this->cleanRow($payload['data']) : [];
        $trackingNumber = $this->stringValue($data['tracking_number'] ?? '');
        $trackingStatus = is_array($data['tracking_status'] ?? null) ? $this->cleanRow($data['tracking_status']) : [];
        $rawStatus = $this->stringValue($trackingStatus['status'] ?? ($data['status'] ?? ''));
        $status = HttpShippoTransport::normalizeTrackingStatus($rawStatus);
        $statusDate = $this->stringValue($trackingStatus['status_date'] ?? '');
        $objectId = $this->stringValue($data['object_id'] ?? '');

        $eventKey = hash('sha256', implode('|', [$eventType, $trackingNumber, $rawStatus, $statusDate, $objectId]));
        try {
            Database::table('ext_shippo_webhook_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'event_key' => $eventKey,
                'event_type' => substr($eventType, 0, 64),
                'tracking_number' => substr($trackingNumber, 0, 64),
                'status' => $status,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $exception) {
            // Only a unique-key violation is a replay. Any other DB error
            // must surface (500, Shippo retries) instead of being acked as
            // a duplicate and silently dropping the status update.
            if (!$this->isDuplicateKey($exception)) {
                throw $exception;
            }
            return [
                'received' => true,
                'duplicate' => true,
                'event' => $eventType,
                'tracking_number' => $trackingNumber,
                'status' => $status,
            ];
        }

        $updated = false;
        if ($trackingNumber !== '' && $status !== 'unknown') {
            $updated = $this->applyTrackingStatus($scope, $trackingNumber, $status);
        }
        return [
            'received' => true,
            'duplicate' => false,
            'event' => $eventType,
            'tracking_number' => $trackingNumber,
            'status' => $status,
            'shipment_updated' => $updated,
        ];
    }

    private function applyTrackingStatus(CommerceScope $scope, string $trackingNumber, string $status): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_shippo_shipments SET tracking_status = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND tracking_number = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $stmt->execute([$status, date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $trackingNumber]);
        return $stmt->rowCount() > 0;
    }

    // -------------------------------------------------------------- shipment

    /**
     * @param array<string, mixed> $settingsRow
     * @param array<string, mixed> $input
     * @return array<string, mixed> normalized shipment
     */
    public function normalizeShipment(CommerceScope $scope, array $settingsRow, array $input): array
    {
        $destination = $this->normalizeCountry($input['destination_country'] ?? null, 'destination_country', false);
        $originRaw = $input['origin_country'] ?? null;
        $origin = is_string($originRaw) && trim($originRaw) !== ''
            ? $this->normalizeCountry($originRaw, 'origin_country', false)
            : $this->stringValue($settingsRow['origin_country'] ?? '');
        if ($origin === '') {
            throw new \InvalidArgumentException('origin_country is required (or configure it in Shippo settings)');
        }
        $currencyRaw = $input['currency'] ?? null;
        $currency = is_string($currencyRaw) && trim($currencyRaw) !== '' ? strtoupper(trim($currencyRaw)) : $scope->currency;
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency must be a 3-letter code');
        }
        return [
            'origin_country' => $origin,
            'destination_country' => $destination,
            'destination_name' => $this->optionalShortString($input, 'destination_name', 128),
            'destination_street1' => $this->optionalShortString($input, 'destination_street1', 255),
            'destination_city' => $this->optionalShortString($input, 'destination_city', 128),
            'destination_state' => $this->optionalShortString($input, 'destination_state', 64),
            'destination_postal_code' => $this->optionalShortString($input, 'destination_postal_code', 32),
            'weight_g' => $this->normalizeWeightGrams($input),
            'length_cm' => $this->normalizeDimension($input['length_cm'] ?? null, 'length_cm'),
            'width_cm' => $this->normalizeDimension($input['width_cm'] ?? null, 'width_cm'),
            'height_cm' => $this->normalizeDimension($input['height_cm'] ?? null, 'height_cm'),
            'currency' => $currency,
        ];
    }

    /** @param array<string, mixed> $input */
    private function normalizeWeightGrams(array $input): int
    {
        $grams = $input['weight_g'] ?? null;
        if ($grams === null && isset($input['weight_kg']) && is_numeric($input['weight_kg'])) {
            $grams = (int) round((float) $input['weight_kg'] * 1000);
        }
        if (is_string($grams) && preg_match('/^\d+$/', trim($grams)) === 1) {
            $grams = (int) trim($grams);
        }
        if (!is_int($grams) || $grams < 1 || $grams > 1000000) {
            throw new \InvalidArgumentException('weight_g must be an integer between 1 and 1000000');
        }
        return $grams;
    }

    private function normalizeDimension(mixed $value, string $field): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (!is_numeric($value)) {
            throw new \InvalidArgumentException($field . ' must be a number');
        }
        $dimension = (float) $value;
        if ($dimension < 0 || $dimension > 1000) {
            throw new \InvalidArgumentException($field . ' must be between 0 and 1000');
        }
        return $dimension;
    }

    // --------------------------------------------------------------- present

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $apiTokenEnc = $this->stringValue($row['api_token_enc'] ?? '');
        $webhookSecretEnc = $this->stringValue($row['webhook_secret_enc'] ?? '');
        return [
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'mode' => $this->stringValue($row['mode'] ?? 'test'),
            'api_token_masked' => SecretBox::mask($apiTokenEnc),
            'api_token_set' => $apiTokenEnc !== '',
            'webhook_secret_masked' => SecretBox::mask($webhookSecretEnc),
            'webhook_secret_set' => $webhookSecretEnc !== '',
            'origin_name' => $this->stringValue($row['origin_name'] ?? ''),
            'origin_street1' => $this->stringValue($row['origin_street1'] ?? ''),
            'origin_city' => $this->stringValue($row['origin_city'] ?? ''),
            'origin_state' => $this->stringValue($row['origin_state'] ?? ''),
            'origin_postal_code' => $this->stringValue($row['origin_postal_code'] ?? ''),
            'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
            'origin_phone' => $this->stringValue($row['origin_phone'] ?? ''),
            'origin_email' => $this->stringValue($row['origin_email'] ?? ''),
            'carriers' => $this->decodeCarriers($row),
            'label_file_type' => $this->stringValue($row['label_file_type'] ?? 'PDF'),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentShipment(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'order_ref' => $this->stringValue($row['order_ref'] ?? ''),
            'shippo_shipment_id' => $this->stringValue($row['shippo_shipment_id'] ?? ''),
            'shippo_rate_id' => $this->stringValue($row['shippo_rate_id'] ?? ''),
            'shippo_transaction_id' => $this->stringValue($row['shippo_transaction_id'] ?? ''),
            'carrier' => $this->stringValue($row['carrier'] ?? ''),
            'carrier_label' => self::CARRIER_LABELS[$this->stringValue($row['carrier'] ?? '')] ?? $this->stringValue($row['carrier'] ?? ''),
            'service' => $this->stringValue($row['service'] ?? ''),
            'service_label' => $this->stringValue($row['service_label'] ?? ''),
            'tracking_number' => $this->stringValue($row['tracking_number'] ?? ''),
            'tracking_status' => $this->stringValue($row['tracking_status'] ?? 'unknown'),
            'label_url' => $this->stringValue($row['label_url'] ?? ''),
            'destination_country' => $this->stringValue($row['destination_country'] ?? ''),
            'destination_postal_code' => $this->stringValue($row['destination_postal_code'] ?? ''),
            'status' => $this->stringValue($row['status'] ?? ''),
            'refund_status' => $this->stringValue($row['refund_status'] ?? ''),
            'amount_minor' => is_numeric($row['amount_minor'] ?? null) ? (int) $row['amount_minor'] : 0,
            'currency' => $this->stringValue($row['currency'] ?? ''),
            'source' => $this->stringValue($row['source'] ?? 'fake'),
            'mode' => $this->stringValue($row['mode'] ?? 'test'),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param list<string> $selected empty = all carriers
     * @return list<array{code: string, label: string, selected: bool}>
     */
    private function carrierList(array $selected): array
    {
        $out = [];
        foreach (self::CARRIERS as $carrier) {
            $out[] = [
                'code' => $carrier,
                'label' => self::CARRIER_LABELS[$carrier],
                'selected' => $selected === [] || in_array($carrier, $selected, true),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------ rows

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_shippo_settings '
            . 'WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findShipment(CommerceScope $scope, string $id): ?array
    {
        return $this->findShipmentBy($scope, 'id', $id);
    }

    /** @return array<string, mixed>|null */
    private function findShipmentByOrderRef(CommerceScope $scope, string $orderRef): ?array
    {
        return $this->findShipmentBy($scope, 'order_ref', $orderRef);
    }

    /** @return array<string, mixed>|null */
    private function findShipmentBy(CommerceScope $scope, string $column, string $value): ?array
    {
        if (!in_array($column, ['id', 'order_ref', 'tracking_number', 'shippo_transaction_id'], true)) {
            return null;
        }
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SHIPMENT_COLUMNS . ' FROM ext_shippo_shipments '
            . 'WHERE store_id = ? AND channel_id = ? AND ' . $column . ' = ? ORDER BY created_at ASC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $value]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /**
     * @param array<string, mixed> $input {shipment_id|tracking_number|transaction_id}
     * @return array<string, mixed>
     */
    private function resolveShipment(CommerceScope $scope, array $input): array
    {
        $candidates = [
            'id' => $input['shipment_id'] ?? ($input['id'] ?? null),
            'tracking_number' => $input['tracking_number'] ?? null,
            'shippo_transaction_id' => $input['transaction_id'] ?? null,
        ];
        foreach ($candidates as $column => $value) {
            if (is_string($value) && trim($value) !== '') {
                $found = $this->findShipmentBy($scope, $column, trim($value));
                if ($found !== null) {
                    return $found;
                }
                throw new \InvalidArgumentException('shipment not found');
            }
        }
        throw new \InvalidArgumentException('shipment_id, tracking_number or transaction_id is required');
    }

    /** @return array<string, mixed> */
    private function defaults(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'mode' => 'test',
            'api_token_enc' => '',
            'webhook_secret_enc' => '',
            'origin_name' => '',
            'origin_street1' => '',
            'origin_city' => '',
            'origin_state' => '',
            'origin_postal_code' => '',
            'origin_country' => '',
            'origin_phone' => '',
            'origin_email' => '',
            'carriers_json' => '[]',
            'label_file_type' => 'PDF',
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Internal settings for the transport (decrypted token included;
     * transports must not echo it).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function internalSettings(array $row): array
    {
        return [
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'mode' => $this->stringValue($row['mode'] ?? 'test'),
            'api_token' => SecretBox::decrypt($this->stringValue($row['api_token_enc'] ?? '')),
            'origin_name' => $this->stringValue($row['origin_name'] ?? ''),
            'origin_street1' => $this->stringValue($row['origin_street1'] ?? ''),
            'origin_city' => $this->stringValue($row['origin_city'] ?? ''),
            'origin_state' => $this->stringValue($row['origin_state'] ?? ''),
            'origin_postal_code' => $this->stringValue($row['origin_postal_code'] ?? ''),
            'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
            'origin_phone' => $this->stringValue($row['origin_phone'] ?? ''),
            'origin_email' => $this->stringValue($row['origin_email'] ?? ''),
            'carriers' => $this->decodeCarriers($row),
            'label_file_type' => $this->stringValue($row['label_file_type'] ?? 'PDF'),
        ];
    }

    /** @param array<string, mixed> $row */
    private function transport(array $row): ShippoTransport
    {
        if ($this->transportOverride !== null) {
            return $this->transportOverride;
        }
        return $this->transportName($row) === 'http' ? new HttpShippoTransport() : new FakeShippoTransport();
    }

    /** @param array<string, mixed> $row */
    private function transportName(array $row): string
    {
        if ($this->transportOverride !== null) {
            return $this->transportOverride instanceof FakeShippoTransport ? 'fake' : 'http';
        }
        return SecretBox::decrypt($this->stringValue($row['api_token_enc'] ?? '')) !== '' ? 'http' : 'fake';
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function decodeCarriers(array $row): array
    {
        $raw = $row['carriers_json'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item) && in_array($item, self::CARRIERS, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ validation

    private function assertTokenMatchesMode(string $mode, string $token): void
    {
        if ($token === '') {
            return;
        }
        if ($mode === 'test' && str_starts_with($token, 'shippo_live_')) {
            throw new \InvalidArgumentException('a live Shippo token cannot be saved in test mode');
        }
        if ($mode === 'live' && str_starts_with($token, 'shippo_test_')) {
            throw new \InvalidArgumentException('a test Shippo token cannot be saved in live mode');
        }
    }

    private function requireCarrier(mixed $value): string
    {
        $carrier = $this->optionalCarrier($value);
        if ($carrier === null) {
            throw new \InvalidArgumentException('carrier must be one of: ' . implode(', ', self::CARRIERS));
        }
        return $carrier;
    }

    private function optionalCarrier(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('carrier must be a string');
        }
        $carrier = strtolower(trim($value));
        // Shippo provider names arrive as e.g. "DHL Express" in some payloads.
        $carrier = str_replace([' ', '-'], '_', $carrier);
        if ($carrier === 'dhl') {
            $carrier = 'dhl_express';
        }
        if (!in_array($carrier, self::CARRIERS, true)) {
            throw new \InvalidArgumentException('carrier must be one of: ' . implode(', ', self::CARRIERS));
        }
        return $carrier;
    }

    private function requireTrackingNumber(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9-]{6,40}$/', trim($value)) !== 1) {
            throw new \InvalidArgumentException('tracking_number must be 6-40 letters, digits or dashes');
        }
        return trim($value);
    }

    private function normalizeMode(mixed $value): string
    {
        if (!is_string($value) || !in_array(strtolower(trim($value)), ['test', 'live'], true)) {
            throw new \InvalidArgumentException('mode must be test or live');
        }
        return strtolower(trim($value));
    }

    private function normalizeLabelFileType(mixed $value): string
    {
        if (!is_string($value) || !in_array(strtoupper(trim($value)), self::LABEL_FILE_TYPES, true)) {
            throw new \InvalidArgumentException('label_file_type must be one of: ' . implode(', ', self::LABEL_FILE_TYPES));
        }
        return strtoupper(trim($value));
    }

    private function normalizeCountry(mixed $value, string $field, bool $allowEmpty): string
    {
        if ($value === null || $value === '') {
            if ($allowEmpty) {
                return '';
            }
            throw new \InvalidArgumentException($field . ' is required');
        }
        if (!is_string($value) || preg_match('/^[A-Za-z]{2}$/', trim($value)) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a 2-letter country code');
        }
        return strtoupper(trim($value));
    }

    private function normalizeShortString(mixed $value, string $field, int $max): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new \InvalidArgumentException($field . ' must be a string of at most ' . $max . ' characters');
        }
        return trim($value);
    }

    /** @param array<string, mixed> $input */
    private function optionalShortString(array $input, string $field, int $max): string
    {
        if (!array_key_exists($field, $input) || $input[$field] === null) {
            return '';
        }
        return $this->normalizeShortString($input[$field], $field, $max);
    }

    /**
     * Returns the stored (encrypted) value to persist. Omitting the field,
     * sending null/empty, or round-tripping the masked form keeps the
     * current secret; a new plaintext value is encrypted before storage.
     *
     * @param array<string, mixed> $data
     */
    private function normalizeCredential(array $data, string $field, string $currentEnc): string
    {
        if (!array_key_exists($field, $data)) {
            return $currentEnc;
        }
        $value = $data[$field];
        if ($value === null) {
            return $currentEnc;
        }
        if (!is_string($value) || strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' must be a string of at most 512 characters');
        }
        $trimmed = trim($value);
        if ($trimmed === '' || SecretBox::isMaskedPlaceholder($trimmed) || str_contains($trimmed, '****')) {
            return $currentEnc;
        }
        return SecretBox::encrypt($trimmed);
    }

    /** @return list<string> */
    private function normalizeCarriers(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('carriers must be a list of carrier codes');
        }
        $out = [];
        foreach ($value as $item) {
            $carrier = $this->optionalCarrier($item);
            if ($carrier === null) {
                throw new \InvalidArgumentException('carriers must be a list of carrier codes');
            }
            if (!in_array($carrier, $out, true)) {
                $out[] = $carrier;
            }
        }
        return $out;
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
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    private function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return '';
    }

    /** Unique-index violation across MySQL (1062/23000) and SQLite (19/23000). */
    private function isDuplicateKey(\Throwable $exception): bool
    {
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException) {
                $code = (string) $e->getCode();
                $driverRaw = is_array($e->errorInfo) ? ($e->errorInfo[1] ?? 0) : 0;
                $driverCode = is_int($driverRaw) ? $driverRaw : 0;
                if ($code === '23000' || $driverCode === 1062 || $driverCode === 19) {
                    return true;
                }
            }
            if (str_contains($e->getMessage(), 'Duplicate entry')
                || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<array-key, mixed> $row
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
}
