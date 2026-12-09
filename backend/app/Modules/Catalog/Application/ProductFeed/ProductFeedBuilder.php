<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Schema;

/**
 * Shared feed pipeline: scoped catalog rows -> normalized FeedItems.
 *
 * Products are exactly the rows core serves for the scope (store +
 * channel + locale + currency, status=active, not archived). One item
 * per active variant (item_group_id = product), or only the cheapest
 * variant when the merchant disables variants. Prices come from
 * product_variants; a variant priced in another currency is converted
 * only when core has an active pricing_currency_rates row — otherwise
 * the item is excluded and counted, never repriced by invention.
 * Availability uses inventory_items (on_hand - reserved); a variant
 * with no inventory row is treated as untracked/in stock, matching how
 * core sells it. GTIN falls back to a POS barcode (ext_pos_barcodes)
 * when that table exists and the barcode is a valid GTIN.
 */
final class ProductFeedBuilder
{
    public const HARD_MAX_ITEMS = 50000;

    /**
     * @param array{
     *   base_url: string, condition: string, default_brand: string,
     *   default_channel_category: string, include_out_of_stock: bool,
     *   include_variants: bool, max_items: int,
     *   category_map: array<string, string>,
     *   identifiers: array<string, array{gtin: string, mpn: string, condition: string}>
     * } $options
     * @return array{items: list<FeedItem>, stats: array<string, int>, excluded: list<array{sku: string, reason: string}>}
     */
    public function build(CommerceScope $scope, array $options): array
    {
        $maxItems = max(1, min(self::HARD_MAX_ITEMS, $options['max_items']));
        $products = $this->fetchProducts($scope, $maxItems);
        $productIds = array_map(static fn (array $p): string => Arr::str($p, 'id'), $products);
        $variants = $this->fetchVariants($productIds);
        $images = $this->fetchImages($productIds);
        $variantIds = [];
        foreach ($variants as $rows) {
            foreach ($rows as $row) {
                $variantIds[] = Arr::str($row, 'id');
            }
        }
        $inventory = $this->fetchInventory($variantIds);
        $optionValues = $this->fetchOptionValues($variantIds);
        $barcodes = $this->fetchPosBarcodes($scope, $variantIds);
        $categoryPaths = $this->categoryPaths();

        $items = [];
        $excluded = [];
        $seenIds = [];
        $stats = [
            'products' => count($products),
            'products_total' => $this->countProducts($scope),
            'variants' => 0,
            'items' => 0,
            'excluded_no_variant' => 0,
            'excluded_price' => 0,
            'excluded_currency' => 0,
            'excluded_out_of_stock' => 0,
            'excluded_duplicate_id' => 0,
            'truncated' => 0,
        ];

        foreach ($products as $product) {
            $productId = Arr::str($product, 'id');
            $rows = $variants[$productId] ?? [];
            $stats['variants'] += count($rows);
            if ($rows === []) {
                $stats['excluded_no_variant']++;
                $excluded[] = ['sku' => '', 'reason' => 'no_active_variant:' . Arr::str($product, 'slug')];
                continue;
            }
            if (!$options['include_variants']) {
                $rows = [$rows[0]];
            }
            foreach ($rows as $variant) {
                if (count($items) >= $maxItems) {
                    $stats['truncated']++;
                    continue;
                }
                $item = $this->buildItem(
                    $scope,
                    $options,
                    $product,
                    $variant,
                    $images[$productId] ?? [],
                    $inventory,
                    $optionValues,
                    $barcodes,
                    $categoryPaths,
                    $stats,
                    $excluded,
                );
                if ($item === null) {
                    continue;
                }
                if (isset($seenIds[$item->id])) {
                    $stats['excluded_duplicate_id']++;
                    $excluded[] = ['sku' => $item->sku, 'reason' => 'duplicate_id:' . $item->id];
                    continue;
                }
                $seenIds[$item->id] = true;
                $items[] = $item;
            }
        }
        $stats['items'] = count($items);
        return ['items' => $items, 'stats' => $stats, 'excluded' => array_slice($excluded, 0, 200)];
    }

    /**
     * @param array{base_url: string, condition: string, default_brand: string,
     *   default_channel_category: string, include_out_of_stock: bool,
     *   include_variants: bool, max_items: int,
     *   category_map: array<string, string>,
     *   identifiers: array<string, array{gtin: string, mpn: string, condition: string}>} $options
     * @param array<string, mixed> $product
     * @param array<string, mixed> $variant
     * @param list<string> $imageUrls
     * @param array<string, int> $inventory variant_id => sellable qty (absent = untracked)
     * @param array<string, array<string, string>> $optionValues variant_id => option name => value
     * @param array<string, string> $barcodes variant_id => barcode
     * @param array<string, string> $categoryPaths category_id => "A > B"
     * @param array<string, int> $stats
     * @param list<array{sku: string, reason: string}> $excluded
     */
    private function buildItem(
        CommerceScope $scope,
        array $options,
        array $product,
        array $variant,
        array $imageUrls,
        array $inventory,
        array $optionValues,
        array $barcodes,
        array $categoryPaths,
        array &$stats,
        array &$excluded,
    ): ?FeedItem {
        $sku = Arr::str($variant, 'sku');
        $variantId = Arr::str($variant, 'id');
        $priceMinor = Arr::int($variant, 'price_minor');
        if ($priceMinor <= 0) {
            $stats['excluded_price']++;
            $excluded[] = ['sku' => $sku, 'reason' => 'price_not_positive'];
            return null;
        }
        $compare = $variant['compare_price_minor'] ?? null;
        $compare = is_int($compare) ? $compare : (is_string($compare) && is_numeric($compare) ? (int) $compare : null);
        $variantCurrency = strtoupper(Arr::str($variant, 'currency', $scope->currency));
        if ($variantCurrency === '') {
            $variantCurrency = $scope->currency;
        }
        if ($variantCurrency !== $scope->currency) {
            $rate = $this->currencyRate($variantCurrency, $scope->currency);
            if ($rate === null) {
                $stats['excluded_currency']++;
                $excluded[] = ['sku' => $sku, 'reason' => 'currency_not_convertible:' . $variantCurrency . '->' . $scope->currency];
                return null;
            }
            $priceMinor = $this->convertMinor($priceMinor, $variantCurrency, $scope->currency, $rate);
            $compare = $compare !== null ? $this->convertMinor($compare, $variantCurrency, $scope->currency, $rate) : null;
            if ($priceMinor <= 0) {
                $stats['excluded_price']++;
                $excluded[] = ['sku' => $sku, 'reason' => 'price_not_positive_after_conversion'];
                return null;
            }
        }
        // compare_price is the "was" price: feed price = regular, sale = current.
        $regularMinor = $priceMinor;
        $saleMinor = null;
        if ($compare !== null && $compare > $priceMinor) {
            $regularMinor = $compare;
            $saleMinor = $priceMinor;
        }

        $quantity = $inventory[$variantId] ?? null;
        $allowBackorder = Arr::int($product, 'allow_backorder') === 1;
        $isPreorder = Arr::int($product, 'is_preorder') === 1;
        if ($quantity !== null && $quantity <= 0 && !$allowBackorder && !$isPreorder) {
            $availability = 'out_of_stock';
            if (!$options['include_out_of_stock']) {
                $stats['excluded_out_of_stock']++;
                $excluded[] = ['sku' => $sku, 'reason' => 'out_of_stock'];
                return null;
            }
        } elseif ($isPreorder && ($quantity === null || $quantity <= 0)) {
            $availability = 'preorder';
        } elseif ($quantity !== null && $quantity <= 0 && $allowBackorder) {
            $availability = 'backorder';
        } else {
            $availability = 'in_stock';
        }

        $baseUrl = $options['base_url'];
        $attributes = $this->feedAttributes($optionValues[$variantId] ?? []);
        $title = FeedFormat::plainText(Arr::str($product, 'name'), 300);
        $variantLabel = implode(' / ', array_values($optionValues[$variantId] ?? []));
        if ($variantLabel !== '' && !str_contains(mb_strtolower($title), mb_strtolower($variantLabel))) {
            $title = FeedFormat::plainText($title . ' - ' . $variantLabel, 300);
        }
        $description = FeedFormat::plainText(Arr::str($product, 'description'), 5000);
        if ($description === '') {
            $description = $title;
        }
        $slug = Arr::str($product, 'slug');
        $link = $baseUrl !== '' && $slug !== ''
            ? rtrim($baseUrl, '/') . '/product/' . rawurlencode($slug)
            : '';
        $absoluteImages = [];
        foreach ($imageUrls as $url) {
            $absolute = FeedFormat::absoluteUrl($baseUrl, $url);
            if ($absolute !== '' && !in_array($absolute, $absoluteImages, true)) {
                $absoluteImages[] = $absolute;
            }
        }
        $identifiers = $options['identifiers'];
        $identifier = $identifiers[$variantId] ?? ['gtin' => '', 'mpn' => '', 'condition' => ''];
        $gtin = FeedFormat::normalizeGtin($identifier['gtin']);
        if ($gtin === '' && isset($barcodes[$variantId]) && FeedFormat::isValidGtin($barcodes[$variantId])) {
            $gtin = FeedFormat::normalizeGtin($barcodes[$variantId]);
        }
        $categoryId = Arr::str($product, 'category_id');
        $categoryMap = $options['category_map'];
        $channelCategory = $categoryMap[$categoryId] ?? $options['default_channel_category'];
        $brand = Arr::str($product, 'brand_name');
        if ($brand === '') {
            $brand = $options['default_brand'];
        }
        $condition = $identifier['condition'] !== '' ? $identifier['condition'] : $options['condition'];

        return new FeedItem(
            id: $sku !== '' && mb_strlen($sku) <= 50 ? $sku : $variantId,
            itemGroupId: Arr::str($product, 'id'),
            productId: Arr::str($product, 'id'),
            variantId: $variantId,
            sku: $sku,
            title: $title,
            description: $description,
            link: $link,
            imageLink: $absoluteImages[0] ?? '',
            additionalImageLinks: array_slice($absoluteImages, 1, 10),
            availability: $availability,
            quantity: max(0, $quantity ?? 0),
            priceMinor: $regularMinor,
            salePriceMinor: $saleMinor,
            currency: $scope->currency,
            condition: in_array($condition, ['new', 'used', 'refurbished'], true) ? $condition : 'new',
            brand: $brand,
            gtin: $gtin,
            mpn: $identifier['mpn'],
            channelCategory: $channelCategory,
            productType: $categoryPaths[$categoryId] ?? Arr::str($product, 'category_name'),
            attributes: $attributes,
            weightG: max(0, Arr::int($variant, 'weight_g')),
        );
    }

    private function countProducts(CommerceScope $scope): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM products p WHERE p.store_id = ? AND p.channel_id = ? '
            . "AND p.locale = ? AND p.currency = ? AND p.status = 'active' AND p.archived_at IS NULL"
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $scope->locale, $scope->currency]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function fetchProducts(CommerceScope $scope, int $maxItems): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT p.id, p.name, p.slug, p.description, p.category_id, p.allow_backorder, p.is_preorder, '
            . 'c.name AS category_name, b.name AS brand_name '
            . 'FROM products p LEFT JOIN categories c ON c.id = p.category_id AND c.archived_at IS NULL '
            . 'LEFT JOIN brands b ON b.id = p.brand_id '
            . "WHERE p.store_id = ? AND p.channel_id = ? AND p.locale = ? AND p.currency = ? "
            . "AND p.status = 'active' AND p.archived_at IS NULL "
            . 'ORDER BY p.name ASC, p.id ASC LIMIT ' . $maxItems
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $scope->locale, $scope->currency]);
        return $this->rows($stmt);
    }

    /**
     * @param list<string> $productIds
     * @return array<string, list<array<string, mixed>>> product_id => variants (cheapest first)
     */
    private function fetchVariants(array $productIds): array
    {
        $grouped = [];
        foreach (array_chunk($productIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT id, product_id, sku, price_minor, compare_price_minor, currency, status, weight_g '
                . 'FROM product_variants WHERE product_id IN (' . $placeholders . ') '
                . 'ORDER BY price_minor ASC, sku ASC'
            );
            if (!$stmt instanceof \PDOStatement) {
                continue;
            }
            $stmt->execute($chunk);
            foreach ($this->rows($stmt) as $row) {
                $status = strtolower(Arr::str($row, 'status'));
                if ($status === '' || $status === 'active') {
                    $grouped[Arr::str($row, 'product_id')][] = $row;
                }
            }
        }
        return $grouped;
    }

    /**
     * @param list<string> $productIds
     * @return array<string, list<string>>
     */
    private function fetchImages(array $productIds): array
    {
        $images = [];
        foreach (array_chunk($productIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT product_id, url FROM product_images WHERE product_id IN (' . $placeholders . ') ORDER BY sort ASC, id ASC'
            );
            if (!$stmt instanceof \PDOStatement) {
                continue;
            }
            $stmt->execute($chunk);
            foreach ($this->rows($stmt) as $row) {
                if (count($images[Arr::str($row, 'product_id')] ?? []) < 11) {
                    $images[Arr::str($row, 'product_id')][] = Arr::str($row, 'url');
                }
            }
        }
        return $images;
    }

    /**
     * @param list<string> $variantIds
     * @return array<string, int> variant_id => on_hand - reserved
     */
    private function fetchInventory(array $variantIds): array
    {
        $inventory = [];
        foreach (array_chunk($variantIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT variant_id, on_hand, reserved FROM inventory_items WHERE variant_id IN (' . $placeholders . ')'
            );
            if (!$stmt instanceof \PDOStatement) {
                continue;
            }
            $stmt->execute($chunk);
            foreach ($this->rows($stmt) as $row) {
                $inventory[Arr::str($row, 'variant_id')] = Arr::int($row, 'on_hand') - Arr::int($row, 'reserved');
            }
        }
        return $inventory;
    }

    /**
     * @param list<string> $variantIds
     * @return array<string, array<string, string>> variant_id => option name => value
     */
    private function fetchOptionValues(array $variantIds): array
    {
        $values = [];
        foreach (array_chunk($variantIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT vov.variant_id, po.name AS option_name, pov.value AS option_value '
                . 'FROM variant_option_values vov '
                . 'JOIN product_options po ON po.id = vov.option_id '
                . 'JOIN product_option_values pov ON pov.id = vov.option_value_id '
                . 'WHERE vov.variant_id IN (' . $placeholders . ') ORDER BY po.sort ASC, po.name ASC'
            );
            if (!$stmt instanceof \PDOStatement) {
                continue;
            }
            $stmt->execute($chunk);
            foreach ($this->rows($stmt) as $row) {
                $values[Arr::str($row, 'variant_id')][Arr::str($row, 'option_name')] = Arr::str($row, 'option_value');
            }
        }
        return $values;
    }

    /**
     * @param list<string> $variantIds
     * @return array<string, string>
     */
    private function fetchPosBarcodes(CommerceScope $scope, array $variantIds): array
    {
        if ($variantIds === [] || !Schema::hasTable('ext_pos_barcodes')) {
            return [];
        }
        $barcodes = [];
        foreach (array_chunk($variantIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT variant_id, barcode FROM ext_pos_barcodes WHERE store_id = ? AND channel_id = ? '
                . 'AND variant_id IN (' . $placeholders . ') ORDER BY barcode ASC'
            );
            if (!$stmt instanceof \PDOStatement) {
                continue;
            }
            $stmt->execute(array_merge([$scope->storeId, $scope->channelId], $chunk));
            foreach ($this->rows($stmt) as $row) {
                $barcodes[Arr::str($row, 'variant_id')] ??= Arr::str($row, 'barcode');
            }
        }
        return $barcodes;
    }

    /** @return array<string, string> category_id => breadcrumb */
    private function categoryPaths(): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, parent_id, name FROM categories WHERE archived_at IS NULL'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute();
        $names = [];
        $parents = [];
        foreach ($this->rows($stmt) as $row) {
            $names[Arr::str($row, 'id')] = Arr::str($row, 'name');
            $parents[Arr::str($row, 'id')] = Arr::str($row, 'parent_id');
        }
        $paths = [];
        foreach (array_keys($names) as $id) {
            $parts = [];
            $cursor = $id;
            $guard = 0;
            while ($cursor !== '' && isset($names[$cursor]) && $guard++ < 20) {
                array_unshift($parts, $names[$cursor]);
                $cursor = $parents[$cursor] ?? '';
            }
            $paths[$id] = implode(' > ', $parts);
        }
        return $paths;
    }

    /**
     * Map merchant option names (EN/VI) to feed attribute names.
     *
     * @param array<string, string> $optionValues
     * @return array<string, string>
     */
    private function feedAttributes(array $optionValues): array
    {
        $map = [
            'color' => ['color', 'colour', 'màu', 'mau'],
            'size' => ['size', 'kích thước', 'kich thuoc', 'kích cỡ'],
            'material' => ['material', 'chất liệu', 'chat lieu'],
            'pattern' => ['pattern', 'họa tiết', 'hoa tiet'],
            'gender' => ['gender', 'giới tính', 'gioi tinh'],
            'age_group' => ['age group', 'age_group', 'độ tuổi', 'do tuoi'],
        ];
        $attributes = [];
        foreach ($optionValues as $name => $value) {
            $normalized = mb_strtolower(trim($name));
            foreach ($map as $attribute => $aliases) {
                if (in_array($normalized, $aliases, true) && !isset($attributes[$attribute])) {
                    $attributes[$attribute] = $value;
                }
            }
        }
        return $attributes;
    }

    /** @return array{int, int}|null [numerator, denominator] for base->quote */
    private function currencyRate(string $base, string $quote): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT rate_numerator, rate_denominator FROM pricing_currency_rates '
            . "WHERE base_currency = ? AND quote_currency = ? AND state = 'active' "
            . 'AND (effective_at IS NULL OR effective_at <= ?) LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        $stmt->execute([$base, $quote, $now]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $num = Arr::int($this->cleanRow($row), 'rate_numerator');
            $den = Arr::int($this->cleanRow($row), 'rate_denominator');
            if ($num > 0 && $den > 0) {
                return [$num, $den];
            }
        }
        $stmt->execute([$quote, $base, $now]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $num = Arr::int($this->cleanRow($row), 'rate_numerator');
            $den = Arr::int($this->cleanRow($row), 'rate_denominator');
            if ($num > 0 && $den > 0) {
                return [$den, $num];
            }
        }
        return null;
    }

    /** @param array{int, int} $rate */
    private function convertMinor(int $minor, string $from, string $to, array $rate): int
    {
        $shift = FeedFormat::exponent($to) - FeedFormat::exponent($from);
        $value = $minor * $rate[0] / $rate[1] * (10 ** $shift);
        return (int) round($value);
    }

    /** @return list<array<string, mixed>> */
    private function rows(\PDOStatement $stmt): array
    {
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $this->cleanRow($row);
            }
        }
        return $rows;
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
