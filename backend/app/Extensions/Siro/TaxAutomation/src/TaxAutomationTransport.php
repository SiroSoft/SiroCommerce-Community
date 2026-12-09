<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TaxAutomation;

/**
 * External tax-provider transport contract (Avalara / TaxJar).
 *
 * The shipped implementation is FakeTaxTransport: deterministic, offline,
 * `source: fake` in every payload. A live implementation must call the
 * provider with real merchant credentials and be verified against the
 * provider sandbox before replacing the fake — nothing here has been
 * live-verified against Avalara or TaxJar.
 *
 * Settings passed here are the INTERNAL row (credentials included);
 * transports must never echo credentials back.
 */
interface TaxAutomationTransport
{
    /**
     * @param array<string, mixed> $settings internal settings row
     * @param array<string, mixed> $input normalized calculation input
     * @param array<string, int> $ratesByCountry merchant-configured rates (basis points)
     * @return array<string, mixed> calculation result (see EuVatEngine::calculate shape)
     */
    public function calculate(string $provider, array $settings, array $input, array $ratesByCountry): array;
}
