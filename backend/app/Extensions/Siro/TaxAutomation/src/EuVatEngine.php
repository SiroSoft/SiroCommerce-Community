<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TaxAutomation;

/**
 * EU VAT / OSS rules engine (pure, rig-verifiable).
 *
 * The engine decides WHICH country's rate applies and whether reverse
 * charge / OSS applies; the rate VALUES come from the merchant-configured
 * rate table passed in. This package ships NO default legal rates: a
 * missing rate yields tax 0 plus a `rate_not_configured:CC` warning, never
 * an invented percentage. The merchant must verify and configure rates for
 * every country they sell into.
 *
 * VAT ID checks are FORMAT checks only (prefix + shape per country). They
 * do not query VIES and do not prove an id is registered or belongs to the
 * buyer; a live VIES check is future work and is flagged in the output.
 */
final class EuVatEngine
{
    /** @var list<string> EU member states (ISO 3166-1 alpha-2; Greece = GR, VAT prefix EL) */
    public const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR',
        'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK',
        'SI', 'ES', 'SE',
    ];

    /**
     * VAT ID format per EU country (national part, without the country
     * prefix). Format only — see class docblock.
     *
     * @var array<string, string>
     */
    private const VAT_ID_PATTERNS = [
        'AT' => '/^U\d{8}$/',
        'BE' => '/^[01]\d{9}$/',
        'BG' => '/^\d{9,10}$/',
        'CY' => '/^\d{8}[A-Z]$/',
        'CZ' => '/^\d{8,10}$/',
        'DE' => '/^\d{9}$/',
        'DK' => '/^\d{8}$/',
        'EE' => '/^\d{9}$/',
        'GR' => '/^\d{9}$/',
        'ES' => '/^[A-Z0-9]\d{7}[A-Z0-9]$/',
        'FI' => '/^\d{8}$/',
        'FR' => '/^[A-Z0-9]{2}\d{9}$/',
        'HR' => '/^\d{11}$/',
        'HU' => '/^\d{8}$/',
        'IE' => '/^(\d{7}[A-Z]{1,2}|\d[A-Z]\d{5}[A-Z])$/',
        'IT' => '/^\d{11}$/',
        'LT' => '/^(\d{9}|\d{12})$/',
        'LU' => '/^\d{8}$/',
        'LV' => '/^\d{11}$/',
        'MT' => '/^\d{8}$/',
        'NL' => '/^\d{9}B\d{2}$/',
        'PL' => '/^\d{10}$/',
        'PT' => '/^\d{9}$/',
        'RO' => '/^\d{2,10}$/',
        'SE' => '/^\d{12}$/',
        'SI' => '/^\d{8}$/',
        'SK' => '/^\d{10}$/',
    ];

    public static function isEu(string $country): bool
    {
        return in_array($country, self::EU_COUNTRIES, true);
    }

    /** VAT prefix for a country (Greece uses EL, everyone else the ISO code). */
    public static function vatPrefix(string $country): string
    {
        return $country === 'GR' ? 'EL' : $country;
    }

    /**
     * Format-validate a VAT ID for the given (destination) country.
     * Accepts the id with or without its country prefix; spaces/dots/dashes
     * are ignored. Returns false for non-EU countries.
     */
    public static function vatIdFormatValid(string $country, string $vatId): bool
    {
        $pattern = self::VAT_ID_PATTERNS[$country] ?? null;
        if ($pattern === null) {
            return false;
        }
        $normalized = strtoupper(str_replace([' ', '.', '-'], '', trim($vatId)));
        $prefix = self::vatPrefix($country);
        if (str_starts_with($normalized, $prefix)) {
            $normalized = substr($normalized, strlen($prefix));
        }
        return preg_match($pattern, $normalized) === 1;
    }

    /**
     * Calculate tax for one amount.
     *
     * @param array{
     *     origin_country: string, destination_country: string, amount_minor: int,
     *     customer_type: string, vat_id: string, prices_include_tax: bool,
     *     oss_enabled: bool, oss_ytd_minor: int, oss_threshold_minor: int
     * } $input
     * @param array<string, int> $ratesByCountry configured rate basis points per country (one tax class)
     * @return array<string, mixed>
     */
    public function calculate(array $input, array $ratesByCountry): array
    {
        $origin = $input['origin_country'];
        $destination = $input['destination_country'];
        $amount = $input['amount_minor'];
        $warnings = [];

        $originEu = self::isEu($origin);
        $destinationEu = self::isEu($destination);
        $crossBorder = $origin !== $destination;
        $isB2b = $input['customer_type'] === 'b2b';
        $vatId = trim($input['vat_id']);
        $vatIdValid = $vatId !== '' && self::vatIdFormatValid($destination, $vatId);
        if ($isB2b && $vatId !== '' && !$vatIdValid) {
            $warnings[] = 'vat_id_format_invalid';
        }
        if ($isB2b && $vatId === '') {
            $warnings[] = 'vat_id_missing';
        }

        $reverseCharge = false;
        $scheme = 'destination';
        $rateCountry = $destination;
        $ossApplies = false;
        $ossRequired = false;

        if (!$crossBorder) {
            $scheme = 'domestic';
            $rateCountry = $origin;
        } elseif ($originEu && $destinationEu) {
            if ($isB2b && $vatIdValid) {
                $scheme = 'reverse_charge';
                $reverseCharge = true;
                $rateCountry = '';
                $warnings[] = 'vat_id_format_only_not_vies_verified';
            } else {
                // Cross-border B2C (or B2B without a valid-format VAT ID)
                // inside the EU: destination rate under OSS. Below the
                // configured OSS threshold and without OSS registration,
                // origin rate may apply.
                $ossApplies = true;
                $projected = $input['oss_ytd_minor'] + $amount;
                $ossRequired = $projected > $input['oss_threshold_minor'];
                if (!$input['oss_enabled'] && !$ossRequired) {
                    $scheme = 'below_threshold_origin';
                    $rateCountry = $origin;
                    $ossApplies = false;
                } else {
                    $scheme = 'oss_destination';
                    $rateCountry = $destination;
                    if ($ossRequired && !$input['oss_enabled']) {
                        $warnings[] = 'oss_threshold_exceeded_registration_required';
                    }
                }
            }
        } elseif ($originEu) {
            $scheme = 'export_outside_eu';
            $rateCountry = '';
        } elseif ($destinationEu) {
            $scheme = 'destination';
            $rateCountry = $destination;
            $warnings[] = 'import_vat_or_ioss_may_apply';
        } else {
            $scheme = 'destination';
            $rateCountry = $destination;
        }

        $rateBp = null;
        if ($rateCountry !== '') {
            $rateBp = $ratesByCountry[$rateCountry] ?? null;
            if ($rateBp === null) {
                $warnings[] = 'rate_not_configured:' . $rateCountry;
            }
        } else {
            $rateBp = 0;
        }

        [$net, $tax, $gross] = $this->split($amount, $rateBp ?? 0, $input['prices_include_tax']);

        return [
            'scheme' => $scheme,
            'rate_country' => $rateCountry === '' ? null : $rateCountry,
            'rate_basis_points' => $rateBp,
            'amount_minor' => $amount,
            'net_minor' => $net,
            'tax_minor' => $tax,
            'gross_minor' => $gross,
            'prices_include_tax' => $input['prices_include_tax'],
            'reverse_charge' => $reverseCharge,
            'vat_id_format_valid' => $vatId === '' ? null : $vatIdValid,
            'oss' => [
                'applies' => $ossApplies,
                'required' => $ossRequired,
                'enabled' => $input['oss_enabled'],
                'ytd_minor' => $input['oss_ytd_minor'],
                'threshold_minor' => $input['oss_threshold_minor'],
                'remaining_minor' => max(0, $input['oss_threshold_minor'] - $input['oss_ytd_minor']),
            ],
            'warnings' => $warnings,
        ];
    }

    /** @return array{0: int, 1: int, 2: int} [net, tax, gross] in minor units */
    private function split(int $amount, int $rateBp, bool $pricesIncludeTax): array
    {
        if ($rateBp <= 0) {
            return [$amount, 0, $amount];
        }
        if ($pricesIncludeTax) {
            $net = (int) round($amount * 10000 / (10000 + $rateBp));
            return [$net, $amount - $net, $amount];
        }
        $tax = (int) round($amount * $rateBp / 10000);
        return [$amount, $tax, $amount + $tax];
    }
}
