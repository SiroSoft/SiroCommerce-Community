<?php

declare(strict_types=1);

namespace App\Extensions\Siro\IntlCarriers;

use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped international carrier settings (DHL, FedEx, UPS,
 * USPS) plus rate quote / tracking / label purchase through the
 * CarrierTransport contract.
 *
 * Honest scope: the shipped transport is FakeCarrierTransport (deterministic,
 * offline, `source: fake`). No carrier API has been live-verified; a live
 * transport needs real merchant carrier accounts. Credentials are stored so
 * a live transport can use them, but they are NEVER returned in full — API
 * responses carry only a masked form (`••••last4`) and a `*_set` flag.
 * Sending the masked value (or omitting the field) keeps the stored secret;
 * `clear_credentials: true` wipes both credential fields.
 *
 * Core already ships a single-carrier DHL path (env-configured, PDP
 * estimate) and flat-rate / fee-rule extensions; this plugin is the
 * multi-carrier settings + quote/tracking/label surface and does not
 * replace core checkout shipping selection.
 */
final class IntlCarriersService
{
    /** @var list<string> */
    public const CARRIERS = ['dhl', 'fedex', 'ups', 'usps'];

    /** @var array<string, string> */
    public const CARRIER_LABELS = ['dhl' => 'DHL', 'fedex' => 'FedEx', 'ups' => 'UPS', 'usps' => 'USPS'];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, carrier, enabled, mode, account_id, '
        . 'api_key, api_secret, origin_country, services_json, created_at, updated_at';

    private const SHIPMENT_COLUMNS = 'id, store_id, channel_id, carrier, service, tracking_number, '
        . 'order_ref, destination_country, status, amount_minor, currency, label_ref, source, created_at, updated_at';

    public function __construct(private readonly CarrierTransport $transport = new FakeCarrierTransport())
    {
    }

    /**
     * All four carriers, defaults filled for carriers never saved.
     *
     * @return array{carriers: list<array<string, mixed>>, live_verified: bool, transport: string}
     */
    public function settings(CommerceScope $scope): array
    {
        /** @var list<array<string, mixed>> $carriers */
        $carriers = [];
        foreach (self::CARRIERS as $carrier) {
            $carriers[] = $this->present($this->findSettings($scope, $carrier) ?? $this->defaults($scope, $carrier));
        }
        return ['carriers' => $carriers, 'live_verified' => false, 'transport' => 'fake'];
    }

    /**
     * Idempotent partial upsert. Accepts `{carriers: [{carrier, ...}]}` or a
     * single `{carrier, ...}` object. Missing fields keep current values.
     *
     * @param array<string, mixed> $data
     * @return array{carriers: list<array<string, mixed>>, live_verified: bool, transport: string}
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $rows = $data['carriers'] ?? null;
        if (!is_array($rows)) {
            $rows = isset($data['carrier']) ? [$data] : null;
        }
        if (!is_array($rows) || $rows === []) {
            throw new \InvalidArgumentException('carriers must be a non-empty list');
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('each carrier entry must be an object');
            }
            /** @var array<string, mixed> $entry */
            $entry = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $entry[$key] = $value;
                }
            }
            $this->saveCarrier($scope, $entry);
        }
        return $this->settings($scope);
    }

    /**
     * Public storefront payload: enabled carriers + their services only.
     * Never carries credentials, account ids or disabled carriers.
     *
     * @return array{enabled: bool, carriers: list<array<string, mixed>>, source: string}
     */
    public function publicData(CommerceScope $scope): array
    {
        $carriers = [];
        foreach (self::CARRIERS as $carrier) {
            $row = $this->findSettings($scope, $carrier);
            if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
                continue;
            }
            $carriers[] = [
                'carrier' => $carrier,
                'label' => self::CARRIER_LABELS[$carrier],
                'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
                'services' => $this->serviceList($carrier, $this->decodeServices($row)),
            ];
        }
        return ['enabled' => $carriers !== [], 'carriers' => $carriers, 'source' => 'fake'];
    }

    /**
     * Rate quote. Admin test quotes may include disabled carriers (flagged
     * `carrier_enabled: false`) so a merchant can verify wiring before
     * enabling; public quotes only ever use enabled carriers.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function quote(CommerceScope $scope, array $input, bool $adminTest): array
    {
        $shipment = $this->normalizeShipment($scope, $input);
        $onlyCarrier = $this->optionalCarrier($input['carrier'] ?? null);
        $rates = [];
        $quotedCarriers = [];
        foreach (self::CARRIERS as $carrier) {
            if ($onlyCarrier !== null && $carrier !== $onlyCarrier) {
                continue;
            }
            $row = $this->findSettings($scope, $carrier) ?? $this->defaults($scope, $carrier);
            $enabled = $this->boolValue($row['enabled'] ?? null);
            $includeDisabled = $adminTest && ($onlyCarrier !== null || ($input['include_disabled'] ?? null) === true);
            if (!$enabled && !$includeDisabled) {
                continue;
            }
            $quotedCarriers[] = $carrier;
            foreach ($this->transport->quote($carrier, $this->internalSettings($row), $shipment) as $rate) {
                $rate['carrier_enabled'] = $enabled;
                $rates[] = $rate;
            }
        }
        usort($rates, static function (array $a, array $b): int {
            $amountA = is_int($a['amount_minor'] ?? null) ? $a['amount_minor'] : PHP_INT_MAX;
            $amountB = is_int($b['amount_minor'] ?? null) ? $b['amount_minor'] : PHP_INT_MAX;
            return $amountA <=> $amountB;
        });
        return [
            'rates' => $rates,
            'carriers_quoted' => $quotedCarriers,
            'origin_country' => $shipment['origin_country'],
            'destination_country' => $shipment['destination_country'],
            'billable_weight_g' => FakeCarrierTransport::billableWeightGrams($shipment),
            'zone' => FakeCarrierTransport::zone(
                $this->stringValue($shipment['origin_country'] ?? ''),
                $this->stringValue($shipment['destination_country'] ?? ''),
            ),
            'currency' => $shipment['currency'],
            'source' => 'fake',
            'live_verified' => false,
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
        $row = $this->findSettings($scope, $carrier) ?? $this->defaults($scope, $carrier);
        $result = $this->transport->track($carrier, $this->internalSettings($row), $trackingNumber);
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        if ($status !== '') {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_intl_carrier_shipments SET status = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND carrier = ? AND tracking_number = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$status, date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $carrier, $trackingNumber]);
            }
        }
        return $result;
    }

    /**
     * Label purchase (fake transport). Persists a shipment row; replaying
     * with the same scope + carrier + order_ref returns the existing row
     * instead of buying a second label.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function purchaseLabel(CommerceScope $scope, array $input): array
    {
        $carrier = $this->requireCarrier($input['carrier'] ?? null);
        $shipment = $this->normalizeShipment($scope, $input);
        $service = $input['service'] ?? null;
        if (!is_string($service) || trim($service) === '') {
            throw new \InvalidArgumentException('service is required');
        }
        $shipment['service'] = trim($service);
        $orderRef = $input['order_ref'] ?? null;
        $shipment['order_ref'] = is_string($orderRef) ? trim($orderRef) : '';
        if (strlen((string) $shipment['order_ref']) > 64) {
            throw new \InvalidArgumentException('order_ref must be at most 64 characters');
        }

        if ($shipment['order_ref'] !== '') {
            $existing = $this->findShipmentByOrderRef($scope, $carrier, (string) $shipment['order_ref']);
            if ($existing !== null) {
                return $this->presentShipment($existing) + ['replayed' => true];
            }
        }

        $row = $this->findSettings($scope, $carrier) ?? $this->defaults($scope, $carrier);
        $label = $this->transport->purchaseLabel($carrier, $this->internalSettings($row), $shipment);
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        Database::table('ext_intl_carrier_shipments')->insert([
            'id' => $id,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'carrier' => $carrier,
            'service' => $shipment['service'],
            'tracking_number' => $this->stringValue($label['tracking_number'] ?? ''),
            'order_ref' => $shipment['order_ref'],
            'destination_country' => $shipment['destination_country'],
            'status' => $this->stringValue($label['status'] ?? 'created'),
            'amount_minor' => is_int($label['amount_minor'] ?? null) ? $label['amount_minor'] : 0,
            'currency' => $this->stringValue($label['currency'] ?? 'USD'),
            'label_ref' => $this->stringValue($label['label_ref'] ?? ''),
            'source' => $this->stringValue($label['source'] ?? 'fake'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $saved = $this->findShipment($scope, $id);
        if ($saved === null) {
            throw new \RuntimeException('Shipment could not be saved');
        }
        return $this->presentShipment($saved) + [
            'label_format' => $this->stringValue($label['label_format'] ?? 'pdf'),
            'mode' => $this->stringValue($label['mode'] ?? 'sandbox'),
            'replayed' => false,
        ];
    }

    /**
     * @param array<string, mixed> $input {carrier, tracking_number}
     * @return array<string, mixed>
     */
    public function cancelLabel(CommerceScope $scope, array $input): array
    {
        $carrier = $this->requireCarrier($input['carrier'] ?? null);
        $trackingNumber = $this->requireTrackingNumber($input['tracking_number'] ?? null);
        $row = $this->findSettings($scope, $carrier) ?? $this->defaults($scope, $carrier);
        $result = $this->transport->cancel($carrier, $this->internalSettings($row), $trackingNumber);
        $stmt = Database::connection()->prepare(
            'UPDATE ext_intl_carrier_shipments SET status = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND carrier = ? AND tracking_number = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute(['cancelled', date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $carrier, $trackingNumber]);
        }
        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function shipments(CommerceScope $scope, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SHIPMENT_COLUMNS . ' FROM ext_intl_carrier_shipments '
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

    // ------------------------------------------------------------------ save

    /** @param array<string, mixed> $entry */
    private function saveCarrier(CommerceScope $scope, array $entry): void
    {
        $carrier = $this->requireCarrier($entry['carrier'] ?? null);
        $current = $this->findSettings($scope, $carrier);
        $base = $current ?? $this->defaults($scope, $carrier);

        $enabled = array_key_exists('enabled', $entry)
            ? $this->normalizeBool($entry['enabled'], 'enabled')
            : $this->boolValue($base['enabled'] ?? null);
        $mode = array_key_exists('mode', $entry)
            ? $this->normalizeMode($entry['mode'])
            : $this->stringValue($base['mode'] ?? 'sandbox');
        $accountId = array_key_exists('account_id', $entry)
            ? $this->normalizeShortString($entry['account_id'], 'account_id', 128)
            : $this->stringValue($base['account_id'] ?? '');
        $originCountry = array_key_exists('origin_country', $entry)
            ? $this->normalizeCountry($entry['origin_country'], 'origin_country', true)
            : $this->stringValue($base['origin_country'] ?? '');
        $services = array_key_exists('services', $entry)
            ? $this->normalizeServices($carrier, $entry['services'])
            : $this->decodeServices($base);

        $clear = ($entry['clear_credentials'] ?? null) === true;
        $apiKey = $clear ? '' : $this->normalizeCredential($entry, 'api_key', $this->stringValue($base['api_key'] ?? ''));
        $apiSecret = $clear ? '' : $this->normalizeCredential($entry, 'api_secret', $this->stringValue($base['api_secret'] ?? ''));

        $now = date('Y-m-d H:i:s');
        $values = [
            'enabled' => $enabled ? 1 : 0,
            'mode' => $mode,
            'account_id' => $accountId,
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'origin_country' => $originCountry,
            'services_json' => json_encode($services, JSON_THROW_ON_ERROR),
            'updated_at' => $now,
        ];
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_intl_carrier_settings SET enabled = ?, mode = ?, account_id = ?, api_key = ?, '
                . 'api_secret = ?, origin_country = ?, services_json = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND carrier = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Carrier settings could not be saved');
            }
            $stmt->execute([...array_values($values), $scope->storeId, $scope->channelId, $carrier]);
            return;
        }
        try {
            Database::table('ext_intl_carrier_settings')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'carrier' => $carrier,
                ...$values,
                'created_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            if ($this->findSettings($scope, $carrier) === null) {
                throw new \RuntimeException('Carrier settings could not be saved', 0, $exception);
            }
            $this->saveCarrier($scope, $entry);
        }
    }

    // -------------------------------------------------------------- shipment

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> normalized shipment
     */
    public function normalizeShipment(CommerceScope $scope, array $input): array
    {
        $destination = $this->normalizeCountry($input['destination_country'] ?? null, 'destination_country', false);
        $originRaw = $input['origin_country'] ?? null;
        $origin = is_string($originRaw) && trim($originRaw) !== ''
            ? $this->normalizeCountry($originRaw, 'origin_country', false)
            : $this->configuredOrigin($scope, $input);
        if ($origin === '') {
            throw new \InvalidArgumentException('origin_country is required (or configure it in carrier settings)');
        }
        $weightG = $this->normalizeWeightGrams($input);
        $currencyRaw = $input['currency'] ?? null;
        $currency = is_string($currencyRaw) && trim($currencyRaw) !== '' ? strtoupper(trim($currencyRaw)) : $scope->currency;
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency must be a 3-letter code');
        }
        $postal = $input['destination_postal_code'] ?? null;
        return [
            'origin_country' => $origin,
            'destination_country' => $destination,
            'destination_postal_code' => is_string($postal) ? trim($postal) : '',
            'weight_g' => $weightG,
            'length_cm' => $this->normalizeDimension($input['length_cm'] ?? null, 'length_cm'),
            'width_cm' => $this->normalizeDimension($input['width_cm'] ?? null, 'width_cm'),
            'height_cm' => $this->normalizeDimension($input['height_cm'] ?? null, 'height_cm'),
            'currency' => $currency,
        ];
    }

    /** @param array<string, mixed> $input */
    private function configuredOrigin(CommerceScope $scope, array $input): string
    {
        $onlyCarrier = $this->optionalCarrier($input['carrier'] ?? null);
        foreach (self::CARRIERS as $carrier) {
            if ($onlyCarrier !== null && $carrier !== $onlyCarrier) {
                continue;
            }
            $row = $this->findSettings($scope, $carrier);
            $origin = $row !== null ? $this->stringValue($row['origin_country'] ?? '') : '';
            if ($origin !== '') {
                return $origin;
            }
        }
        return '';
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
        $carrier = $this->stringValue($row['carrier'] ?? '');
        $apiKey = $this->stringValue($row['api_key'] ?? '');
        $apiSecret = $this->stringValue($row['api_secret'] ?? '');
        return [
            'carrier' => $carrier,
            'label' => self::CARRIER_LABELS[$carrier] ?? $carrier,
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'account_id' => $this->stringValue($row['account_id'] ?? ''),
            'api_key_masked' => self::mask($apiKey),
            'api_key_set' => $apiKey !== '',
            'api_secret_masked' => self::mask($apiSecret),
            'api_secret_set' => $apiSecret !== '',
            'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
            'services' => $this->decodeServices($row),
            'available_services' => $this->serviceList($carrier, []),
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
            'carrier' => $this->stringValue($row['carrier'] ?? ''),
            'service' => $this->stringValue($row['service'] ?? ''),
            'tracking_number' => $this->stringValue($row['tracking_number'] ?? ''),
            'order_ref' => $this->stringValue($row['order_ref'] ?? ''),
            'destination_country' => $this->stringValue($row['destination_country'] ?? ''),
            'status' => $this->stringValue($row['status'] ?? ''),
            'amount_minor' => is_numeric($row['amount_minor'] ?? null) ? (int) $row['amount_minor'] : 0,
            'currency' => $this->stringValue($row['currency'] ?? ''),
            'label_ref' => $this->stringValue($row['label_ref'] ?? ''),
            'source' => $this->stringValue($row['source'] ?? 'fake'),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    public static function mask(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        $last4 = strlen($secret) > 4 ? substr($secret, -4) : '';
        return '••••' . $last4;
    }

    /**
     * @param list<string> $selected empty = all catalog services
     * @return list<array{code: string, label: string, selected: bool}>
     */
    private function serviceList(string $carrier, array $selected): array
    {
        $out = [];
        foreach (FakeCarrierTransport::SERVICES[$carrier] ?? [] as $code => $service) {
            $out[] = [
                'code' => $code,
                'label' => $service['label'],
                'selected' => $selected === [] || in_array($code, $selected, true),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------ rows

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope, string $carrier): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_intl_carrier_settings '
            . 'WHERE store_id = ? AND channel_id = ? AND carrier = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $carrier]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findShipment(CommerceScope $scope, string $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SHIPMENT_COLUMNS . ' FROM ext_intl_carrier_shipments '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findShipmentByOrderRef(CommerceScope $scope, string $carrier, string $orderRef): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SHIPMENT_COLUMNS . ' FROM ext_intl_carrier_shipments '
            . 'WHERE store_id = ? AND channel_id = ? AND carrier = ? AND order_ref = ? ORDER BY created_at ASC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $carrier, $orderRef]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed> */
    private function defaults(CommerceScope $scope, string $carrier): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'carrier' => $carrier,
            'enabled' => false,
            'mode' => 'sandbox',
            'account_id' => '',
            'api_key' => '',
            'api_secret' => '',
            'origin_country' => '',
            'services_json' => '[]',
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Internal settings for the transport (credentials included; transports
     * must not echo them).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function internalSettings(array $row): array
    {
        return [
            'carrier' => $this->stringValue($row['carrier'] ?? ''),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'mode' => $this->stringValue($row['mode'] ?? 'sandbox'),
            'account_id' => $this->stringValue($row['account_id'] ?? ''),
            'api_key' => $this->stringValue($row['api_key'] ?? ''),
            'api_secret' => $this->stringValue($row['api_secret'] ?? ''),
            'origin_country' => $this->stringValue($row['origin_country'] ?? ''),
            'services' => $this->decodeServices($row),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function decodeServices(array $row): array
    {
        $raw = $row['services_json'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ validation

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
        if (!is_string($value) || !in_array(strtolower(trim($value)), ['sandbox', 'live'], true)) {
            throw new \InvalidArgumentException('mode must be sandbox or live');
        }
        return strtolower(trim($value));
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

    /** @param array<string, mixed> $entry */
    private function normalizeCredential(array $entry, string $field, string $current): string
    {
        if (!array_key_exists($field, $entry)) {
            return $current;
        }
        $value = $entry[$field];
        if ($value === null) {
            return $current;
        }
        if (!is_string($value) || strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' must be a string of at most 512 characters');
        }
        $trimmed = trim($value);
        // The masked form round-tripped from the admin UI keeps the secret.
        if ($trimmed === '' || str_contains($trimmed, '•') || str_contains($trimmed, '****')) {
            return $current;
        }
        return $trimmed;
    }

    /** @return list<string> */
    private function normalizeServices(string $carrier, mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('services must be a list of service codes');
        }
        $catalog = FakeCarrierTransport::SERVICES[$carrier] ?? [];
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || !isset($catalog[$item])) {
                throw new \InvalidArgumentException('services contains a code not offered by carrier ' . $carrier);
            }
            if (!in_array($item, $out, true)) {
                $out[] = $item;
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
