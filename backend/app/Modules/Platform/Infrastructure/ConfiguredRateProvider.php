<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Extension\ExtensionRegistry;
use App\Modules\Shipping\Contracts\RateProvider;
use App\Support\Arr;
use Siro\Core\Env;

/**
 * RateProvider that honors the configured shipping provider.
 *
 * The checkout quote (QuoteService -> PricingEngine) used to price shipping
 * through the default provider (0) no matter what SHIPPING_PROVIDER said,
 * so the PDP estimate could show the flat rate while checkout charged
 * something else. When SHIPPING_PROVIDER=flat this provider delegates to
 * the registered 'flat' extension provider, so the quote, the PDP estimate
 * and place-order all price the same flat rate from the same scoped
 * settings — and the order charges exactly what the quote showed.
 *
 * Any other provider value keeps the previous default behaviour exactly.
 * A configured-but-unavailable flat provider fails loudly: silently
 * falling back to 0 would charge free shipping the merchant never set.
 */
final class ConfiguredRateProvider implements RateProvider
{
    public function __construct(private readonly ?DefaultRateProvider $fallback = null) {}

    /**
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    public function quote(array $context): array
    {
        $provider = strtolower(trim((string) Env::get('SHIPPING_PROVIDER', 'native')));
        if ($provider === 'flat') {
            return $this->flatRates($context);
        }
        if ($provider === 'table') {
            return $this->tableRates($context);
        }
        return $this->fallback()->quote($context);
    }

    private function fallback(): DefaultRateProvider
    {
        return $this->fallback ?? new DefaultRateProvider();
    }

    /**
     * Flat-rate rows from the registered 'flat' extension provider,
     * normalized to the RateProvider shape PricingEngine selects from.
     *
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    private function flatRates(array $context): array
    {
        $provider = ExtensionRegistry::shippings()['flat'] ?? null;
        if ($provider === null) {
            throw new \RuntimeException('Flat-rate shipping provider is not available');
        }
        $nested = is_array($context['context'] ?? null) ? $context['context'] : $context;
        $scope = $this->stringRow(is_array($nested['scope'] ?? null) ? $nested['scope'] : []);
        $currency = strtoupper(Arr::str($scope, 'currency', 'VND'));
        if ($currency === '') $currency = 'VND';
        $subtotal = 0;
        $qty = 0;
        /** @var array<int, mixed> $rawLines */
        $rawLines = is_array($context['lines'] ?? null) ? $context['lines'] : [];
        foreach ($rawLines as $line) {
            if (!is_array($line)) continue;
            $row = $this->stringRow($line);
            $lineQty = max(0, Arr::int($row, 'qty'));
            $unit = max(0, Arr::int($row, 'unit_price_minor'));
            $subtotal += $lineQty * $unit;
            $qty += $lineQty;
        }
        /** @var array<int, mixed> $rates */
        $rates = $provider->getRates(
            ['subtotal_minor' => $subtotal, 'qty' => $qty],
            ['scope' => $scope, 'currency' => $currency],
        );
        $methods = [];
        foreach ($rates as $rate) {
            if (!is_array($rate)) continue;
            $row = $this->stringRow($rate);
            $code = trim(is_string($row['id'] ?? null) ? $row['id'] : '');
            $amount = $row['amount_minor'] ?? null;
            if ($code === '' || !is_numeric($amount) || (int) $amount < 0) continue;
            $label = trim(is_string($row['label'] ?? null) ? $row['label'] : '');
            $methods[] = [
                'code' => $code,
                'name' => $label !== '' ? $label : $code,
                'amount_minor' => (int) $amount,
                'currency' => $currency,
                'provider' => 'flat',
                'evidence' => ['free_over_minor' => $row['free_over_minor'] ?? null],
            ];
        }
        if ($methods === []) throw new \RuntimeException('No shipping rate available');
        return $methods;
    }

    /**
     * Table-rate rows from the registered 'table' extension provider
     * (siro/table-rate-shipping), normalized like flatRates(). The
     * shipment carries subtotal, item count, total variant weight and
     * the destination the quote was requested for; the provider prices
     * its zone/condition table and puts the shopper's selected rate
     * first, so PricingEngine charges exactly the picked rate.
     *
     * A configured-but-unavailable provider, or a table with no rate
     * for the destination, fails loudly — silently charging 0 would
     * give free shipping the merchant never set. Merchants who want a
     * catch-all define a '*' country zone.
     *
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    private function tableRates(array $context): array
    {
        $provider = ExtensionRegistry::shippings()['table'] ?? null;
        if ($provider === null) {
            throw new \RuntimeException('Table-rate shipping provider is not available');
        }
        $nested = is_array($context['context'] ?? null) ? $context['context'] : $context;
        $scope = $this->stringRow(is_array($nested['scope'] ?? null) ? $nested['scope'] : []);
        $currency = strtoupper(Arr::str($scope, 'currency', 'VND'));
        if ($currency === '') $currency = 'VND';
        $destination = $this->stringRow(is_array($nested['destination'] ?? null) ? $nested['destination'] : []);
        $subtotal = 0;
        $qty = 0;
        $qtyByVariant = [];
        /** @var array<int, mixed> $rawLines */
        $rawLines = is_array($context['lines'] ?? null) ? $context['lines'] : [];
        foreach ($rawLines as $line) {
            if (!is_array($line)) continue;
            $row = $this->stringRow($line);
            $lineQty = max(0, Arr::int($row, 'qty'));
            $unit = max(0, Arr::int($row, 'unit_price_minor'));
            $subtotal += $lineQty * $unit;
            $qty += $lineQty;
            $variantId = Arr::str($row, 'variant_id');
            if ($variantId !== '' && $lineQty > 0) {
                $qtyByVariant[$variantId] = ($qtyByVariant[$variantId] ?? 0) + $lineQty;
            }
        }
        /** @var array<int, mixed> $rates */
        $rates = $provider->getRates(
            [
                'subtotal_minor' => $subtotal,
                'qty' => $qty,
                'item_count' => $qty,
                'weight_g' => $this->weightForVariants($qtyByVariant),
                'destination' => [
                    'country' => Arr::str($destination, 'country'),
                    'region' => Arr::str($destination, 'region'),
                ],
            ],
            ['scope' => $scope, 'currency' => $currency],
        );
        $methods = [];
        foreach ($rates as $rate) {
            if (!is_array($rate)) continue;
            $row = $this->stringRow($rate);
            $code = trim(is_string($row['id'] ?? null) ? $row['id'] : '');
            $amount = $row['amount_minor'] ?? null;
            if ($code === '' || !is_numeric($amount) || (int) $amount < 0) continue;
            $label = trim(is_string($row['label'] ?? null) ? $row['label'] : '');
            $methods[] = [
                'code' => $code,
                'name' => $label !== '' ? $label : $code,
                'amount_minor' => (int) $amount,
                'currency' => $currency,
                'provider' => 'table',
                'evidence' => [
                    'rate_id' => $row['rate_id'] ?? null,
                    'zone_name' => $row['zone_name'] ?? null,
                    'condition_type' => $row['condition_type'] ?? null,
                    'condition_value' => $row['condition_value'] ?? null,
                    'selected' => ($row['selected'] ?? false) === true,
                ],
            ];
        }
        if ($methods === []) throw new \RuntimeException('No shipping rate available for the destination');
        return $methods;
    }

    /** @param array<string, int> $qtyByVariant */
    private function weightForVariants(array $qtyByVariant): int
    {
        if ($qtyByVariant === []) {
            return 0;
        }
        $ids = array_keys($qtyByVariant);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = \Siro\Core\Database::connection()->prepare(
                'SELECT id, weight_g FROM product_variants WHERE id IN (' . $placeholders . ')'
            );
            if (!$stmt instanceof \PDOStatement) {
                return 0;
            }
            $stmt->execute($ids);
            $weight = 0;
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) continue;
                $variantId = is_string($row['id'] ?? null) ? $row['id'] : '';
                $unit = is_numeric($row['weight_g'] ?? null) ? max(0, (int) $row['weight_g']) : 0;
                $weight += $unit * ($qtyByVariant[$variantId] ?? 0);
            }
            return $weight;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @param array<mixed> $row
     * @return array<string, mixed>
     */
    private function stringRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) $clean[$key] = $value;
        }
        return $clean;
    }
}
