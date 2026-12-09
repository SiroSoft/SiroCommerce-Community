<?php

declare(strict_types=1);

namespace App\Extensions\Siro\MarketPricing;

use App\Modules\Shared\Domain\Currency;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Multi-currency market pricing scoped by store/channel.
 *
 * A market is a selling region with its own currency: an exchange rate
 * from the base currency (stored as integer micro-rate, rate x 1_000_000,
 * so 0.92 EUR per USD is 920000), a price adjustment in basis points
 * (e.g. +500 = +5% regional markup), and a rounding rule. Merchants may
 * also pin an explicit price per variant per market, which always wins.
 *
 * Resolution order for a variant in a market:
 *   1. explicit market price            -> source `market_price`
 *   2. converted base price (rate, adjustment, rounding)
 *                                       -> source `converted`
 *   3. base variant price unchanged     -> source `base_fallback`
 *      (plugin disabled, unknown/disabled market, variant currency not
 *      the configured base currency, or fallback forced by settings)
 *
 * This is pure internal logic: no provider calls, no fake transport.
 * Conversion uses one IEEE-754 double step over integer minor units and
 * is deterministic; rounding rules then snap to charm/whole values.
 */
final class MarketPricingService
{
    public const ROUNDING_NONE = 'none';
    public const ROUNDING_CHARM_99 = 'charm_99';
    public const ROUNDING_CHARM_95 = 'charm_95';
    public const ROUNDING_NEAREST_WHOLE = 'nearest_whole';
    public const ROUNDING_NEAREST_10 = 'nearest_10';
    public const ROUNDING_NEAREST_100 = 'nearest_100';
    public const ROUNDING_INHERIT = 'inherit';
    public const MAX_PRICE_BATCH = 100;

    /** @var list<string> */
    public const ROUNDING_MODES = [
        self::ROUNDING_NONE,
        self::ROUNDING_CHARM_99,
        self::ROUNDING_CHARM_95,
        self::ROUNDING_NEAREST_WHOLE,
        self::ROUNDING_NEAREST_10,
        self::ROUNDING_NEAREST_100,
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, base_currency, '
        . 'default_rounding, fallback_to_base, created_at, updated_at';

    private const MARKET_COLUMNS = 'id, store_id, channel_id, market_code, name, currency, '
        . 'exchange_rate_micro, price_adjustment_bps, rounding_mode, enabled, sort, created_at, updated_at';

    private const PRICE_COLUMNS = 'id, store_id, channel_id, market_code, variant_id, currency, '
        . 'price_minor, compare_price_minor, created_at, updated_at';

    // -- settings ----------------------------------------------------------------

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, false),
            'base_currency' => $this->currencyField($data, 'base_currency', $current, 'USD'),
            'default_rounding' => $this->roundingField($data, 'default_rounding', $current, self::ROUNDING_NONE, false),
            'fallback_to_base' => $this->boolField($data, 'fallback_to_base', $current, true),
        ];
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_market_pricing SET enabled = ?, base_currency = ?, default_rounding = ?, '
                . 'fallback_to_base = ?, updated_at = ? WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Market pricing settings could not be saved');
            }
            $stmt->execute([
                $values['enabled'] ? 1 : 0, $values['base_currency'], $values['default_rounding'],
                $values['fallback_to_base'] ? 1 : 0, $now, $scope->storeId, $scope->channelId,
            ]);
        } else {
            try {
                Database::table('ext_market_pricing')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'base_currency' => $values['base_currency'],
                    'default_rounding' => $values['default_rounding'],
                    'fallback_to_base' => $values['fallback_to_base'] ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Market pricing settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Market pricing settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $markets = $this->markets($scope);
        $enabledMarkets = 0;
        foreach ($markets as $market) {
            if (($market['enabled'] ?? false) === true) {
                $enabledMarkets++;
            }
        }
        $explicitPrices = 0;
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_market_pricing_prices WHERE store_id = ? AND channel_id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            $explicitPrices = (int) $stmt->fetchColumn();
        }
        return [
            'enabled' => $settings['enabled'],
            'base_currency' => $settings['base_currency'],
            'default_rounding' => $settings['default_rounding'],
            'fallback_to_base' => $settings['fallback_to_base'],
            'markets' => count($markets),
            'enabled_markets' => $enabledMarkets,
            'explicit_prices' => $explicitPrices,
        ];
    }

    // -- markets -------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function markets(CommerceScope $scope, bool $enabledOnly = false): array
    {
        $sql = 'SELECT ' . self::MARKET_COLUMNS . ' FROM ext_market_pricing_markets '
            . 'WHERE store_id = ? AND channel_id = ?'
            . ($enabledOnly ? ' AND enabled = 1' : '')
            . ' ORDER BY sort ASC, market_code ASC';
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $markets = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $markets[] = $this->presentMarket($this->cleanRow($row));
            }
        }
        return $markets;
    }

    /**
     * Upsert one market by market_code within the scope.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveMarket(CommerceScope $scope, array $data): array
    {
        $marketCode = $this->marketCodeField($data);
        $current = $this->findMarket($scope, $marketCode);
        $values = [
            'name' => $this->nameField($data, $current),
            'currency' => $this->currencyField($data, 'currency', $current, ''),
            'exchange_rate_micro' => $this->rateField($data, $current),
            'price_adjustment_bps' => $this->bpsField($data, $current),
            'rounding_mode' => $this->roundingField($data, 'rounding_mode', $current, self::ROUNDING_INHERIT, true),
            'enabled' => $this->boolField($data, 'enabled', $current, true),
            'sort' => $this->sortField($data, $current),
        ];
        if ($values['currency'] === '') {
            throw new \InvalidArgumentException('currency is required for a market');
        }
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_market_pricing_markets SET name = ?, currency = ?, exchange_rate_micro = ?, '
                . 'price_adjustment_bps = ?, rounding_mode = ?, enabled = ?, sort = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND market_code = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Market could not be saved');
            }
            $stmt->execute([
                $values['name'], $values['currency'], $values['exchange_rate_micro'],
                $values['price_adjustment_bps'], $values['rounding_mode'],
                $values['enabled'] ? 1 : 0, $values['sort'], $now,
                $scope->storeId, $scope->channelId, $marketCode,
            ]);
        } else {
            try {
                Database::table('ext_market_pricing_markets')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'market_code' => $marketCode,
                    'name' => $values['name'],
                    'currency' => $values['currency'],
                    'exchange_rate_micro' => $values['exchange_rate_micro'],
                    'price_adjustment_bps' => $values['price_adjustment_bps'],
                    'rounding_mode' => $values['rounding_mode'],
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'sort' => $values['sort'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findMarket($scope, $marketCode) === null) {
                    throw new \RuntimeException('Market could not be saved', 0, $exception);
                }
                return $this->saveMarket($scope, $data);
            }
        }
        $saved = $this->findMarket($scope, $marketCode);
        if ($saved === null) {
            throw new \RuntimeException('Market could not be saved');
        }
        return $this->presentMarket($saved);
    }

    /** @return array{market_code: string, deleted: bool, prices_deleted: int} */
    public function deleteMarket(CommerceScope $scope, string $marketCode): array
    {
        $marketCode = $this->normalizeMarketCode($marketCode);
        $prices = Database::connection()->prepare(
            'DELETE FROM ext_market_pricing_prices WHERE store_id = ? AND channel_id = ? AND market_code = ?'
        );
        $pricesDeleted = 0;
        if ($prices instanceof \PDOStatement) {
            $prices->execute([$scope->storeId, $scope->channelId, $marketCode]);
            $pricesDeleted = $prices->rowCount();
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_market_pricing_markets WHERE store_id = ? AND channel_id = ? AND market_code = ?'
        );
        $deleted = false;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $marketCode]);
            $deleted = $stmt->rowCount() > 0;
        }
        return ['market_code' => $marketCode, 'deleted' => $deleted, 'prices_deleted' => $pricesDeleted];
    }

    // -- explicit market prices ------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function prices(CommerceScope $scope, ?string $marketCode = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT ' . self::PRICE_COLUMNS . ' FROM ext_market_pricing_prices '
            . 'WHERE store_id = ? AND channel_id = ?'
            . ($marketCode !== null && $marketCode !== '' ? ' AND market_code = ?' : '')
            . ' ORDER BY market_code ASC, variant_id ASC LIMIT ?';
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $params = [$scope->storeId, $scope->channelId];
        if ($marketCode !== null && $marketCode !== '') {
            $params[] = $this->normalizeMarketCode($marketCode);
        }
        $params[] = $limit;
        $stmt->execute($params);
        $prices = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $prices[] = $this->presentPrice($this->cleanRow($row));
            }
        }
        return $prices;
    }

    /**
     * Upsert an explicit market price for one variant. The market must
     * exist; currency is snapshotted from the market.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function savePrice(CommerceScope $scope, array $data): array
    {
        $marketCode = $this->marketCodeField($data);
        $market = $this->findMarket($scope, $marketCode);
        if ($market === null) {
            throw new \InvalidArgumentException('Market not found: ' . $marketCode);
        }
        $variantId = is_string($data['variant_id'] ?? null) ? trim($data['variant_id']) : '';
        if ($variantId === '' || $this->findVariant($variantId) === null) {
            throw new \InvalidArgumentException('Variant not found');
        }
        $priceMinor = $this->minorField($data, 'price_minor', true);
        $compareMinor = $this->minorField($data, 'compare_price_minor', false);
        if ($priceMinor === null) {
            throw new \InvalidArgumentException('price_minor is required');
        }
        if ($compareMinor !== null && $compareMinor < $priceMinor) {
            throw new \InvalidArgumentException('compare_price_minor must be >= price_minor');
        }
        $currency = Arr::str($market, 'currency');
        $now = date('Y-m-d H:i:s');
        $current = $this->findExplicitPrice($scope, $marketCode, $variantId);
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_market_pricing_prices SET currency = ?, price_minor = ?, '
                . 'compare_price_minor = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND market_code = ? AND variant_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Market price could not be saved');
            }
            $stmt->execute([$currency, $priceMinor, $compareMinor, $now, $scope->storeId, $scope->channelId, $marketCode, $variantId]);
        } else {
            try {
                Database::table('ext_market_pricing_prices')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'market_code' => $marketCode,
                    'variant_id' => $variantId,
                    'currency' => $currency,
                    'price_minor' => $priceMinor,
                    'compare_price_minor' => $compareMinor,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findExplicitPrice($scope, $marketCode, $variantId) === null) {
                    throw new \RuntimeException('Market price could not be saved', 0, $exception);
                }
                return $this->savePrice($scope, $data);
            }
        }
        $saved = $this->findExplicitPrice($scope, $marketCode, $variantId);
        if ($saved === null) {
            throw new \RuntimeException('Market price could not be saved');
        }
        return $this->presentPrice($saved);
    }

    /** @return array{market_code: string, variant_id: string, deleted: bool} */
    public function deletePrice(CommerceScope $scope, string $marketCode, string $variantId): array
    {
        $marketCode = $this->normalizeMarketCode($marketCode);
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_market_pricing_prices '
            . 'WHERE store_id = ? AND channel_id = ? AND market_code = ? AND variant_id = ?'
        );
        $deleted = false;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $marketCode, trim($variantId)]);
            $deleted = $stmt->rowCount() > 0;
        }
        return ['market_code' => $marketCode, 'variant_id' => trim($variantId), 'deleted' => $deleted];
    }

    // -- price resolution --------------------------------------------------------------

    /**
     * Resolve the display price of one variant in one market.
     *
     * @return array{variant_id: string, market_code: string, price_minor: int, compare_price_minor: int|null, currency: string, source: string, base_price_minor: int, base_currency: string}
     */
    public function resolvePrice(CommerceScope $scope, string $marketCode, string $variantId): array
    {
        $variant = $this->findVariant($variantId);
        if ($variant === null) {
            throw new \InvalidArgumentException('Variant not found');
        }
        return $this->resolveForVariant($scope, $this->normalizeMarketCode($marketCode), $variant);
    }

    /**
     * Resolve prices for many variants (or every variant of a product)
     * in one market. Unknown variant ids are skipped, never fabricated.
     *
     * @param list<string> $variantIds
     * @return list<array<string, mixed>>
     */
    public function resolvePrices(CommerceScope $scope, string $marketCode, array $variantIds, ?string $productId = null): array
    {
        $marketCode = $this->normalizeMarketCode($marketCode);
        $ids = [];
        foreach ($variantIds as $variantId) {
            if (trim($variantId) !== '') {
                $ids[] = trim($variantId);
            }
        }
        if ($productId !== null && trim($productId) !== '') {
            $stmt = Database::connection()->prepare(
                'SELECT id FROM product_variants WHERE product_id = ? ORDER BY id ASC LIMIT ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([trim($productId), self::MAX_PRICE_BATCH]);
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                    if (is_string($id) && $id !== '') {
                        $ids[] = $id;
                    }
                }
            }
        }
        $ids = array_slice(array_values(array_unique($ids)), 0, self::MAX_PRICE_BATCH);
        $resolved = [];
        foreach ($ids as $variantId) {
            $variant = $this->findVariant($variantId);
            if ($variant !== null) {
                $resolved[] = $this->resolveForVariant($scope, $marketCode, $variant);
            }
        }
        return $resolved;
    }

    /**
     * Public storefront contract: enabled markets only, and only while
     * the plugin is enabled for the scope.
     *
     * @return array{enabled: bool, base_currency: string, markets: list<array<string, mixed>>}
     */
    public function publicMarkets(CommerceScope $scope): array
    {
        $settings = $this->findSettings($scope);
        $enabled = $settings !== null && $this->boolValue($settings['enabled'] ?? null);
        return [
            'enabled' => $enabled,
            'base_currency' => $settings !== null ? Arr::str($settings, 'base_currency', 'USD') : 'USD',
            'markets' => $enabled ? $this->markets($scope, true) : [],
        ];
    }

    /**
     * Convert a base-currency minor amount into a market-currency minor
     * amount: exchange rate, basis-point adjustment, then rounding rule.
     * Public for contract tests.
     */
    public function convertMinor(
        int $baseMinor,
        string $baseCurrency,
        string $marketCurrency,
        int $exchangeRateMicro,
        int $adjustmentBps,
        string $roundingMode
    ): int {
        if ($baseMinor <= 0) {
            return 0;
        }
        $baseUnit = Currency::minorUnit($baseCurrency);
        $marketUnit = Currency::minorUnit($marketCurrency);
        $converted = $baseMinor
            * ($exchangeRateMicro / 1_000_000)
            * ((10_000 + $adjustmentBps) / 10_000)
            * (10 ** ($marketUnit - $baseUnit));
        $rounded = (int) floor($converted + 0.5);
        return $this->applyRounding(max(1, $rounded), $marketCurrency, $roundingMode);
    }

    /** Snap a minor amount to a rounding rule. Public for contract tests. */
    public function applyRounding(int $amountMinor, string $currency, string $roundingMode): int
    {
        if ($amountMinor <= 0) {
            return 0;
        }
        $unit = Currency::minorUnit($currency);
        switch ($roundingMode) {
            case self::ROUNDING_CHARM_99:
            case self::ROUNDING_CHARM_95:
                $step = 10 ** max(2, $unit);
                $tail = 10 ** max(0, $unit - 2);
                $ending = $roundingMode === self::ROUNDING_CHARM_99 ? $step - $tail : $step - 5 * $tail;
                $remainder = $amountMinor % $step;
                if ($remainder === $ending) {
                    return $amountMinor;
                }
                if ($remainder < $ending) {
                    return $amountMinor + ($ending - $remainder);
                }
                return $amountMinor + ($step - $remainder + $ending);
            case self::ROUNDING_NEAREST_WHOLE:
                return $this->nearest($amountMinor, 10 ** $unit);
            case self::ROUNDING_NEAREST_10:
                return $this->nearest($amountMinor, 10 ** ($unit + 1));
            case self::ROUNDING_NEAREST_100:
                return $this->nearest($amountMinor, 10 ** ($unit + 2));
            default:
                return $amountMinor;
        }
    }

    private function nearest(int $amountMinor, int $step): int
    {
        if ($step <= 1) {
            return $amountMinor;
        }
        $rounded = intdiv($amountMinor + intdiv($step, 2), $step) * $step;
        return max($step, $rounded);
    }

    /**
     * @param array<string, mixed> $variant
     * @return array{variant_id: string, market_code: string, price_minor: int, compare_price_minor: int|null, currency: string, source: string, base_price_minor: int, base_currency: string}
     */
    private function resolveForVariant(CommerceScope $scope, string $marketCode, array $variant): array
    {
        $variantId = Arr::str($variant, 'id');
        $basePrice = Arr::int($variant, 'price_minor');
        $variantCurrency = strtoupper(Arr::str($variant, 'currency', 'USD'));
        $baseCompare = $variant['compare_price_minor'] ?? null;
        $fallback = [
            'variant_id' => $variantId,
            'market_code' => $marketCode,
            'price_minor' => $basePrice,
            'compare_price_minor' => is_int($baseCompare) ? $baseCompare : (is_numeric($baseCompare) ? (int) $baseCompare : null),
            'currency' => $variantCurrency,
            'source' => 'base_fallback',
            'base_price_minor' => $basePrice,
            'base_currency' => $variantCurrency,
        ];

        $settings = $this->findSettings($scope);
        if ($settings === null || !$this->boolValue($settings['enabled'] ?? null)) {
            return $fallback;
        }
        if (!$this->boolValue($settings['fallback_to_base'] ?? null)) {
            // Merchant opted out of base-price fallback: unresolved market
            // prices report `unavailable` so the storefront hides them
            // instead of showing a base-currency price as a market price.
            $fallback['source'] = 'unavailable';
        }
        $market = $this->findMarket($scope, $marketCode);
        if ($market === null || !$this->boolValue($market['enabled'] ?? null)) {
            return $fallback;
        }

        $explicit = $this->findExplicitPrice($scope, $marketCode, $variantId);
        if ($explicit !== null) {
            $compare = $explicit['compare_price_minor'] ?? null;
            return [
                'variant_id' => $variantId,
                'market_code' => $marketCode,
                'price_minor' => Arr::int($explicit, 'price_minor'),
                'compare_price_minor' => is_numeric($compare) ? (int) $compare : null,
                'currency' => Arr::str($explicit, 'currency'),
                'source' => 'market_price',
                'base_price_minor' => $basePrice,
                'base_currency' => $variantCurrency,
            ];
        }

        $baseCurrency = Arr::str($settings, 'base_currency', 'USD');
        if ($variantCurrency !== $baseCurrency) {
            // Rate is defined from the configured base currency only;
            // never silently convert from a different currency.
            return $fallback;
        }
        $rounding = Arr::str($market, 'rounding_mode', self::ROUNDING_INHERIT);
        if ($rounding === self::ROUNDING_INHERIT) {
            $rounding = Arr::str($settings, 'default_rounding', self::ROUNDING_NONE);
        }
        $marketCurrency = Arr::str($market, 'currency');
        $rateMicro = Arr::int($market, 'exchange_rate_micro', 1_000_000);
        $bps = Arr::int($market, 'price_adjustment_bps');
        $compareMinor = null;
        if (is_numeric($baseCompare) && (int) $baseCompare > $basePrice) {
            $compareMinor = $this->convertMinor((int) $baseCompare, $baseCurrency, $marketCurrency, $rateMicro, $bps, $rounding);
        }
        return [
            'variant_id' => $variantId,
            'market_code' => $marketCode,
            'price_minor' => $this->convertMinor($basePrice, $baseCurrency, $marketCurrency, $rateMicro, $bps, $rounding),
            'compare_price_minor' => $compareMinor,
            'currency' => $marketCurrency,
            'source' => 'converted',
            'base_price_minor' => $basePrice,
            'base_currency' => $baseCurrency,
        ];
    }

    // -- persistence ---------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_market_pricing WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findMarket(CommerceScope $scope, string $marketCode): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::MARKET_COLUMNS . ' FROM ext_market_pricing_markets '
            . 'WHERE store_id = ? AND channel_id = ? AND market_code = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $marketCode]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findExplicitPrice(CommerceScope $scope, string $marketCode, string $variantId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::PRICE_COLUMNS . ' FROM ext_market_pricing_prices '
            . 'WHERE store_id = ? AND channel_id = ? AND market_code = ? AND variant_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $marketCode, $variantId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findVariant(string $variantId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, product_id, sku, price_minor, compare_price_minor, currency '
            . 'FROM product_variants WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$variantId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /**
     * @param array<int|string, mixed> $row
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

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'base_currency' => 'USD',
            'default_rounding' => self::ROUNDING_NONE,
            'fallback_to_base' => true,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'base_currency' => Arr::str($row, 'base_currency'),
            'default_rounding' => Arr::str($row, 'default_rounding'),
            'fallback_to_base' => $this->boolValue($row['fallback_to_base'] ?? null),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentMarket(array $row): array
    {
        $rateMicro = Arr::int($row, 'exchange_rate_micro', 1_000_000);
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'market_code' => Arr::str($row, 'market_code'),
            'name' => Arr::str($row, 'name'),
            'currency' => Arr::str($row, 'currency'),
            'exchange_rate_micro' => $rateMicro,
            'exchange_rate' => $rateMicro / 1_000_000,
            'price_adjustment_bps' => Arr::int($row, 'price_adjustment_bps'),
            'rounding_mode' => Arr::str($row, 'rounding_mode'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'sort' => Arr::int($row, 'sort'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentPrice(array $row): array
    {
        $compare = $row['compare_price_minor'] ?? null;
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'market_code' => Arr::str($row, 'market_code'),
            'variant_id' => Arr::str($row, 'variant_id'),
            'currency' => Arr::str($row, 'currency'),
            'price_minor' => Arr::int($row, 'price_minor'),
            'compare_price_minor' => is_numeric($compare) ? (int) $compare : null,
        ];
    }

    // -- field normalization ----------------------------------------------------------------

    private function normalizeMarketCode(string $marketCode): string
    {
        $marketCode = strtolower(trim($marketCode));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $marketCode) !== 1) {
            throw new \InvalidArgumentException('market_code must be 1-32 lowercase letters, digits, dashes or underscores');
        }
        return $marketCode;
    }

    /** @param array<string, mixed> $data */
    private function marketCodeField(array $data): string
    {
        $value = $data['market_code'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('market_code is required');
        }
        return $this->normalizeMarketCode($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function nameField(array $data, ?array $current): string
    {
        if (!array_key_exists('name', $data)) {
            return $current !== null ? Arr::str($current, 'name') : '';
        }
        $value = $data['name'];
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strlen(trim($value)) > 128) {
            throw new \InvalidArgumentException('name must be a string of at most 128 characters');
        }
        return trim($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function currencyField(array $data, string $field, ?array $current, string $default): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $field, $default) : $default;
        }
        $value = $data[$field];
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException($field . ' must be a supported currency code');
        }
        try {
            return Currency::normalize($value);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException($field . ' must be a supported currency code');
        }
    }

    /**
     * Accepts `exchange_rate` (decimal, e.g. 0.92 or "25000") or
     * `exchange_rate_micro` (integer micro-rate). Stored as micro-rate.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function rateField(array $data, ?array $current): int
    {
        if (array_key_exists('exchange_rate_micro', $data) && $data['exchange_rate_micro'] !== null) {
            $value = $data['exchange_rate_micro'];
            if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
                throw new \InvalidArgumentException('exchange_rate_micro must be a positive integer');
            }
            $micro = (int) $value;
        } elseif (array_key_exists('exchange_rate', $data) && $data['exchange_rate'] !== null) {
            $value = $data['exchange_rate'];
            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric(trim($value)))) {
                throw new \InvalidArgumentException('exchange_rate must be a positive number');
            }
            $micro = (int) floor(((float) $value) * 1_000_000 + 0.5);
        } elseif ($current !== null) {
            return Arr::int($current, 'exchange_rate_micro', 1_000_000);
        } else {
            return 1_000_000;
        }
        if ($micro <= 0 || $micro > 100_000_000_000) {
            throw new \InvalidArgumentException('exchange_rate must be between 0.000001 and 100000');
        }
        return $micro;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function bpsField(array $data, ?array $current): int
    {
        if (!array_key_exists('price_adjustment_bps', $data) || $data['price_adjustment_bps'] === null) {
            return $current !== null ? Arr::int($current, 'price_adjustment_bps') : 0;
        }
        $value = $data['price_adjustment_bps'];
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException('price_adjustment_bps must be an integer');
        }
        $bps = (int) $value;
        if ($bps < -9_000 || $bps > 100_000) {
            throw new \InvalidArgumentException('price_adjustment_bps must be between -9000 and 100000');
        }
        return $bps;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function sortField(array $data, ?array $current): int
    {
        if (!array_key_exists('sort', $data) || $data['sort'] === null) {
            return $current !== null ? Arr::int($current, 'sort') : 0;
        }
        $value = $data['sort'];
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException('sort must be an integer');
        }
        return max(-1000, min(1000, (int) $value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function roundingField(array $data, string $field, ?array $current, string $default, bool $allowInherit): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? Arr::str($current, $field, $default) : $default;
        }
        $value = $data[$field];
        $allowed = $allowInherit ? array_merge(self::ROUNDING_MODES, [self::ROUNDING_INHERIT]) : self::ROUNDING_MODES;
        if (!is_string($value) || !in_array(strtolower(trim($value)), $allowed, true)) {
            throw new \InvalidArgumentException($field . ' must be one of: ' . implode(', ', $allowed));
        }
        return strtolower(trim($value));
    }

    /** @param array<string, mixed> $data */
    private function minorField(array $data, string $field, bool $required): ?int
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            if ($required) {
                throw new \InvalidArgumentException($field . ' is required');
            }
            return null;
        }
        $value = $data[$field];
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException($field . ' must be a non-negative integer minor amount');
        }
        $minor = (int) $value;
        if ($minor < 0 || $minor > 2_147_483_647) {
            throw new \InvalidArgumentException($field . ' must fit a signed INT minor amount');
        }
        return $minor;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $field, ?array $current, bool $default): bool
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? $this->boolValue($current[$field] ?? null) : $default;
        }
        $value = $data[$field];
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
}
