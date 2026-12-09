<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShippoShipping;

/**
 * Deterministic offline Shippo transport (the default until a token is
 * configured).
 *
 * Rates are a pure function of carrier + service + zone + billable weight
 * (max of actual and volumetric weight, L×W×H cm / 5000), so the same input
 * always quotes the same amount — rig-verifiable without a Shippo account.
 * Service tokens mirror Shippo servicelevel tokens (usps_priority, ...).
 * These are ESTIMATES for wiring and UX, never a carrier's real price:
 * every payload carries `source: fake` and the settings mode, and the
 * README states live verification still needs a real Shippo token.
 */
final class FakeShippoTransport implements ShippoTransport
{
    /**
     * Service catalog per carrier: Shippo servicelevel token =>
     * [label, base_minor, per_kg_minor, eta_days_min, eta_days_max].
     * Amounts are fake minor units of the quote currency.
     *
     * @var array<string, array<string, array{label: string, base_minor: int, per_kg_minor: int, eta_days_min: int, eta_days_max: int}>>
     */
    public const SERVICES = [
        'usps' => [
            'usps_ground_advantage' => ['label' => 'USPS Ground Advantage', 'base_minor' => 850, 'per_kg_minor' => 320, 'eta_days_min' => 2, 'eta_days_max' => 5],
            'usps_priority' => ['label' => 'USPS Priority Mail', 'base_minor' => 1250, 'per_kg_minor' => 480, 'eta_days_min' => 1, 'eta_days_max' => 3],
            'usps_priority_express' => ['label' => 'USPS Priority Mail Express', 'base_minor' => 2900, 'per_kg_minor' => 900, 'eta_days_min' => 1, 'eta_days_max' => 2],
        ],
        'ups' => [
            'ups_ground' => ['label' => 'UPS Ground', 'base_minor' => 1100, 'per_kg_minor' => 410, 'eta_days_min' => 1, 'eta_days_max' => 5],
            'ups_2nd_day_air' => ['label' => 'UPS 2nd Day Air', 'base_minor' => 2400, 'per_kg_minor' => 820, 'eta_days_min' => 2, 'eta_days_max' => 2],
            'ups_next_day_air' => ['label' => 'UPS Next Day Air', 'base_minor' => 3900, 'per_kg_minor' => 1250, 'eta_days_min' => 1, 'eta_days_max' => 1],
        ],
        'fedex' => [
            'fedex_ground' => ['label' => 'FedEx Ground', 'base_minor' => 1050, 'per_kg_minor' => 390, 'eta_days_min' => 1, 'eta_days_max' => 5],
            'fedex_2_day' => ['label' => 'FedEx 2Day', 'base_minor' => 2300, 'per_kg_minor' => 790, 'eta_days_min' => 2, 'eta_days_max' => 2],
            'fedex_priority_overnight' => ['label' => 'FedEx Priority Overnight', 'base_minor' => 4100, 'per_kg_minor' => 1320, 'eta_days_min' => 1, 'eta_days_max' => 1],
        ],
        'dhl_express' => [
            'dhl_express_worldwide' => ['label' => 'DHL Express Worldwide', 'base_minor' => 4200, 'per_kg_minor' => 1100, 'eta_days_min' => 2, 'eta_days_max' => 4],
            'dhl_express_12' => ['label' => 'DHL Express 12:00', 'base_minor' => 5100, 'per_kg_minor' => 1350, 'eta_days_min' => 1, 'eta_days_max' => 3],
        ],
    ];

    /** @var array<string, string> carrier => tracking-number prefix */
    private const TRACKING_PREFIX = ['usps' => '9400', 'ups' => '1Z', 'fedex' => 'FDX', 'dhl_express' => 'DHL'];

    /** @var array<string, list<string>> coarse regions for the zone multiplier */
    private const REGIONS = [
        'eu' => ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'CH', 'NO'],
        'asean' => ['VN', 'SG', 'MY', 'TH', 'ID', 'PH', 'BN', 'KH', 'LA', 'MM'],
        'north_america' => ['US', 'CA', 'MX'],
        'east_asia' => ['JP', 'KR', 'CN', 'HK', 'TW'],
        'oceania' => ['AU', 'NZ'],
    ];

    /** @var array<string, float> */
    private const ZONE_MULTIPLIER = ['domestic' => 1.0, 'regional' => 1.6, 'international' => 2.4];

    public function quote(array $settings, array $shipment): array
    {
        $enabledCarriers = $this->stringList($settings['carriers'] ?? null);
        $zone = self::zone($this->str($shipment, 'origin_country'), $this->str($shipment, 'destination_country'));
        $billableGrams = self::billableWeightGrams($shipment);
        $billableKg = max(0.5, ceil($billableGrams / 500) * 0.5);
        $currency = $this->str($shipment, 'currency', 'USD');
        $mode = $this->str($settings, 'mode', 'test');

        $rates = [];
        foreach (self::SERVICES as $carrier => $catalog) {
            if ($enabledCarriers !== [] && !in_array($carrier, $enabledCarriers, true)) {
                continue;
            }
            foreach ($catalog as $code => $service) {
                $amount = (int) round(($service['base_minor'] + $service['per_kg_minor'] * $billableKg) * self::ZONE_MULTIPLIER[$zone]);
                $etaExtra = $zone === 'international' ? 2 : ($zone === 'regional' ? 1 : 0);
                $rates[] = [
                    'rate_id' => 'fake-rate-' . substr(hash('sha256', $carrier . ':' . $code . ':' . $zone . ':' . $billableGrams . ':' . $currency), 0, 24),
                    'carrier' => $carrier,
                    'service' => $code,
                    'service_label' => $service['label'],
                    'amount_minor' => $amount,
                    'currency' => $currency,
                    'eta_days_min' => $service['eta_days_min'] + $etaExtra,
                    'eta_days_max' => $service['eta_days_max'] + $etaExtra,
                    'zone' => $zone,
                    'billable_weight_g' => $billableGrams,
                    'source' => 'fake',
                    'mode' => $mode,
                ];
            }
        }
        usort($rates, static fn (array $a, array $b): int => $a['amount_minor'] <=> $b['amount_minor']);
        return $rates;
    }

    public function purchaseLabel(array $settings, array $shipment): array
    {
        $carrier = $this->str($shipment, 'carrier');
        $service = $this->str($shipment, 'service');
        $rateId = $this->str($shipment, 'rate_id');
        // Fake rate ids are a deterministic hash of carrier + service +
        // zone + billable weight + currency, so a rate_id on its own is
        // resolved by matching it in a fresh quote for the same shipment
        // fields — carrier/service are not required with it. Without a
        // rate_id, carrier + service select the rate instead.
        $matched = null;
        foreach ($this->quote($settings, $shipment) as $rate) {
            $isMatch = $rateId !== ''
                ? ($rate['rate_id'] ?? null) === $rateId
                : (($rate['carrier'] ?? null) === $carrier && ($rate['service'] ?? null) === $service);
            if ($isMatch) {
                $matched = $rate;
                break;
            }
        }
        if ($matched === null) {
            throw new \InvalidArgumentException($rateId !== ''
                ? 'rate_id not found for this shipment; request a new quote'
                : 'service is not offered by carrier ' . $carrier);
        }
        $matchedCarrier = $this->str($matched, 'carrier');
        $matchedService = $this->str($matched, 'service');
        if (($carrier !== '' && $carrier !== $matchedCarrier)
            || ($service !== '' && $service !== $matchedService)) {
            throw new \InvalidArgumentException('rate_id does not match carrier/service');
        }
        $carrier = $matchedCarrier;
        $service = $matchedService;
        $amount = is_int($matched['amount_minor'] ?? null) ? $matched['amount_minor'] : 0;
        $rateId = $this->str($matched, 'rate_id', $rateId);
        $seed = $carrier . ':' . $service . ':' . $this->str($shipment, 'order_ref')
            . ':' . $this->str($shipment, 'destination_country') . ':' . $this->str($shipment, 'destination_postal_code');
        $tracking = (self::TRACKING_PREFIX[$carrier] ?? 'SHP')
            . str_pad((string) (abs(crc32($seed)) % 10000000000), 10, '0', STR_PAD_LEFT);
        return [
            'transaction_id' => 'fake-txn-' . substr(hash('sha256', 'txn:' . $seed), 0, 24),
            'shipment_id' => 'fake-shp-' . substr(hash('sha256', 'shp:' . $seed), 0, 24),
            'rate_id' => $rateId,
            'carrier' => $carrier,
            'service' => $service,
            'service_label' => $this->str($matched, 'service_label', $service),
            'tracking_number' => $tracking,
            'status' => 'label_purchased',
            'amount_minor' => $amount,
            'currency' => $this->str($matched, 'currency', $this->str($shipment, 'currency', 'USD')),
            // No real label document exists offline; label_url is the fake
            // reference a live transport would replace with a document URL.
            'label_url' => 'fake-label:' . $tracking,
            'label_format' => $this->str($settings, 'label_file_type', 'PDF'),
            'source' => 'fake',
            'mode' => $this->str($settings, 'mode', 'test'),
        ];
    }

    public function refund(array $settings, array $shipmentRow): array
    {
        return [
            'refund_id' => 'fake-refund-' . substr(hash('sha256', 'refund:' . $this->str($shipmentRow, 'shippo_transaction_id')), 0, 24),
            'status' => 'SUCCESS',
            'source' => 'fake',
            'mode' => $this->str($settings, 'mode', 'test'),
        ];
    }

    public function track(array $settings, string $carrier, string $trackingNumber): array
    {
        // Deterministic progression: the same tracking number always reports
        // the same status, so tests and demos are stable offline.
        $stages = ['pre_transit', 'transit', 'delivered'];
        $index = abs(crc32($carrier . ':' . $trackingNumber)) % count($stages);
        $status = $stages[$index];
        $descriptions = [
            'pre_transit' => 'Label created',
            'transit' => 'Package in transit',
            'delivered' => 'Delivered',
        ];
        $events = [];
        for ($i = 0; $i <= $index; $i++) {
            $events[] = [
                'status' => $stages[$i],
                'description' => $descriptions[$stages[$i]],
                'occurred_at' => null,
            ];
        }
        return [
            'carrier' => $carrier,
            'tracking_number' => $trackingNumber,
            'status' => $status,
            'events' => $events,
            'source' => 'fake',
            'mode' => $this->str($settings, 'mode', 'test'),
        ];
    }

    public static function zone(string $originCountry, string $destinationCountry): string
    {
        if ($originCountry !== '' && $originCountry === $destinationCountry) {
            return 'domestic';
        }
        foreach (self::REGIONS as $countries) {
            if (in_array($originCountry, $countries, true) && in_array($destinationCountry, $countries, true)) {
                return 'regional';
            }
        }
        return 'international';
    }

    /** @param array<string, mixed> $shipment */
    public static function billableWeightGrams(array $shipment): int
    {
        $actual = is_int($shipment['weight_g'] ?? null) ? $shipment['weight_g'] : 0;
        $length = is_numeric($shipment['length_cm'] ?? null) ? (float) $shipment['length_cm'] : 0.0;
        $width = is_numeric($shipment['width_cm'] ?? null) ? (float) $shipment['width_cm'] : 0.0;
        $height = is_numeric($shipment['height_cm'] ?? null) ? (float) $shipment['height_cm'] : 0.0;
        $volumetric = ($length > 0 && $width > 0 && $height > 0)
            ? (int) ceil($length * $width * $height / 5000 * 1000)
            : 0;
        return max($actual, $volumetric);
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
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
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
}
