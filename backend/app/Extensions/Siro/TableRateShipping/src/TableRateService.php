<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TableRateShipping;

use App\Repositories\CartRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Table-rate shipping (siro/table-rate-shipping): merchant-defined
 * shipping price tables.
 *
 * A zone matches a destination by country list (ISO codes or '*') and
 * an optional region list (empty = every region). A rate is one tier
 * inside a zone: a condition (total weight in grams, cart subtotal in
 * minor units, or item count), an inclusive [min, max] band (max null
 * = open-ended), a fixed price, an optional per-unit surcharge for
 * every started step above the band minimum, and an optional
 * free-over subtotal threshold. Rates carry their own currency and
 * only quote in that currency. Lower priority numbers win; the
 * shopper's selected rate (when still applicable) is quoted first.
 *
 * The backend is the source of truth for money: public rate lists and
 * the checkout quote both recompute amounts from these rows. A stored
 * cart selection only remembers WHICH rate was picked, never a trusted
 * price.
 */
final class TableRateService
{
    /** @var list<string> */
    public const CONDITION_TYPES = ['weight', 'subtotal', 'item_count'];

    public const MAX_ZONES = 200;
    public const MAX_RATES = 2000;
    public const MAX_IMPORT_ROWS = 1000;
    public const MAX_IMPORT_BYTES = 524288;
    private const MAX_MINOR = 2000000000;

    private const ZONE_COLUMNS = 'id, store_id, channel_id, name, countries, regions, priority, enabled, created_at, updated_at';
    private const RATE_COLUMNS = 'id, store_id, channel_id, zone_id, label, condition_type, min_value, max_value, price_minor, per_unit_minor, per_unit_step, free_over_minor, currency, priority, enabled, created_at, updated_at';
    private const SELECTION_COLUMNS = 'id, store_id, channel_id, cart_id, rate_id, country, region, amount_minor, currency, created_at, updated_at';

    /** @var list<string> */
    public const CSV_HEADER = [
        'zone_name', 'countries', 'regions', 'zone_priority', 'zone_enabled',
        'label', 'condition_type', 'min_value', 'max_value', 'price_minor',
        'per_unit_minor', 'per_unit_step', 'free_over_minor', 'currency',
        'priority', 'enabled',
    ];

    // -- admin: status ---------------------------------------------------

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $zones = $this->zones($scope);
        $rates = $this->rates($scope);
        $enabledZones = 0;
        foreach ($zones as $zone) {
            if ($zone['enabled'] === true) {
                $enabledZones++;
            }
        }
        $enabledRates = 0;
        foreach ($rates as $rate) {
            if ($rate['enabled'] === true) {
                $enabledRates++;
            }
        }
        $provider = strtolower(trim((string) (\Siro\Core\Env::get('SHIPPING_PROVIDER', 'native') ?? 'native')));
        return [
            'zones_total' => count($zones),
            'zones_enabled' => $enabledZones,
            'rates_total' => count($rates),
            'rates_enabled' => $enabledRates,
            'shipping_provider' => $provider,
            'provider_active' => $provider === 'table',
            'currency' => $scope->currency,
            'condition_types' => self::CONDITION_TYPES,
        ];
    }

    // -- admin: zones ----------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function zones(CommerceScope $scope): array
    {
        $rows = $this->fetchAll(
            'SELECT ' . self::ZONE_COLUMNS . ' FROM ext_table_rate_zones WHERE store_id = ? AND channel_id = ? ORDER BY priority ASC, name ASC',
            [$scope->storeId, $scope->channelId],
        );
        return array_map(fn (array $row): array => $this->presentZone($row), $rows);
    }

    /**
     * Create or update one zone. Saving the same payload twice is a
     * no-op result-wise (idempotent upsert by id, unique name per scope).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveZone(CommerceScope $scope, array $data): array
    {
        $valid = $this->validateZonePayload($data);
        $name = $valid['name'];
        $countries = $valid['countries'];
        $regions = $valid['regions'];
        $priority = $valid['priority'];
        $enabled = $valid['enabled'];
        $id = trim($this->str($data, 'id'));
        $now = date('Y-m-d H:i:s');

        $existing = $id !== '' ? $this->zoneById($scope, $id) : null;
        if ($id !== '' && $existing === null) {
            throw new \InvalidArgumentException('Zone not found');
        }
        $clash = $this->fetchOne(
            'SELECT id FROM ext_table_rate_zones WHERE store_id = ? AND channel_id = ? AND name = ? LIMIT 1',
            [$scope->storeId, $scope->channelId, $name],
        );
        if ($clash !== null && $this->str($clash, 'id') !== $id) {
            throw new \InvalidArgumentException('A zone with this name already exists');
        }

        if ($existing !== null) {
            $this->execute(
                'UPDATE ext_table_rate_zones SET name = ?, countries = ?, regions = ?, priority = ?, enabled = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?',
                [$name, $countries, $regions, $priority, $enabled, $now, $scope->storeId, $scope->channelId, $id],
            );
        } else {
            if (count($this->zones($scope)) >= self::MAX_ZONES) {
                throw new \InvalidArgumentException('Zone limit reached');
            }
            $id = Ids::new();
            Database::table('ext_table_rate_zones')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'name' => $name,
                'countries' => $countries,
                'regions' => $regions,
                'priority' => $priority,
                'enabled' => $enabled,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $saved = $this->zoneById($scope, $id);
        if ($saved === null) {
            throw new \RuntimeException('Zone could not be saved');
        }
        return $this->presentZone($saved);
    }

    /**
     * Validate + normalize a zone payload without writing. CSV import
     * runs this (and the rate validation) before any upsert, so a bad
     * row never creates or modifies a zone.
     *
     * @param array<string, mixed> $data
     * @return array{name: string, countries: string, regions: string, priority: int, enabled: int}
     */
    private function validateZonePayload(array $data): array
    {
        $name = trim($this->str($data, 'name'));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Zone name is required (max 120 characters)');
        }
        return [
            'name' => $name,
            'countries' => $this->normalizeCountries($this->str($data, 'countries')),
            'regions' => $this->normalizeRegions($this->str($data, 'regions')),
            'priority' => $this->intIn($data, 'priority', 100, 0, 100000),
            'enabled' => $this->boolValue($data['enabled'] ?? true) ? 1 : 0,
        ];
    }

    /** @return array{id: string, deleted: bool, rates_deleted: int} */
    public function deleteZone(CommerceScope $scope, string $id): array
    {
        $zone = $this->zoneById($scope, $id);
        if ($zone === null) {
            throw new \InvalidArgumentException('Zone not found');
        }
        $rateCount = count($this->fetchAll(
            'SELECT id FROM ext_table_rate_rates WHERE store_id = ? AND channel_id = ? AND zone_id = ?',
            [$scope->storeId, $scope->channelId, $id],
        ));
        $this->execute(
            'DELETE FROM ext_table_rate_rates WHERE store_id = ? AND channel_id = ? AND zone_id = ?',
            [$scope->storeId, $scope->channelId, $id],
        );
        $this->execute(
            'DELETE FROM ext_table_rate_zones WHERE store_id = ? AND channel_id = ? AND id = ?',
            [$scope->storeId, $scope->channelId, $id],
        );
        return ['id' => $id, 'deleted' => true, 'rates_deleted' => $rateCount];
    }

    // -- admin: rates ----------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function rates(CommerceScope $scope, string $zoneId = ''): array
    {
        $sql = 'SELECT ' . self::RATE_COLUMNS . ' FROM ext_table_rate_rates WHERE store_id = ? AND channel_id = ?';
        $params = [$scope->storeId, $scope->channelId];
        if ($zoneId !== '') {
            $sql .= ' AND zone_id = ?';
            $params[] = $zoneId;
        }
        $sql .= ' ORDER BY priority ASC, label ASC, min_value ASC';
        $rows = $this->fetchAll($sql, $params);
        return array_map(fn (array $row): array => $this->presentRate($row), $rows);
    }

    /**
     * Create or update one rate tier.
     *
     * Overlap rule: two ENABLED tiers with the same zone, label,
     * condition and currency may not overlap — that is one shipping
     * method's price table and an overlap would make its price
     * ambiguous. Different labels (Standard vs Express) may overlap
     * freely; they are different methods the shopper chooses between.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveRate(CommerceScope $scope, array $data): array
    {
        $zoneId = trim($this->str($data, 'zone_id'));
        if ($zoneId === '' || $this->zoneById($scope, $zoneId) === null) {
            throw new \InvalidArgumentException('Zone not found');
        }
        $id = trim($this->str($data, 'id'));
        $existing = $id !== '' ? $this->rateById($scope, $id) : null;
        if ($id !== '' && $existing === null) {
            throw new \InvalidArgumentException('Rate not found');
        }
        $valid = $this->validateRatePayload($scope, $data, $zoneId, $id);
        $label = $valid['label'];
        $condition = $valid['condition_type'];
        $min = $valid['min_value'];
        $max = $valid['max_value'];
        $price = $valid['price_minor'];
        $perUnit = $valid['per_unit_minor'];
        $perStep = $valid['per_unit_step'];
        $freeOver = $valid['free_over_minor'];
        $currency = $valid['currency'];
        $priority = $valid['priority'];
        $enabled = $valid['enabled'];
        $now = date('Y-m-d H:i:s');

        $values = [$zoneId, $label, $condition, $min, $max, $price, $perUnit, $perStep, $freeOver, $currency, $priority, $enabled, $now];
        if ($existing !== null) {
            $this->execute(
                'UPDATE ext_table_rate_rates SET zone_id = ?, label = ?, condition_type = ?, min_value = ?, max_value = ?, price_minor = ?, per_unit_minor = ?, per_unit_step = ?, free_over_minor = ?, currency = ?, priority = ?, enabled = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?',
                [...$values, $scope->storeId, $scope->channelId, $id],
            );
        } else {
            if (count($this->rates($scope)) >= self::MAX_RATES) {
                throw new \InvalidArgumentException('Rate limit reached');
            }
            $id = Ids::new();
            Database::table('ext_table_rate_rates')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'zone_id' => $zoneId,
                'label' => $label,
                'condition_type' => $condition,
                'min_value' => $min,
                'max_value' => $max,
                'price_minor' => $price,
                'per_unit_minor' => $perUnit,
                'per_unit_step' => $perStep,
                'free_over_minor' => $freeOver,
                'currency' => $currency,
                'priority' => $priority,
                'enabled' => $enabled,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $saved = $this->rateById($scope, $id);
        if ($saved === null) {
            throw new \RuntimeException('Rate could not be saved');
        }
        return $this->presentRate($saved);
    }

    /**
     * Validate + normalize a rate payload without writing, including
     * the overlap guard when the target zone already exists (a brand
     * new zone has no tiers to overlap). CSV import runs this before
     * upserting the zone, so a bad rate row never creates or modifies
     * a zone.
     *
     * @param array<string, mixed> $data
     * @return array{label: string, condition_type: string, min_value: int, max_value: int|null, price_minor: int, per_unit_minor: int, per_unit_step: int, free_over_minor: int, currency: string, priority: int, enabled: int}
     */
    private function validateRatePayload(CommerceScope $scope, array $data, ?string $zoneId, string $selfId): array
    {
        $label = trim($this->str($data, 'label'));
        if ($label === '' || mb_strlen($label) > 120) {
            throw new \InvalidArgumentException('Rate label is required (max 120 characters)');
        }
        $condition = strtolower(trim($this->str($data, 'condition_type', 'weight')));
        if (!in_array($condition, self::CONDITION_TYPES, true)) {
            throw new \InvalidArgumentException('condition_type must be weight, subtotal or item_count');
        }
        $min = $this->intIn($data, 'min_value', 0, 0, self::MAX_MINOR);
        $maxRaw = $data['max_value'] ?? null;
        $max = null;
        if ($maxRaw !== null && $maxRaw !== '') {
            $max = $this->intIn($data, 'max_value', 0, 0, self::MAX_MINOR);
            if ($max < $min) {
                throw new \InvalidArgumentException('max_value must be at least min_value');
            }
        }
        $price = $this->intIn($data, 'price_minor', 0, 0, self::MAX_MINOR);
        $perUnit = $this->intIn($data, 'per_unit_minor', 0, 0, self::MAX_MINOR);
        $perStep = $this->intIn($data, 'per_unit_step', 0, 0, self::MAX_MINOR);
        if (($perUnit > 0) !== ($perStep > 0)) {
            throw new \InvalidArgumentException('per_unit_minor and per_unit_step must be set together');
        }
        $freeOver = $this->intIn($data, 'free_over_minor', 0, 0, self::MAX_MINOR);
        $currency = strtoupper(trim($this->str($data, 'currency', $scope->currency)));
        if (!in_array($currency, CommerceScope::ALLOWED_CURRENCIES, true)) {
            throw new \InvalidArgumentException('Unsupported currency');
        }
        $priority = $this->intIn($data, 'priority', 100, 0, 100000);
        $enabled = $this->boolValue($data['enabled'] ?? true) ? 1 : 0;
        if ($enabled === 1 && $zoneId !== null && $zoneId !== '') {
            $this->assertNoOverlap($scope, $selfId, $zoneId, $label, $condition, $currency, $min, $max);
        }
        return [
            'label' => $label,
            'condition_type' => $condition,
            'min_value' => $min,
            'max_value' => $max,
            'price_minor' => $price,
            'per_unit_minor' => $perUnit,
            'per_unit_step' => $perStep,
            'free_over_minor' => $freeOver,
            'currency' => $currency,
            'priority' => $priority,
            'enabled' => $enabled,
        ];
    }

    /** @return array{id: string, deleted: bool} */
    public function deleteRate(CommerceScope $scope, string $id): array
    {
        if ($this->rateById($scope, $id) === null) {
            throw new \InvalidArgumentException('Rate not found');
        }
        $this->execute(
            'DELETE FROM ext_table_rate_rates WHERE store_id = ? AND channel_id = ? AND id = ?',
            [$scope->storeId, $scope->channelId, $id],
        );
        return ['id' => $id, 'deleted' => true];
    }

    private function assertNoOverlap(
        CommerceScope $scope,
        string $selfId,
        string $zoneId,
        string $label,
        string $condition,
        string $currency,
        int $min,
        ?int $max,
    ): void {
        $rows = $this->fetchAll(
            'SELECT id, label, min_value, max_value FROM ext_table_rate_rates '
            . 'WHERE store_id = ? AND channel_id = ? AND zone_id = ? AND condition_type = ? AND currency = ? AND enabled = 1',
            [$scope->storeId, $scope->channelId, $zoneId, $condition, $currency],
        );
        foreach ($rows as $row) {
            if ($this->str($row, 'id') === $selfId) {
                continue;
            }
            if (mb_strtolower(trim($this->str($row, 'label'))) !== mb_strtolower($label)) {
                continue;
            }
            $otherMin = $this->intValue($row['min_value'] ?? null) ?? 0;
            $otherMax = $this->intValue($row['max_value'] ?? null);
            $startsBeforeOtherEnds = $otherMax === null || $min <= $otherMax;
            $endsAfterOtherStarts = $max === null || $max >= $otherMin;
            if ($startsBeforeOtherEnds && $endsAfterOtherStarts) {
                throw new \InvalidArgumentException(
                    'Tier overlaps an enabled tier with the same label, condition and currency in this zone'
                );
            }
        }
    }

    // -- quoting ---------------------------------------------------------

    /**
     * Applicable rates for one shipment, cheapest-priority first.
     * The selected rate (if still applicable) is moved to the front:
     * core pricing charges rates[0], so selection order IS the price.
     *
     * @return list<array<string, mixed>>
     */
    public function quote(
        CommerceScope $scope,
        string $currency,
        string $country,
        string $region,
        int $subtotalMinor,
        int $weightG,
        int $itemCount,
        string $selectedRateId = '',
    ): array {
        $currency = strtoupper(trim($currency));
        $country = strtoupper(trim($country));
        $region = trim($region);
        $subtotalMinor = max(0, $subtotalMinor);
        $weightG = max(0, $weightG);
        $itemCount = max(0, $itemCount);

        $zones = [];
        foreach ($this->zones($scope) as $zone) {
            if ($zone['enabled'] === true && $this->zoneMatches($zone, $country, $region)) {
                $zones[$this->str($zone, 'id')] = $zone;
            }
        }
        if ($zones === []) {
            return [];
        }

        $values = ['weight' => $weightG, 'subtotal' => $subtotalMinor, 'item_count' => $itemCount];
        $quoted = [];
        foreach ($this->rates($scope) as $rate) {
            $zoneId = $this->str($rate, 'zone_id');
            if (!isset($zones[$zoneId]) || $rate['enabled'] !== true) {
                continue;
            }
            if ($this->str($rate, 'currency') !== $currency) {
                continue;
            }
            $condition = $this->str($rate, 'condition_type');
            $value = $values[$condition] ?? 0;
            $min = $this->intValue($rate['min_value'] ?? null) ?? 0;
            $max = $this->intValue($rate['max_value'] ?? null);
            if ($value < $min || ($max !== null && $value > $max)) {
                continue;
            }
            $amount = $this->amountFor($rate, $value, $subtotalMinor);
            $zone = $zones[$zoneId];
            $quoted[] = [
                'id' => 'table:' . $this->str($rate, 'id'),
                'rate_id' => $this->str($rate, 'id'),
                'label' => $this->str($rate, 'label'),
                'amount_minor' => $amount,
                'currency' => $currency,
                'zone_id' => $zoneId,
                'zone_name' => $this->str($zone, 'name'),
                'condition_type' => $condition,
                'condition_value' => $value,
                'free' => $amount === 0,
                'selected' => $selectedRateId !== '' && $selectedRateId === $this->str($rate, 'id'),
                '_zone_priority' => $this->intValue($zone['priority'] ?? null) ?? 100,
                '_priority' => $this->intValue($rate['priority'] ?? null) ?? 100,
            ];
        }

        usort($quoted, static function (array $a, array $b): int {
            $byZone = $a['_zone_priority'] <=> $b['_zone_priority'];
            if ($byZone !== 0) {
                return $byZone;
            }
            $byPriority = $a['_priority'] <=> $b['_priority'];
            if ($byPriority !== 0) {
                return $byPriority;
            }
            $byAmount = $a['amount_minor'] <=> $b['amount_minor'];
            if ($byAmount !== 0) {
                return $byAmount;
            }
            return strcmp($a['label'], $b['label']);
        });

        if ($selectedRateId !== '') {
            foreach ($quoted as $index => $row) {
                if ($row['selected'] === true && $index > 0) {
                    array_splice($quoted, $index, 1);
                    array_unshift($quoted, $row);
                    break;
                }
            }
        }

        foreach ($quoted as $index => $row) {
            unset($row['_zone_priority'], $row['_priority']);
            $quoted[$index] = $row;
        }
        return $quoted;
    }

    /** @param array<string, mixed> $rate */
    private function amountFor(array $rate, int $conditionValue, int $subtotalMinor): int
    {
        $freeOver = $this->intValue($rate['free_over_minor'] ?? null) ?? 0;
        if ($freeOver > 0 && $subtotalMinor >= $freeOver) {
            return 0;
        }
        $amount = $this->intValue($rate['price_minor'] ?? null) ?? 0;
        $perUnit = $this->intValue($rate['per_unit_minor'] ?? null) ?? 0;
        $perStep = $this->intValue($rate['per_unit_step'] ?? null) ?? 0;
        $min = $this->intValue($rate['min_value'] ?? null) ?? 0;
        if ($perUnit > 0 && $perStep > 0 && $conditionValue > $min) {
            $steps = intdiv($conditionValue - $min + $perStep - 1, $perStep);
            $amount += $steps * $perUnit;
        }
        return max(0, min(self::MAX_MINOR, $amount));
    }

    /** @param array<string, mixed> $zone */
    private function zoneMatches(array $zone, string $country, string $region): bool
    {
        $countries = $this->splitList($this->str($zone, 'countries'));
        $countryOk = in_array('*', $countries, true)
            || ($country !== '' && in_array($country, $countries, true));
        if (!$countryOk) {
            return false;
        }
        $regions = $this->splitList($this->str($zone, 'regions'));
        if ($regions === []) {
            return true;
        }
        if ($region === '') {
            return false;
        }
        foreach ($regions as $candidate) {
            if (mb_strtolower($candidate) === mb_strtolower($region)) {
                return true;
            }
        }
        return false;
    }

    // -- public cart contract --------------------------------------------

    /**
     * Rates for the shopper's own cart. Subtotal, weight and item
     * count are read from the cart server-side; the client only
     * supplies the destination.
     *
     * @return array<string, mixed>
     */
    public function publicRates(CommerceScope $scope, string $cartId, ?string $cartToken, string $country, string $region): array
    {
        $cart = $this->assertCartAccess($cartId, $cartToken);
        $totals = $this->cartTotals($cartId);
        $currency = strtoupper(Arr::str($cart, 'currency', $scope->currency));
        $selection = $this->selectionForCart($cartId);
        $rates = $this->quote(
            $scope,
            $currency,
            $country,
            $region,
            $totals['subtotal_minor'],
            $totals['weight_g'],
            $totals['item_count'],
            $selection !== null ? $this->str($selection, 'rate_id') : '',
        );
        return [
            'enabled' => true,
            'currency' => $currency,
            'country' => strtoupper(trim($country)),
            'region' => trim($region),
            'subtotal_minor' => $totals['subtotal_minor'],
            'weight_g' => $totals['weight_g'],
            'item_count' => $totals['item_count'],
            'rates' => $rates,
            'selection' => $selection !== null ? $this->presentSelection($selection) : null,
        ];
    }

    /**
     * Bind the shopper's chosen rate to the cart. Idempotent: the same
     * pick replayed returns the same selection row; picking another
     * rate updates it in place. The amount is a display snapshot —
     * the quote recomputes it live.
     *
     * @return array<string, mixed>
     */
    public function selectRate(
        CommerceScope $scope,
        string $cartId,
        ?string $cartToken,
        string $rateId,
        string $country,
        string $region,
    ): array {
        $cart = $this->assertCartAccess($cartId, $cartToken);
        $rateId = trim(str_replace('table:', '', trim($rateId)));
        $totals = $this->cartTotals($cartId);
        $currency = strtoupper(Arr::str($cart, 'currency', $scope->currency));
        $rates = $this->quote($scope, $currency, $country, $region, $totals['subtotal_minor'], $totals['weight_g'], $totals['item_count']);
        $picked = null;
        foreach ($rates as $rate) {
            if ($this->str($rate, 'rate_id') === $rateId) {
                $picked = $rate;
                break;
            }
        }
        if ($picked === null) {
            throw new \InvalidArgumentException('This shipping rate is not available for the destination');
        }
        $now = date('Y-m-d H:i:s');
        $existing = $this->selectionForCart($cartId);
        $amount = $this->intValue($picked['amount_minor'] ?? null) ?? 0;
        $update = function () use ($scope, $rateId, $country, $region, $amount, $currency, $now, $cartId): void {
            $this->execute(
                'UPDATE ext_table_rate_selections SET store_id = ?, channel_id = ?, rate_id = ?, country = ?, region = ?, amount_minor = ?, currency = ?, updated_at = ? WHERE cart_id = ?',
                [$scope->storeId, $scope->channelId, $rateId, strtoupper(trim($country)), trim($region), $amount, $currency, $now, $cartId],
            );
        };
        if ($existing !== null) {
            $update();
        } else {
            // Concurrent first picks race on the unique cart_id: the
            // loser must converge on the winner's row (same pick =
            // idempotent replay) instead of surfacing a
            // unique-constraint 500. If the winner rolled back, one
            // retry insert lands the pick.
            for ($attempt = 0; ; $attempt++) {
                try {
                    Database::table('ext_table_rate_selections')->insert([
                        'id' => Ids::new(),
                        'store_id' => $scope->storeId,
                        'channel_id' => $scope->channelId,
                        'cart_id' => $cartId,
                        'rate_id' => $rateId,
                        'country' => strtoupper(trim($country)),
                        'region' => trim($region),
                        'amount_minor' => $amount,
                        'currency' => $currency,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    break;
                } catch (\Throwable $exception) {
                    if ($this->selectionForCart($cartId) !== null) {
                        $update();
                        break;
                    }
                    if ($attempt >= 1) {
                        throw $exception;
                    }
                }
            }
        }
        $saved = $this->selectionForCart($cartId);
        if ($saved === null) {
            throw new \RuntimeException('Selection could not be saved');
        }
        return [
            'selection' => $this->presentSelection($saved),
            'rates' => $this->quote($scope, $currency, $country, $region, $totals['subtotal_minor'], $totals['weight_g'], $totals['item_count'], $rateId),
        ];
    }

    /** @return array<string, mixed>|null */
    public function selectionForCart(string $cartId): ?array
    {
        if (trim($cartId) === '') {
            return null;
        }
        try {
            return $this->fetchOne(
                'SELECT ' . self::SELECTION_COLUMNS . ' FROM ext_table_rate_selections WHERE cart_id = ? LIMIT 1',
                [$cartId],
            );
        } catch (\Throwable) {
            // Pricing must not break before the migration has run; the
            // provider then quotes by priority like an unselected cart.
            return null;
        }
    }

    /**
     * Cart totals from core tables: subtotal, item count and total
     * weight (variant weight_g x qty; unknown/zero weight counts 0).
     *
     * @return array{subtotal_minor: int, weight_g: int, item_count: int}
     */
    public function cartTotals(string $cartId): array
    {
        $lines = (new CartRepository())->lines($cartId);
        $subtotal = 0;
        $count = 0;
        $qtyByVariant = [];
        foreach ($lines as $line) {
            $qty = max(0, Arr::int($line, 'qty'));
            $subtotal += $qty * max(0, Arr::int($line, 'unit_price_minor'));
            $count += $qty;
            $variantId = Arr::str($line, 'variant_id');
            if ($variantId !== '' && $qty > 0) {
                $qtyByVariant[$variantId] = ($qtyByVariant[$variantId] ?? 0) + $qty;
            }
        }
        return [
            'subtotal_minor' => $subtotal,
            'weight_g' => $this->weightForVariants($qtyByVariant),
            'item_count' => $count,
        ];
    }

    /** @param array<string, int> $qtyByVariant */
    public function weightForVariants(array $qtyByVariant): int
    {
        if ($qtyByVariant === []) {
            return 0;
        }
        $ids = array_keys($qtyByVariant);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $rows = $this->fetchAll(
                'SELECT id, weight_g FROM product_variants WHERE id IN (' . $placeholders . ')',
                $ids,
            );
        } catch (\Throwable) {
            return 0;
        }
        $weight = 0;
        foreach ($rows as $row) {
            $variantId = $this->str($row, 'id');
            $unit = max(0, $this->intValue($row['weight_g'] ?? null) ?? 0);
            $weight += $unit * ($qtyByVariant[$variantId] ?? 0);
        }
        return $weight;
    }

    /** @return array<string, mixed> */
    private function assertCartAccess(string $cartId, ?string $cartToken): array
    {
        if ($cartId === '' || $cartToken === null || $cartToken === '') {
            throw new \RuntimeException('Cart access is not authorized');
        }
        $repo = new CartRepository();
        if (!$repo->accessTokenIsValid($cartId, $cartToken)) {
            throw new \RuntimeException('Cart access is not authorized');
        }
        $cart = $repo->findCart($cartId);
        if ($cart === null || Arr::str($cart, 'state') !== 'open') {
            throw new \InvalidArgumentException('Cart is not available');
        }
        return $cart;
    }

    // -- CSV import / export ---------------------------------------------

    /**
     * @param array<string, mixed> $zone
     * @return list<string>
     */
    private function zoneCsvCells(array $zone): array
    {
        return [
            $this->str($zone, 'name'),
            $this->str($zone, 'countries'),
            $this->str($zone, 'regions'),
            (string) ($this->intValue($zone['priority'] ?? null) ?? 100),
            ($zone['enabled'] ?? false) === true ? '1' : '0',
        ];
    }

    public function exportCsv(CommerceScope $scope): string
    {
        $zones = $this->zones($scope);
        $zonesById = [];
        foreach ($zones as $zone) {
            $zonesById[$this->str($zone, 'id')] = $zone;
        }
        $lines = [implode(',', self::CSV_HEADER)];
        $zonesWithRates = [];
        foreach ($this->rates($scope) as $rate) {
            $zone = $zonesById[$this->str($rate, 'zone_id')] ?? null;
            if ($zone === null) {
                continue;
            }
            $zonesWithRates[$this->str($zone, 'id')] = true;
            $cells = [
                ...$this->zoneCsvCells($zone),
                $this->str($rate, 'label'),
                $this->str($rate, 'condition_type'),
                (string) ($this->intValue($rate['min_value'] ?? null) ?? 0),
                $rate['max_value'] === null ? '' : (string) ($this->intValue($rate['max_value']) ?? 0),
                (string) ($this->intValue($rate['price_minor'] ?? null) ?? 0),
                (string) ($this->intValue($rate['per_unit_minor'] ?? null) ?? 0),
                (string) ($this->intValue($rate['per_unit_step'] ?? null) ?? 0),
                (string) ($this->intValue($rate['free_over_minor'] ?? null) ?? 0),
                $this->str($rate, 'currency'),
                (string) ($this->intValue($rate['priority'] ?? null) ?? 100),
                ($rate['enabled'] ?? false) === true ? '1' : '0',
            ];
            $lines[] = implode(',', array_map(fn (string $cell): string => $this->csvCell($cell), $cells));
        }
        // Zones without rates export as zone-only rows (rate columns
        // blank) so an export -> import round-trip never loses them.
        foreach ($zones as $zone) {
            if (isset($zonesWithRates[$this->str($zone, 'id')])) {
                continue;
            }
            $cells = [...$this->zoneCsvCells($zone), '', '', '', '', '', '', '', '', '', '', ''];
            $lines[] = implode(',', array_map(fn (string $cell): string => $this->csvCell($cell), $cells));
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Import a rate table. Zones upsert by name; a rate row updates
     * the existing tier with the same zone + label + condition +
     * min_value + currency, otherwise it creates one, so re-importing
     * the same file never duplicates tiers. A row with every rate
     * column blank is a zone-only row (how empty zones round-trip).
     * The whole row (zone + rate) is validated before anything is
     * written, so an invalid row never creates or modifies a zone.
     * Valid rows apply; invalid rows are reported with their line
     * number. Boolean columns accept 1/0, true/false, yes/no, on/off
     * (case-insensitive); anything else is a row error, never a
     * silent "enabled".
     *
     * @return array<string, mixed>
     */
    public function importCsv(CommerceScope $scope, string $csv): array
    {
        if (strlen($csv) > self::MAX_IMPORT_BYTES) {
            throw new \InvalidArgumentException('CSV file is too large');
        }
        $rows = $this->parseCsvRows($csv);
        if ($rows === []) {
            throw new \InvalidArgumentException('CSV file is empty');
        }
        $header = array_map(static fn (mixed $cell): string => strtolower(trim((string) $cell)), $rows[0]);
        if ($header !== self::CSV_HEADER) {
            throw new \InvalidArgumentException('CSV header must be: ' . implode(',', self::CSV_HEADER));
        }
        $dataRows = array_slice($rows, 1);
        if (count($dataRows) > self::MAX_IMPORT_ROWS) {
            throw new \InvalidArgumentException('CSV has too many rows');
        }

        $created = 0;
        $updated = 0;
        $errors = [];
        foreach ($dataRows as $index => $cells) {
            $lineNo = $index + 2;
            try {
                if (count($cells) !== count(self::CSV_HEADER)) {
                    throw new \InvalidArgumentException('Expected ' . count(self::CSV_HEADER) . ' columns');
                }
                /** @var array<string, string> $row */
                $row = array_combine(self::CSV_HEADER, array_map(static fn (mixed $cell): string => trim((string) $cell), $cells));
                // Undo the exporter's spreadsheet-formula prefix so a
                // name like "=SUM(A1)" round-trips instead of gaining
                // an apostrophe on every export -> import cycle.
                foreach (['zone_name', 'countries', 'regions', 'label'] as $textField) {
                    $row[$textField] = $this->csvUnescape($row[$textField]);
                }

                $zoneEnabled = $this->csvBool($row['zone_enabled'], 'zone_enabled');
                $zonePayload = [
                    'name' => $row['zone_name'],
                    'countries' => $row['countries'],
                    'regions' => $row['regions'],
                    'priority' => $row['zone_priority'] === '' ? 100 : $row['zone_priority'],
                    'enabled' => $zoneEnabled,
                ];
                $this->validateZonePayload($zonePayload);
                $existingZone = $this->zoneByName($scope, $row['zone_name']);

                $rateFields = ['label', 'condition_type', 'min_value', 'max_value', 'price_minor', 'per_unit_minor', 'per_unit_step', 'free_over_minor', 'currency', 'priority', 'enabled'];
                $zoneOnly = true;
                foreach ($rateFields as $field) {
                    if ($row[$field] !== '') {
                        $zoneOnly = false;
                        break;
                    }
                }
                if ($zoneOnly) {
                    $this->upsertZoneByName($scope, $zonePayload, $existingZone);
                    if ($existingZone === null) {
                        $created++;
                    } else {
                        $updated++;
                    }
                    continue;
                }

                $ratePayload = [
                    'label' => $row['label'],
                    'condition_type' => $row['condition_type'],
                    'min_value' => $row['min_value'],
                    'max_value' => $row['max_value'] === '' ? null : $row['max_value'],
                    'price_minor' => $row['price_minor'],
                    'per_unit_minor' => $row['per_unit_minor'] === '' ? 0 : $row['per_unit_minor'],
                    'per_unit_step' => $row['per_unit_step'] === '' ? 0 : $row['per_unit_step'],
                    'free_over_minor' => $row['free_over_minor'] === '' ? 0 : $row['free_over_minor'],
                    'currency' => $row['currency'],
                    'priority' => $row['priority'] === '' ? 100 : $row['priority'],
                    'enabled' => $this->csvBool($row['enabled'], 'enabled'),
                ];
                $existingZoneId = $existingZone !== null ? $this->str($existingZone, 'id') : null;
                $existingId = $existingZoneId !== null
                    ? $this->findRateIdForImport($scope, $existingZoneId, $row)
                    : '';
                // Validate the rate (incl. overlap against the existing
                // zone) BEFORE upserting the zone: a bad row must not
                // create a zone or rewrite an existing one's fields.
                $this->validateRatePayload($scope, $ratePayload, $existingZoneId, $existingId);

                $zone = $this->upsertZoneByName($scope, $zonePayload, $existingZone);
                $this->saveRate($scope, [
                    'id' => $existingId,
                    'zone_id' => $this->str($zone, 'id'),
                    ...$ratePayload,
                ]);
                if ($existingId === '') {
                    $created++;
                } else {
                    $updated++;
                }
            } catch (\InvalidArgumentException $exception) {
                $errors[] = ['line' => $lineNo, 'message' => $exception->getMessage()];
            }
        }
        return [
            'created' => $created,
            'updated' => $updated,
            'failed' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Parse CSV records with a real CSV reader so quoted fields may
     * contain commas and newlines (export quotes them). Blank records
     * are skipped.
     *
     * @return list<list<string>>
     */
    private function parseCsvRows(string $csv): array
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('CSV could not be parsed');
        }
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($cells = fgetcsv($stream)) !== false) {
            if ($cells === [null] || $cells === ['']) {
                continue;
            }
            $rows[] = array_map(static fn (mixed $cell): string => (string) $cell, $cells);
        }
        fclose($stream);
        return $rows;
    }

    /** Strict CSV boolean: unknown spellings are a row error. */
    private function csvBool(string $raw, string $field): bool
    {
        $normalized = strtolower(trim($raw));
        if (in_array($normalized, ['1', 'true', 'yes', 'y', 'on', 't'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'n', 'off', 'f'], true)) {
            return false;
        }
        throw new \InvalidArgumentException($field . ' must be a boolean (1/0, true/false, yes/no)');
    }

    /** @return array<string, mixed>|null */
    private function zoneByName(CommerceScope $scope, string $name): ?array
    {
        foreach ($this->zones($scope) as $zone) {
            if (mb_strtolower($this->str($zone, 'name')) === mb_strtolower(trim($name))) {
                return $zone;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $zonePayload validated zone payload
     * @param array<string, mixed>|null $existingZone
     * @return array<string, mixed>
     */
    private function upsertZoneByName(CommerceScope $scope, array $zonePayload, ?array $existingZone): array
    {
        if ($existingZone !== null) {
            return $this->saveZone($scope, [
                'id' => $this->str($existingZone, 'id'),
                ...$zonePayload,
                // Keep the stored name's casing; lookup is case-insensitive.
                'name' => $this->str($existingZone, 'name'),
            ]);
        }
        return $this->saveZone($scope, $zonePayload);
    }

    /** @param array<string, string> $row */
    private function findRateIdForImport(CommerceScope $scope, string $zoneId, array $row): string
    {
        foreach ($this->rates($scope, $zoneId) as $rate) {
            if (mb_strtolower($this->str($rate, 'label')) !== mb_strtolower($row['label'])) {
                continue;
            }
            if ($this->str($rate, 'condition_type') !== strtolower($row['condition_type'])) {
                continue;
            }
            if (($this->intValue($rate['min_value'] ?? null) ?? 0) !== ($this->intValue($row['min_value']) ?? -1)) {
                continue;
            }
            if ($this->str($rate, 'currency') !== strtoupper($row['currency'])) {
                continue;
            }
            return $this->str($rate, 'id');
        }
        return '';
    }

    private function csvCell(string $cell): string
    {
        // Neutralize spreadsheet formula injection on export.
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $cell = "'" . $cell;
        }
        if (str_contains($cell, ',') || str_contains($cell, '"') || str_contains($cell, "\n")) {
            return '"' . str_replace('"', '""', $cell) . '"';
        }
        return $cell;
    }

    /** Inverse of the csvCell formula prefix, applied on import. */
    private function csvUnescape(string $cell): string
    {
        if (strlen($cell) >= 2 && $cell[0] === "'" && in_array($cell[1], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return substr($cell, 1);
        }
        return $cell;
    }

    // -- presentation / plumbing -----------------------------------------

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentZone(array $row): array
    {
        return [
            'id' => $this->str($row, 'id'),
            'store_id' => $this->str($row, 'store_id'),
            'channel_id' => $this->str($row, 'channel_id'),
            'name' => $this->str($row, 'name'),
            'countries' => $this->str($row, 'countries'),
            'regions' => $this->str($row, 'regions'),
            'priority' => $this->intValue($row['priority'] ?? null) ?? 100,
            'enabled' => ($this->intValue($row['enabled'] ?? null) ?? 0) === 1,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentRate(array $row): array
    {
        return [
            'id' => $this->str($row, 'id'),
            'store_id' => $this->str($row, 'store_id'),
            'channel_id' => $this->str($row, 'channel_id'),
            'zone_id' => $this->str($row, 'zone_id'),
            'label' => $this->str($row, 'label'),
            'condition_type' => $this->str($row, 'condition_type'),
            'min_value' => $this->intValue($row['min_value'] ?? null) ?? 0,
            'max_value' => $this->intValue($row['max_value'] ?? null),
            'price_minor' => $this->intValue($row['price_minor'] ?? null) ?? 0,
            'per_unit_minor' => $this->intValue($row['per_unit_minor'] ?? null) ?? 0,
            'per_unit_step' => $this->intValue($row['per_unit_step'] ?? null) ?? 0,
            'free_over_minor' => $this->intValue($row['free_over_minor'] ?? null) ?? 0,
            'currency' => $this->str($row, 'currency'),
            'priority' => $this->intValue($row['priority'] ?? null) ?? 100,
            'enabled' => ($this->intValue($row['enabled'] ?? null) ?? 0) === 1,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSelection(array $row): array
    {
        return [
            'id' => $this->str($row, 'id'),
            'cart_id' => $this->str($row, 'cart_id'),
            'rate_id' => $this->str($row, 'rate_id'),
            'country' => $this->str($row, 'country'),
            'region' => $this->str($row, 'region'),
            'amount_minor' => $this->intValue($row['amount_minor'] ?? null) ?? 0,
            'currency' => $this->str($row, 'currency'),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function zoneById(CommerceScope $scope, string $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::ZONE_COLUMNS . ' FROM ext_table_rate_zones WHERE store_id = ? AND channel_id = ? AND id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId, $id],
        );
    }

    /** @return array<string, mixed>|null */
    private function rateById(CommerceScope $scope, string $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::RATE_COLUMNS . ' FROM ext_table_rate_rates WHERE store_id = ? AND channel_id = ? AND id = ? LIMIT 1',
            [$scope->storeId, $scope->channelId, $id],
        );
    }

    private function normalizeCountries(string $raw): string
    {
        $parts = $this->splitList($raw);
        if ($parts === []) {
            // Never silently widen a zone to worldwide: the merchant
            // must type '*' explicitly for a catch-all zone.
            throw new \InvalidArgumentException(
                'Countries are required: enter ISO codes (VN, US), or * only for a zone that ships to every country'
            );
        }
        $clean = [];
        foreach ($parts as $part) {
            $code = strtoupper($part);
            if ($code === '*') {
                return '*';
            }
            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                throw new \InvalidArgumentException('Countries must be ISO codes (VN, US) or *');
            }
            $clean[$code] = $code;
        }
        return implode(',', array_values($clean));
    }

    private function normalizeRegions(string $raw): string
    {
        $clean = [];
        foreach ($this->splitList($raw) as $part) {
            if (mb_strlen($part) > 120) {
                throw new \InvalidArgumentException('Region name is too long');
            }
            $clean[mb_strtolower($part)] = $part;
        }
        return implode(',', array_values($clean));
    }

    /** @return list<string> */
    private function splitList(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $data */
    private function intIn(array $data, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
            return $default;
        }
        $value = $this->intValue($data[$key]);
        if ($value === null || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($key . ' must be an integer between ' . $min . ' and ' . $max);
        }
        return $value;
    }

    private function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    /** @param array<string, mixed> $row */
    private function str(array $row, string $key, string $default = ''): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return $default;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $params): array
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Table rate query could not be prepared');
        }
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $clean = [];
                foreach ($row as $key => $value) {
                    if (is_string($key)) {
                        $clean[$key] = $value;
                    }
                }
                $rows[] = $clean;
            }
        }
        return $rows;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $params): ?array
    {
        $rows = $this->fetchAll($sql, $params);
        return $rows[0] ?? null;
    }

    /** @param list<mixed> $params */
    private function execute(string $sql, array $params): void
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Table rate write could not be prepared');
        }
        $stmt->execute($params);
    }
}
