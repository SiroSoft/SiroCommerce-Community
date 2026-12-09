<?php

declare(strict_types=1);

namespace App\Extensions\Siro\IntlCarriers;

/**
 * Deterministic offline carrier transport (the shipped default).
 *
 * Rates are a pure function of carrier + service + zone + billable weight
 * (max of actual and volumetric weight, L×W×H cm / 5000), so the same input
 * always quotes the same amount — rig-verifiable without carrier accounts.
 * These are ESTIMATES for wiring and UX, never a carrier's real price:
 * every payload carries `source: fake` and the settings mode, and the
 * README states live verification still needs real carrier accounts.
 */
final class FakeCarrierTransport implements CarrierTransport
{
    /**
     * Service catalog per carrier: code => [label, base_minor, per_kg_minor,
     * eta_days_min, eta_days_max]. Amounts are fake minor units of the quote
     * currency; they exist so sorting/UX can be exercised deterministically.
     *
     * @var array<string, array<string, array{label: string, base_minor: int, per_kg_minor: int, eta_days_min: int, eta_days_max: int}>>
     */
    public const SERVICES = [
        'dhl' => [
            'express_worldwide' => ['label' => 'DHL Express Worldwide', 'base_minor' => 4200, 'per_kg_minor' => 1100, 'eta_days_min' => 2, 'eta_days_max' => 4],
            'express_12' => ['label' => 'DHL Express 12:00', 'base_minor' => 5100, 'per_kg_minor' => 1350, 'eta_days_min' => 1, 'eta_days_max' => 3],
            'economy_select' => ['label' => 'DHL Economy Select', 'base_minor' => 2600, 'per_kg_minor' => 700, 'eta_days_min' => 4, 'eta_days_max' => 8],
        ],
        'fedex' => [
            'international_priority' => ['label' => 'FedEx International Priority', 'base_minor' => 4500, 'per_kg_minor' => 1200, 'eta_days_min' => 2, 'eta_days_max' => 4],
            'international_economy' => ['label' => 'FedEx International Economy', 'base_minor' => 2900, 'per_kg_minor' => 780, 'eta_days_min' => 4, 'eta_days_max' => 7],
            'ground' => ['label' => 'FedEx Ground', 'base_minor' => 1400, 'per_kg_minor' => 380, 'eta_days_min' => 3, 'eta_days_max' => 6],
        ],
        'ups' => [
            'worldwide_express' => ['label' => 'UPS Worldwide Express', 'base_minor' => 4400, 'per_kg_minor' => 1150, 'eta_days_min' => 2, 'eta_days_max' => 4],
            'worldwide_saver' => ['label' => 'UPS Worldwide Saver', 'base_minor' => 3600, 'per_kg_minor' => 950, 'eta_days_min' => 3, 'eta_days_max' => 5],
            'standard' => ['label' => 'UPS Standard', 'base_minor' => 1700, 'per_kg_minor' => 450, 'eta_days_min' => 4, 'eta_days_max' => 8],
        ],
        'usps' => [
            'priority_mail_express_international' => ['label' => 'USPS Priority Mail Express International', 'base_minor' => 3800, 'per_kg_minor' => 900, 'eta_days_min' => 3, 'eta_days_max' => 5],
            'priority_mail_international' => ['label' => 'USPS Priority Mail International', 'base_minor' => 2400, 'per_kg_minor' => 620, 'eta_days_min' => 6, 'eta_days_max' => 10],
            'first_class_package_international' => ['label' => 'USPS First-Class Package International', 'base_minor' => 1500, 'per_kg_minor' => 420, 'eta_days_min' => 8, 'eta_days_max' => 16],
        ],
    ];

    /** @var array<string, string> carrier => tracking-number prefix */
    private const TRACKING_PREFIX = ['dhl' => 'DHL', 'fedex' => 'FDX', 'ups' => 'UPS', 'usps' => 'USPS'];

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

    public function quote(string $carrier, array $settings, array $shipment): array
    {
        $catalog = self::SERVICES[$carrier] ?? [];
        $enabledServices = $this->stringList($settings['services'] ?? null);
        $zone = self::zone($this->str($shipment, 'origin_country'), $this->str($shipment, 'destination_country'));
        $billableGrams = self::billableWeightGrams($shipment);
        $billableKg = max(0.5, ceil($billableGrams / 500) * 0.5);
        $currency = $this->str($shipment, 'currency', 'USD');
        $mode = $this->str($settings, 'mode', 'sandbox');

        $rates = [];
        foreach ($catalog as $code => $service) {
            if ($enabledServices !== [] && !in_array($code, $enabledServices, true)) {
                continue;
            }
            $amount = (int) round(($service['base_minor'] + $service['per_kg_minor'] * $billableKg) * self::ZONE_MULTIPLIER[$zone]);
            $etaExtra = $zone === 'international' ? 2 : ($zone === 'regional' ? 1 : 0);
            $rates[] = [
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
        usort($rates, static fn (array $a, array $b): int => $a['amount_minor'] <=> $b['amount_minor']);
        return $rates;
    }

    public function track(string $carrier, array $settings, string $trackingNumber): array
    {
        // Deterministic progression: the same tracking number always reports
        // the same status, so tests and demos are stable offline.
        $stages = ['created', 'in_transit', 'out_for_delivery', 'delivered'];
        $index = abs(crc32($carrier . ':' . $trackingNumber)) % count($stages);
        $status = $stages[$index];
        $descriptions = [
            'created' => 'Label created',
            'in_transit' => 'Package in transit',
            'out_for_delivery' => 'Out for delivery',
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
            'mode' => $this->str($settings, 'mode', 'sandbox'),
        ];
    }

    public function purchaseLabel(string $carrier, array $settings, array $shipment): array
    {
        $service = $this->str($shipment, 'service');
        $catalog = self::SERVICES[$carrier] ?? [];
        if ($service === '' || !isset($catalog[$service])) {
            throw new \InvalidArgumentException('service is not offered by carrier ' . $carrier);
        }
        $rates = $this->quote($carrier, $settings, $shipment);
        $amount = 0;
        $currency = $this->str($shipment, 'currency', 'USD');
        foreach ($rates as $rate) {
            if (($rate['service'] ?? null) === $service && is_int($rate['amount_minor'] ?? null)) {
                $amount = $rate['amount_minor'];
                break;
            }
        }
        $seed = $carrier . ':' . $service . ':' . $this->str($shipment, 'order_ref')
            . ':' . $this->str($shipment, 'destination_country') . ':' . $this->str($shipment, 'destination_postal_code');
        $tracking = (self::TRACKING_PREFIX[$carrier] ?? 'SHP') . str_pad((string) (abs(crc32($seed)) % 10000000000), 10, '0', STR_PAD_LEFT);
        return [
            'carrier' => $carrier,
            'service' => $service,
            'service_label' => $catalog[$service]['label'],
            'tracking_number' => $tracking,
            'status' => 'created',
            'amount_minor' => $amount,
            'currency' => $currency,
            'label_format' => 'pdf',
            // No real label document exists offline; label_ref is the fake
            // reference a live transport would replace with a document URL.
            'label_ref' => 'fake-label:' . $tracking,
            'source' => 'fake',
            'mode' => $this->str($settings, 'mode', 'sandbox'),
        ];
    }

    public function cancel(string $carrier, array $settings, string $trackingNumber): array
    {
        return [
            'carrier' => $carrier,
            'tracking_number' => $trackingNumber,
            'status' => 'cancelled',
            'source' => 'fake',
            'mode' => $this->str($settings, 'mode', 'sandbox'),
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
