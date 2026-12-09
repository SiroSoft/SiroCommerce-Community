<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShippoShipping;

/**
 * Real Shippo API transport (https://api.goshippo.com).
 *
 * NOT live-verified: no real Shippo test or live token has been exercised
 * against this implementation yet. The request/response mapping follows
 * Shippo's documented API (shipments -> rates, transactions for labels,
 * refunds for label cancellation, tracks for tracking) and is unit-tested
 * through an injected HTTP callable, but a merchant must verify with a
 * Shippo test token (mode=test) before trusting it in production.
 *
 * The API token travels only in the Authorization header; it is never
 * logged or echoed in payloads or exception messages.
 */
final class HttpShippoTransport implements ShippoTransport
{
    private const BASE_URL = 'https://api.goshippo.com';
    private const API_VERSION = '2018-02-08';

    /** @var null|\Closure(string, string, array<string, string>, array<string, mixed>|null): array{status: int, body: array<string, mixed>} */
    private readonly ?\Closure $http;

    /**
     * @param null|callable(string, string, array<string, string>, array<string, mixed>|null): array{status: int, body: array<string, mixed>} $http
     *        Injectable for tests; defaults to cURL.
     */
    public function __construct(?callable $http = null)
    {
        $this->http = $http !== null ? \Closure::fromCallable($http) : null;
    }

    public function quote(array $settings, array $shipment): array
    {
        $response = $this->request($settings, 'POST', '/shipments/', [
            'address_from' => $this->addressFrom($settings, $shipment),
            'address_to' => $this->addressTo($shipment),
            'parcels' => [$this->parcel($shipment)],
            'async' => false,
        ]);
        $ratesRaw = $response['rates'] ?? null;
        if (!is_array($ratesRaw)) {
            throw new \RuntimeException('Shippo quote failed: no rates in response');
        }
        $enabledCarriers = $this->stringList($settings['carriers'] ?? null);
        $zone = FakeShippoTransport::zone(
            $this->str($shipment, 'origin_country'),
            $this->str($shipment, 'destination_country'),
        );
        $billable = FakeShippoTransport::billableWeightGrams($shipment);
        $rates = [];
        foreach ($ratesRaw as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $rate = $this->cleanRow($raw);
            $carrier = self::normalizeProvider($this->str($rate, 'provider'));
            if ($enabledCarriers !== [] && !in_array($carrier, $enabledCarriers, true)) {
                continue;
            }
            $serviceLevel = is_array($rate['servicelevel'] ?? null) ? $this->cleanRow($rate['servicelevel']) : [];
            $eta = is_numeric($rate['estimated_days'] ?? null) ? (int) $rate['estimated_days'] : 0;
            $rates[] = [
                'rate_id' => $this->str($rate, 'object_id'),
                'carrier' => $carrier,
                'service' => $this->str($serviceLevel, 'token'),
                'service_label' => $this->str($serviceLevel, 'name', $this->str($serviceLevel, 'token')),
                'amount_minor' => self::amountToMinor($rate['amount'] ?? null),
                'currency' => strtoupper($this->str($rate, 'currency', $this->str($shipment, 'currency', 'USD'))),
                'eta_days_min' => $eta,
                'eta_days_max' => $eta,
                'zone' => $zone,
                'billable_weight_g' => $billable,
                'source' => 'shippo',
                'mode' => $this->str($settings, 'mode', 'test'),
            ];
        }
        usort($rates, static fn (array $a, array $b): int => $a['amount_minor'] <=> $b['amount_minor']);
        return $rates;
    }

    public function purchaseLabel(array $settings, array $shipment): array
    {
        $rateId = $this->str($shipment, 'rate_id');
        if ($rateId === '') {
            throw new \InvalidArgumentException('rate_id is required to purchase a Shippo label (quote first)');
        }
        $response = $this->request($settings, 'POST', '/transactions/', [
            'rate' => $rateId,
            'label_file_type' => $this->str($settings, 'label_file_type', 'PDF'),
            'async' => false,
        ]);
        $status = strtoupper($this->str($response, 'status'));
        if ($status !== 'SUCCESS') {
            throw new \RuntimeException('Shippo label purchase failed with status ' . ($status !== '' ? $status : 'unknown'));
        }
        // Buy the rate directly: carrier/service hints are optional with a
        // rate_id (a fresh quote would mint different rate ids), so fill
        // them from the transaction's rate object when Shippo returns one.
        $rate = is_array($response['rate'] ?? null) ? $this->cleanRow($response['rate']) : [];
        $serviceLevel = is_array($rate['servicelevel'] ?? null) ? $this->cleanRow($rate['servicelevel']) : [];
        $service = $this->str($shipment, 'service', $this->str($serviceLevel, 'token'));
        return [
            'transaction_id' => $this->str($response, 'object_id'),
            'shipment_id' => $this->str($shipment, 'shippo_shipment_id'),
            'rate_id' => $rateId,
            'carrier' => $this->str($shipment, 'carrier', self::normalizeProvider($this->str($rate, 'provider'))),
            'service' => $service,
            'service_label' => $this->str($shipment, 'service_label', $this->str($serviceLevel, 'name', $service)),
            'tracking_number' => $this->str($response, 'tracking_number'),
            'status' => 'label_purchased',
            // Rate amount is major units; the shipment fallback is already
            // minor units and must not go through amountToMinor again.
            'amount_minor' => array_key_exists('amount', $rate)
                ? self::amountToMinor($rate['amount'])
                : (is_int($shipment['amount_minor'] ?? null) ? $shipment['amount_minor'] : 0),
            'currency' => strtoupper($this->str($rate, 'currency', $this->str($shipment, 'currency', 'USD'))),
            'label_url' => $this->str($response, 'label_url'),
            'label_format' => $this->str($settings, 'label_file_type', 'PDF'),
            'source' => 'shippo',
            'mode' => $this->str($settings, 'mode', 'test'),
        ];
    }

    public function refund(array $settings, array $shipmentRow): array
    {
        $transactionId = $this->str($shipmentRow, 'shippo_transaction_id');
        if ($transactionId === '') {
            throw new \InvalidArgumentException('shipment has no Shippo transaction to refund');
        }
        $response = $this->request($settings, 'POST', '/refunds/', [
            'transaction' => $transactionId,
            'async' => false,
        ]);
        return [
            'refund_id' => $this->str($response, 'object_id'),
            'status' => strtoupper($this->str($response, 'status', 'PENDING')),
            'source' => 'shippo',
            'mode' => $this->str($settings, 'mode', 'test'),
        ];
    }

    public function track(array $settings, string $carrier, string $trackingNumber): array
    {
        $response = $this->request(
            $settings,
            'GET',
            '/tracks/' . rawurlencode($carrier) . '/' . rawurlencode($trackingNumber),
            null,
        );
        $current = is_array($response['tracking_status'] ?? null) ? $this->cleanRow($response['tracking_status']) : [];
        $events = [];
        $history = $response['tracking_history'] ?? null;
        if (is_array($history)) {
            foreach ($history as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $event = $this->cleanRow($raw);
                $events[] = [
                    'status' => self::normalizeTrackingStatus($this->str($event, 'status')),
                    'description' => $this->str($event, 'status_details'),
                    'occurred_at' => $this->str($event, 'status_date') !== '' ? $this->str($event, 'status_date') : null,
                ];
            }
        }
        return [
            'carrier' => $carrier,
            'tracking_number' => $trackingNumber,
            'status' => self::normalizeTrackingStatus($this->str($current, 'status')),
            'events' => $events,
            'source' => 'shippo',
            'mode' => $this->str($settings, 'mode', 'test'),
        ];
    }

    /** Shippo provider names ("USPS", "DHL Express") -> carrier codes (usps, dhl_express). */
    public static function normalizeProvider(string $provider): string
    {
        $carrier = str_replace([' ', '-'], '_', strtolower(trim($provider)));
        return $carrier === 'dhl' ? 'dhl_express' : $carrier;
    }

    /** Shippo tracking statuses: UNKNOWN, PRE_TRANSIT, TRANSIT, DELIVERED, RETURNED, FAILURE. */
    public static function normalizeTrackingStatus(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'PRE_TRANSIT' => 'pre_transit',
            'TRANSIT' => 'transit',
            'DELIVERED' => 'delivered',
            'RETURNED' => 'returned',
            'FAILURE' => 'failure',
            default => 'unknown',
        };
    }

    /**
     * Shippo amounts are decimal strings in major units ("12.34"). Minor
     * conversion assumes a 2-decimal currency; zero-decimal currencies
     * (JPY, VND, ...) are a documented limitation.
     */
    public static function amountToMinor(mixed $amount): int
    {
        if (is_int($amount)) {
            return $amount * 100;
        }
        if (is_float($amount) || (is_string($amount) && is_numeric(trim($amount)))) {
            return (int) round(((float) $amount) * 100);
        }
        return 0;
    }

    // --------------------------------------------------------------- request

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(array $settings, string $method, string $path, ?array $body): array
    {
        $token = $this->str($settings, 'api_token');
        if ($token === '') {
            throw new \RuntimeException('Shippo API token is not configured');
        }
        $headers = [
            'Authorization' => 'ShippoToken ' . $token,
            'Shippo-Version' => self::API_VERSION,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        $result = $this->http !== null
            ? ($this->http)($method, self::BASE_URL . $path, $headers, $body)
            : $this->curl($method, self::BASE_URL . $path, $headers, $body);
        $status = $result['status'];
        if ($status < 200 || $status >= 300) {
            // Status only: Shippo error bodies can echo request data, and the
            // token must never reach logs or API responses.
            throw new \RuntimeException('Shippo API request failed with HTTP ' . $status);
        }
        return $result['body'];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function curl(string $method, string $url, array $headers, ?array $body): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('ext-curl is required for the Shippo HTTP transport');
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('Shippo API request could not start');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method === 'GET' ? 'GET' : 'POST',
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($raw)) {
            throw new \RuntimeException('Shippo API request failed (network)');
        }
        $decoded = json_decode($raw, true);
        return ['status' => $status, 'body' => is_array($decoded) ? $this->cleanRow($decoded) : []];
    }

    // --------------------------------------------------------------- payload

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $shipment
     * @return array<string, string>
     */
    private function addressFrom(array $settings, array $shipment): array
    {
        return array_filter([
            'name' => $this->str($settings, 'origin_name', 'Store'),
            'street1' => $this->str($settings, 'origin_street1'),
            'city' => $this->str($settings, 'origin_city'),
            'state' => $this->str($settings, 'origin_state'),
            'zip' => $this->str($settings, 'origin_postal_code'),
            'country' => $this->str($shipment, 'origin_country', $this->str($settings, 'origin_country')),
            'phone' => $this->str($settings, 'origin_phone'),
            'email' => $this->str($settings, 'origin_email'),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @param array<string, mixed> $shipment
     * @return array<string, string>
     */
    private function addressTo(array $shipment): array
    {
        return array_filter([
            'name' => $this->str($shipment, 'destination_name', 'Customer'),
            'street1' => $this->str($shipment, 'destination_street1'),
            'city' => $this->str($shipment, 'destination_city'),
            'state' => $this->str($shipment, 'destination_state'),
            'zip' => $this->str($shipment, 'destination_postal_code'),
            'country' => $this->str($shipment, 'destination_country'),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @param array<string, mixed> $shipment
     * @return array<string, mixed>
     */
    private function parcel(array $shipment): array
    {
        $weight = is_int($shipment['weight_g'] ?? null) ? $shipment['weight_g'] : 0;
        return [
            'length' => $this->dimension($shipment, 'length_cm'),
            'width' => $this->dimension($shipment, 'width_cm'),
            'height' => $this->dimension($shipment, 'height_cm'),
            'distance_unit' => 'cm',
            'weight' => (string) max(1, $weight),
            'mass_unit' => 'g',
        ];
    }

    /** @param array<string, mixed> $shipment */
    private function dimension(array $shipment, string $key): string
    {
        $value = $shipment[$key] ?? null;
        $number = is_numeric($value) ? (float) $value : 0.0;
        // Shippo requires positive dimensions; default a small parcel side.
        return (string) ($number > 0 ? $number : 10);
    }

    /** @param array<string, mixed> $row */
    private function str(array $row, string $key, string $default = ''): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $default;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }
        return $out;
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
