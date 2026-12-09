<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TaxAutomation;

/**
 * Deterministic offline Avalara/TaxJar transport (the shipped default).
 *
 * It applies the merchant-configured destination rate from the plugin rate
 * table — the same numbers the EU VAT engine would use — and labels the
 * result `source: fake` with a `provider_not_live_verified` warning. With
 * no configured rate it returns tax 0 plus `rate_not_configured:CC`; it
 * never invents a legal rate.
 */
final class FakeTaxTransport implements TaxAutomationTransport
{
    public function calculate(string $provider, array $settings, array $input, array $ratesByCountry): array
    {
        $destination = is_string($input['destination_country'] ?? null) ? $input['destination_country'] : '';
        $amount = is_int($input['amount_minor'] ?? null) ? $input['amount_minor'] : 0;
        $includeTax = ($input['prices_include_tax'] ?? false) === true;
        $rateBp = $ratesByCountry[$destination] ?? null;
        $warnings = ['provider_not_live_verified'];
        if ($rateBp === null) {
            $warnings[] = 'rate_not_configured:' . $destination;
        }
        $bp = $rateBp ?? 0;
        if ($bp <= 0) {
            [$net, $tax, $gross] = [$amount, 0, $amount];
        } elseif ($includeTax) {
            $net = (int) round($amount * 10000 / (10000 + $bp));
            [$tax, $gross] = [$amount - $net, $amount];
        } else {
            $tax = (int) round($amount * $bp / 10000);
            [$net, $gross] = [$amount, $amount + $tax];
        }
        return [
            'scheme' => 'provider_destination',
            'provider' => $provider,
            'rate_country' => $destination === '' ? null : $destination,
            'rate_basis_points' => $rateBp,
            'amount_minor' => $amount,
            'net_minor' => $net,
            'tax_minor' => $tax,
            'gross_minor' => $gross,
            'prices_include_tax' => $includeTax,
            'reverse_charge' => false,
            'vat_id_format_valid' => null,
            'oss' => [
                'applies' => false,
                'required' => false,
                'enabled' => ($settings['oss_enabled'] ?? false) === true,
                'ytd_minor' => is_int($input['oss_ytd_minor'] ?? null) ? $input['oss_ytd_minor'] : 0,
                'threshold_minor' => is_int($input['oss_threshold_minor'] ?? null) ? $input['oss_threshold_minor'] : 0,
                'remaining_minor' => 0,
            ],
            'warnings' => $warnings,
            'source' => 'fake',
            'mode' => is_string($settings['mode'] ?? null) ? $settings['mode'] : 'sandbox',
        ];
    }
}
