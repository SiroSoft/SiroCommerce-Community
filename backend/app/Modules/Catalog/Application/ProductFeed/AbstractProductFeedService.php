<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Shared settings/diagnostics/feed orchestration for feed channel
 * plugins. Each plugin owns one settings table (same columns) and a
 * channel formatter; everything else — scope isolation, target
 * validation, item building, diagnostics, run logging — is shared so
 * Google and Meta can never drift apart in catalog behaviour.
 *
 * Settings columns (both tables):
 * enabled, storefront_base_url, external_account_id (Merchant Center
 * id / Meta catalog id, informational in v1), target_country,
 * additional_targets (JSON list of {country, locale, currency}),
 * default_brand, default_channel_category, condition,
 * include_out_of_stock, include_variants, max_items,
 * shipping_price_minor (nullable), shipping_country.
 */
abstract class AbstractProductFeedService
{
    public const DEFAULT_MAX_ITEMS = 10000;

    public function __construct(
        private readonly ProductFeedBuilder $builder = new ProductFeedBuilder(),
        private readonly FeedValidator $validator = new FeedValidator(),
        private readonly ProductFeedMappingStore $mappings = new ProductFeedMappingStore(),
    ) {
    }

    /** 'google' | 'meta' */
    abstract public function channel(): string;

    abstract protected function settingsTable(): string;

    /** Extension id slug used in the public feed path, e.g. google-merchant-feed. */
    abstract protected function feedSlug(): string;

    /**
     * Render channel XML for already-built items.
     *
     * @param list<FeedItem> $items
     * @param array<string, mixed> $settings presented settings
     */
    abstract protected function renderFeed(array $items, array $settings, CommerceScope $scope, string $country): string;

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        $presented = $row !== null ? $this->present($row) : $this->defaults($scope);
        $presented['feed_urls'] = $this->feedUrls($scope, $presented);
        return $presented;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $present = $current !== null ? $this->present($current) : $this->defaults($scope);
        $normalized = [
            'enabled' => $this->boolField($data, 'enabled', $present),
            'storefront_base_url' => $this->baseUrlField($data, $present),
            'external_account_id' => $this->stringField($data, 'external_account_id', $present, 64),
            'target_country' => $this->countryField($data, 'target_country', $present),
            'additional_targets' => $this->targetsField($data, $present),
            'default_brand' => $this->stringField($data, 'default_brand', $present, 120),
            'default_channel_category' => $this->stringField($data, 'default_channel_category', $present, 512),
            'condition' => $this->conditionField($data, $present),
            'include_out_of_stock' => $this->boolField($data, 'include_out_of_stock', $present),
            'include_variants' => $this->boolField($data, 'include_variants', $present),
            'max_items' => $this->maxItemsField($data, $present),
            'shipping_price_minor' => $this->shippingPriceField($data, $present),
            'shipping_country' => $this->countryField($data, 'shipping_country', $present, true),
        ];
        $now = date('Y-m-d H:i:s');
        $row = [
            'enabled' => $normalized['enabled'] ? 1 : 0,
            'storefront_base_url' => $normalized['storefront_base_url'],
            'external_account_id' => $normalized['external_account_id'],
            'target_country' => $normalized['target_country'],
            'additional_targets' => (string) json_encode($normalized['additional_targets']),
            'default_brand' => $normalized['default_brand'],
            'default_channel_category' => $normalized['default_channel_category'],
            'condition' => $normalized['condition'],
            'include_out_of_stock' => $normalized['include_out_of_stock'] ? 1 : 0,
            'include_variants' => $normalized['include_variants'] ? 1 : 0,
            'max_items' => $normalized['max_items'],
            'shipping_price_minor' => $normalized['shipping_price_minor'],
            'shipping_country' => $normalized['shipping_country'],
            'updated_at' => $now,
        ];
        if ($current !== null) {
            $this->updateSettings($scope, Arr::str($current, 'id'), $row);
        } else {
            try {
                Database::table($this->settingsTable())->insert(array_merge($row, [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $now,
                ]));
            } catch (\Throwable $exception) {
                $winner = $this->findSettings($scope);
                if ($winner === null) {
                    throw new \RuntimeException('Feed settings could not be saved', 0, $exception);
                }
                $this->updateSettings($scope, Arr::str($winner, 'id'), $row);
            }
        }
        return $this->settings($scope);
    }

    /**
     * Build items + diagnostics for a scope (admin surface). The
     * locale/currency/country may differ from the admin scope so the
     * merchant can inspect every configured target feed.
     *
     * @return array<string, mixed>
     */
    public function diagnostics(CommerceScope $scope, ?string $locale = null, ?string $currency = null, ?string $country = null): array
    {
        $targetScope = $this->targetScope($scope, $locale, $currency);
        $settings = $this->settings($scope);
        $country = $this->normalizeCountry($country ?? Arr::str($settings, 'target_country'));
        $built = $this->buildItems($targetScope, $settings);
        $validation = $this->validator->validate($built['items'], $this->channel());
        return [
            'channel' => $this->channel(),
            'enabled' => $settings['enabled'] === true,
            'locale' => $targetScope->locale,
            'currency' => $targetScope->currency,
            'country' => $country,
            'stats' => $built['stats'],
            'excluded' => $built['excluded'],
            'issue_counts' => $validation['counts'],
            'issues_by_code' => $validation['by_code'],
            'items_with_errors' => $validation['items_with_errors'],
            'issues' => array_slice($validation['issues'], 0, 200),
            'sample_items' => array_map(
                static fn (FeedItem $item): array => $item->toArray(),
                array_slice($built['items'], 0, 5),
            ),
            'feed_urls' => $settings['feed_urls'],
            'runs' => $this->mappings->runSummary($scope, $this->channel()),
            'generated_at' => date('c'),
        ];
    }

    /**
     * Public feed document. Returns null when the feed is disabled for
     * the scope (controller answers 404 so channels stop fetching a
     * feed the merchant turned off). Records the fetch in the run log.
     *
     * @return array{xml: string, item_count: int, error_count: int}|null
     */
    public function feed(CommerceScope $scope, ?string $locale = null, ?string $currency = null, ?string $country = null): ?array
    {
        $settings = $this->settings($scope);
        if ($settings['enabled'] !== true) {
            return null;
        }
        $targetScope = $this->targetScope($scope, $locale, $currency);
        $country = $this->normalizeCountry($country ?? Arr::str($settings, 'target_country'));
        $built = $this->buildItems($targetScope, $settings);
        $validation = $this->validator->validate($built['items'], $this->channel());
        $xml = $this->renderFeed($built['items'], $settings, $targetScope, $country);
        $this->mappings->recordRun(
            $scope,
            $this->channel(),
            count($built['items']),
            $validation['counts']['error'],
            $validation['counts']['warning'],
        );
        return [
            'xml' => $xml,
            'item_count' => count($built['items']),
            'error_count' => $validation['counts']['error'],
        ];
    }

    /** @return array{categories: list<array<string, string>>, identifiers: list<array<string, string>>} */
    public function adminMappings(CommerceScope $scope): array
    {
        return $this->mappings->adminMappings($scope, $this->channel());
    }

    /**
     * @param list<array<string, mixed>> $categoryMappings
     * @param list<array<string, mixed>> $identifiers
     * @return array{categories_saved: int, identifiers_saved: int}
     */
    public function saveMappings(CommerceScope $scope, array $categoryMappings, array $identifiers): array
    {
        return $this->mappings->saveMappings($scope, $this->channel(), $categoryMappings, $identifiers);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{items: list<FeedItem>, stats: array<string, int>, excluded: list<array{sku: string, reason: string}>}
     */
    private function buildItems(CommerceScope $scope, array $settings): array
    {
        return $this->builder->build($scope, [
            'base_url' => Arr::str($settings, 'storefront_base_url'),
            'condition' => Arr::str($settings, 'condition', 'new'),
            'default_brand' => Arr::str($settings, 'default_brand'),
            'default_channel_category' => Arr::str($settings, 'default_channel_category'),
            'include_out_of_stock' => ($settings['include_out_of_stock'] ?? true) === true,
            'include_variants' => ($settings['include_variants'] ?? true) === true,
            'max_items' => is_int($settings['max_items'] ?? null) ? $settings['max_items'] : self::DEFAULT_MAX_ITEMS,
            'category_map' => $this->mappings->categoryMap($scope, $this->channel()),
            'identifiers' => $this->mappings->identifiers($scope),
        ]);
    }

    private function targetScope(CommerceScope $scope, ?string $locale, ?string $currency): CommerceScope
    {
        $locale = $locale === null || $locale === '' ? $scope->locale : strtolower(trim($locale));
        $currency = $currency === null || $currency === '' ? $scope->currency : strtoupper(trim($currency));
        if (!in_array($locale, CommerceScope::ALLOWED_LOCALES, true)) {
            throw new \InvalidArgumentException('Unsupported locale: ' . $locale);
        }
        if (!in_array($currency, CommerceScope::ALLOWED_CURRENCIES, true)) {
            throw new \InvalidArgumentException('Unsupported currency: ' . $currency);
        }
        return new CommerceScope($scope->storeId, $scope->channelId, $locale, $currency);
    }

    private function normalizeCountry(string $country): string
    {
        $country = strtoupper(trim($country));
        if ($country !== '' && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new \InvalidArgumentException('country must be a 2-letter ISO code');
        }
        return $country;
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<array{country: string, locale: string, currency: string, path: string}>
     */
    private function feedUrls(CommerceScope $scope, array $settings): array
    {
        $targets = [[
            'country' => Arr::str($settings, 'target_country'),
            'locale' => $scope->locale,
            'currency' => $scope->currency,
        ]];
        $additional = $settings['additional_targets'] ?? [];
        if (is_array($additional)) {
            foreach ($additional as $target) {
                if (is_array($target)) {
                    $targets[] = [
                        'country' => Arr::str(Arr::row($target), 'country'),
                        'locale' => Arr::str(Arr::row($target), 'locale'),
                        'currency' => Arr::str(Arr::row($target), 'currency'),
                    ];
                }
            }
        }
        $urls = [];
        foreach ($targets as $target) {
            $query = http_build_query([
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'locale' => $target['locale'],
                'currency' => $target['currency'],
                'country' => $target['country'],
            ]);
            $urls[] = $target + ['path' => '/api/ext/siro/' . $this->feedSlug() . '/feed?' . $query];
        }
        return $urls;
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM ' . $this->settingsTable() . ' WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /** @param array<string, mixed> $row */
    private function updateSettings(CommerceScope $scope, string $id, array $row): void
    {
        if ($id === '') {
            throw new \RuntimeException('Feed settings could not be saved');
        }
        $set = implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($row)));
        $stmt = Database::connection()->prepare(
            'UPDATE ' . $this->settingsTable() . ' SET ' . $set . ' WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Feed settings could not be saved');
        }
        $stmt->execute(array_merge(array_values($row), [$scope->storeId, $scope->channelId, $id]));
    }

    /** @return array<string, mixed> */
    private function defaults(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'storefront_base_url' => '',
            'external_account_id' => '',
            'target_country' => '',
            'additional_targets' => [],
            'default_brand' => '',
            'default_channel_category' => '',
            'condition' => 'new',
            'include_out_of_stock' => true,
            'include_variants' => true,
            'max_items' => self::DEFAULT_MAX_ITEMS,
            'shipping_price_minor' => null,
            'shipping_country' => '',
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $targets = json_decode(Arr::str($row, 'additional_targets', '[]'), true);
        $shipping = $row['shipping_price_minor'] ?? null;
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'storefront_base_url' => Arr::str($row, 'storefront_base_url'),
            'external_account_id' => Arr::str($row, 'external_account_id'),
            'target_country' => Arr::str($row, 'target_country'),
            'additional_targets' => is_array($targets) ? array_values(array_filter($targets, 'is_array')) : [],
            'default_brand' => Arr::str($row, 'default_brand'),
            'default_channel_category' => Arr::str($row, 'default_channel_category'),
            'condition' => Arr::str($row, 'condition', 'new'),
            'include_out_of_stock' => $this->boolValue($row['include_out_of_stock'] ?? true),
            'include_variants' => $this->boolValue($row['include_variants'] ?? true),
            'max_items' => Arr::int($row, 'max_items', self::DEFAULT_MAX_ITEMS),
            'shipping_price_minor' => is_int($shipping) ? $shipping : (is_string($shipping) && is_numeric($shipping) ? (int) $shipping : null),
            'shipping_country' => Arr::str($row, 'shipping_country'),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function boolField(array $data, string $key, array $present): bool
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return ($present[$key] ?? false) === true;
        }
        $value = $data[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', '0', 'false'], true)) {
            return in_array(strtolower(trim($value)), ['1', 'true'], true);
        }
        throw new \InvalidArgumentException($key . ' must be a boolean (true/false)');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function stringField(array $data, string $key, array $present, int $max): string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return Arr::str($present, $key);
        }
        if (!is_string($data[$key])) {
            throw new \InvalidArgumentException($key . ' must be a string');
        }
        $value = trim($data[$key]);
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException($key . ' must be at most ' . $max . ' characters');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function baseUrlField(array $data, array $present): string
    {
        $value = rtrim($this->stringField($data, 'storefront_base_url', $present, 512), '/');
        if ($value !== '' && preg_match('#^https?://[^/\s]+#i', $value) !== 1) {
            throw new \InvalidArgumentException('storefront_base_url must be an absolute http(s) URL');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function countryField(array $data, string $key, array $present, bool $allowEmpty = false): string
    {
        $value = strtoupper($this->stringField($data, $key, $present, 2));
        if ($value === '' && $allowEmpty) {
            return '';
        }
        if ($value !== '' && preg_match('/^[A-Z]{2}$/', $value) !== 1) {
            throw new \InvalidArgumentException($key . ' must be a 2-letter ISO country code');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     * @return list<array{country: string, locale: string, currency: string}>
     */
    private function targetsField(array $data, array $present): array
    {
        if (!array_key_exists('additional_targets', $data) || $data['additional_targets'] === null) {
            $current = $present['additional_targets'] ?? [];
            $targets = [];
            if (is_array($current)) {
                foreach ($current as $target) {
                    if (is_array($target)) {
                        $targets[] = [
                            'country' => Arr::str(Arr::row($target), 'country'),
                            'locale' => Arr::str(Arr::row($target), 'locale'),
                            'currency' => Arr::str(Arr::row($target), 'currency'),
                        ];
                    }
                }
            }
            return $targets;
        }
        if (!is_array($data['additional_targets']) || count($data['additional_targets']) > 10) {
            throw new \InvalidArgumentException('additional_targets must be a list of at most 10 targets');
        }
        $targets = [];
        foreach ($data['additional_targets'] as $target) {
            if (!is_array($target)) {
                throw new \InvalidArgumentException('each additional target must be an object {country, locale, currency}');
            }
            $country = $this->normalizeCountry(Arr::str(Arr::row($target), 'country'));
            $locale = strtolower(trim(Arr::str(Arr::row($target), 'locale')));
            $currency = strtoupper(trim(Arr::str(Arr::row($target), 'currency')));
            if ($country === '' || !in_array($locale, CommerceScope::ALLOWED_LOCALES, true)
                || !in_array($currency, CommerceScope::ALLOWED_CURRENCIES, true)) {
                throw new \InvalidArgumentException('each additional target needs a country, a supported locale and a supported currency');
            }
            $targets[] = ['country' => $country, 'locale' => $locale, 'currency' => $currency];
        }
        return $targets;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function conditionField(array $data, array $present): string
    {
        $value = strtolower($this->stringField($data, 'condition', $present, 20));
        if (!in_array($value, ['new', 'used', 'refurbished'], true)) {
            throw new \InvalidArgumentException('condition must be new, used or refurbished');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function maxItemsField(array $data, array $present): int
    {
        if (!array_key_exists('max_items', $data) || $data['max_items'] === null) {
            return is_int($present['max_items'] ?? null) ? $present['max_items'] : self::DEFAULT_MAX_ITEMS;
        }
        $value = $data['max_items'];
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new \InvalidArgumentException('max_items must be an integer');
        }
        $value = (int) $value;
        if ($value < 1 || $value > ProductFeedBuilder::HARD_MAX_ITEMS) {
            throw new \InvalidArgumentException('max_items must be between 1 and ' . ProductFeedBuilder::HARD_MAX_ITEMS);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $present
     */
    private function shippingPriceField(array $data, array $present): ?int
    {
        if (!array_key_exists('shipping_price_minor', $data)) {
            $current = $present['shipping_price_minor'] ?? null;
            return is_int($current) ? $current : null;
        }
        $value = $data['shipping_price_minor'];
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new \InvalidArgumentException('shipping_price_minor must be a non-negative integer or null');
        }
        $value = (int) $value;
        if ($value < 0) {
            throw new \InvalidArgumentException('shipping_price_minor must be a non-negative integer or null');
        }
        return $value;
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
