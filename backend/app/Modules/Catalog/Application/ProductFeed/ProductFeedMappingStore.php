<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Schema;

/**
 * Merchant feed mappings shared by every feed channel: per-variant
 * identifiers (GTIN/MPN/condition — core has no GTIN column) and
 * per-category channel taxonomy mapping, plus a feed-fetch run log.
 * Tables are created by whichever feed plugin is installed first
 * (create-if-not-exists in both migrations) and are intentionally NOT
 * dropped when one plugin is uninstalled with remove-data, so the
 * other channel keeps the merchant's mappings.
 */
final class ProductFeedMappingStore
{
    public const IDENTIFIERS_TABLE = 'ext_product_feed_identifiers';
    public const CATEGORY_MAP_TABLE = 'ext_product_feed_category_map';
    public const RUNS_TABLE = 'ext_product_feed_runs';

    /** @return array<string, array{gtin: string, mpn: string, condition: string}> variant_id => identifier */
    public function identifiers(CommerceScope $scope): array
    {
        if (!Schema::hasTable(self::IDENTIFIERS_TABLE)) {
            return [];
        }
        $stmt = Database::connection()->prepare(
            'SELECT variant_id, gtin, mpn, condition FROM ' . self::IDENTIFIERS_TABLE
            . ' WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $map = [];
        foreach ($this->rows($stmt) as $row) {
            $map[Arr::str($row, 'variant_id')] = [
                'gtin' => Arr::str($row, 'gtin'),
                'mpn' => Arr::str($row, 'mpn'),
                'condition' => Arr::str($row, 'condition'),
            ];
        }
        return $map;
    }

    /** @return array<string, string> category_id => channel category */
    public function categoryMap(CommerceScope $scope, string $feedChannel): array
    {
        if (!Schema::hasTable(self::CATEGORY_MAP_TABLE)) {
            return [];
        }
        $stmt = Database::connection()->prepare(
            'SELECT category_id, channel_category FROM ' . self::CATEGORY_MAP_TABLE
            . ' WHERE store_id = ? AND channel_id = ? AND feed_channel = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $feedChannel]);
        $map = [];
        foreach ($this->rows($stmt) as $row) {
            $map[Arr::str($row, 'category_id')] = Arr::str($row, 'channel_category');
        }
        return $map;
    }

    /**
     * Admin mapping surface: every category with its current mapping and
     * every scoped variant with its identifiers (capped, SKU order).
     *
     * @return array{categories: list<array<string, string>>, identifiers: list<array<string, string>>}
     */
    public function adminMappings(CommerceScope $scope, string $feedChannel, int $identifierLimit = 500): array
    {
        $categoryMap = $this->categoryMap($scope, $feedChannel);
        $categories = [];
        $stmt = Database::connection()->prepare(
            'SELECT id, parent_id, name FROM categories WHERE archived_at IS NULL ORDER BY name ASC'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute();
            foreach ($this->rows($stmt) as $row) {
                $id = Arr::str($row, 'id');
                $categories[] = [
                    'category_id' => $id,
                    'name' => Arr::str($row, 'name'),
                    'parent_id' => Arr::str($row, 'parent_id'),
                    'channel_category' => $categoryMap[$id] ?? '',
                ];
            }
        }
        $identifiers = $this->identifiers($scope);
        $rows = [];
        $stmt = Database::connection()->prepare(
            'SELECT v.id AS variant_id, v.sku, p.name AS product_name FROM product_variants v '
            . 'JOIN products p ON p.id = v.product_id '
            . "WHERE p.store_id = ? AND p.channel_id = ? AND p.locale = ? AND p.currency = ? "
            . "AND p.status = 'active' AND p.archived_at IS NULL AND (v.status = 'active' OR v.status = '') "
            . 'ORDER BY v.sku ASC LIMIT ' . max(1, min(2000, $identifierLimit))
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $scope->locale, $scope->currency]);
            foreach ($this->rows($stmt) as $row) {
                $variantId = Arr::str($row, 'variant_id');
                $identifier = $identifiers[$variantId] ?? ['gtin' => '', 'mpn' => '', 'condition' => ''];
                $rows[] = [
                    'variant_id' => $variantId,
                    'sku' => Arr::str($row, 'sku'),
                    'product_name' => Arr::str($row, 'product_name'),
                    'gtin' => $identifier['gtin'],
                    'mpn' => $identifier['mpn'],
                    'condition' => $identifier['condition'],
                ];
            }
        }
        return ['categories' => $categories, 'identifiers' => $rows];
    }

    /**
     * Bulk upsert. Empty channel_category / empty gtin+mpn+condition
     * deletes the mapping row. Validates GTIN check digits and that
     * variant/category ids exist (variants inside the scope).
     *
     * @param list<array<string, mixed>> $categoryMappings
     * @param list<array<string, mixed>> $identifiers
     * @return array{categories_saved: int, identifiers_saved: int}
     */
    public function saveMappings(CommerceScope $scope, string $feedChannel, array $categoryMappings, array $identifiers): array
    {
        if (count($categoryMappings) > 1000 || count($identifiers) > 2000) {
            throw new \InvalidArgumentException('Too many mappings in one request (max 1000 categories, 2000 identifiers)');
        }
        $now = date('Y-m-d H:i:s');
        $categoriesSaved = 0;
        foreach ($categoryMappings as $mapping) {
            $categoryId = trim(Arr::str($mapping, 'category_id'));
            $channelCategory = trim(Arr::str($mapping, 'channel_category'));
            if ($categoryId === '' || mb_strlen($channelCategory) > 512) {
                throw new \InvalidArgumentException('category mapping requires category_id and channel_category up to 512 characters');
            }
            if (!$this->exists('SELECT id FROM categories WHERE id = ? LIMIT 1', [$categoryId])) {
                throw new \InvalidArgumentException('Unknown category_id: ' . $categoryId);
            }
            if ($channelCategory === '') {
                $this->execute(
                    'DELETE FROM ' . self::CATEGORY_MAP_TABLE
                    . ' WHERE store_id = ? AND channel_id = ? AND feed_channel = ? AND category_id = ?',
                    [$scope->storeId, $scope->channelId, $feedChannel, $categoryId],
                );
            } else {
                $this->upsert(
                    self::CATEGORY_MAP_TABLE,
                    ['store_id' => $scope->storeId, 'channel_id' => $scope->channelId, 'feed_channel' => $feedChannel, 'category_id' => $categoryId],
                    ['channel_category' => $channelCategory],
                    $now,
                );
            }
            $categoriesSaved++;
        }
        $identifiersSaved = 0;
        foreach ($identifiers as $identifier) {
            $variantId = trim(Arr::str($identifier, 'variant_id'));
            $gtin = FeedFormat::normalizeGtin(Arr::str($identifier, 'gtin'));
            $mpn = trim(Arr::str($identifier, 'mpn'));
            $condition = trim(Arr::str($identifier, 'condition'));
            if ($variantId === '' || mb_strlen($mpn) > 70) {
                throw new \InvalidArgumentException('identifier requires variant_id and mpn up to 70 characters');
            }
            if ($gtin !== '' && !FeedFormat::isValidGtin($gtin)) {
                throw new \InvalidArgumentException('Invalid GTIN (length or check digit): ' . $gtin);
            }
            if ($condition !== '' && !in_array($condition, ['new', 'used', 'refurbished'], true)) {
                throw new \InvalidArgumentException('condition must be new, used or refurbished');
            }
            $inScope = $this->exists(
                'SELECT v.id FROM product_variants v JOIN products p ON p.id = v.product_id '
                . 'WHERE v.id = ? AND p.store_id = ? AND p.channel_id = ? LIMIT 1',
                [$variantId, $scope->storeId, $scope->channelId],
            );
            if (!$inScope) {
                throw new \InvalidArgumentException('Unknown variant_id for this scope: ' . $variantId);
            }
            if ($gtin === '' && $mpn === '' && $condition === '') {
                $this->execute(
                    'DELETE FROM ' . self::IDENTIFIERS_TABLE . ' WHERE store_id = ? AND channel_id = ? AND variant_id = ?',
                    [$scope->storeId, $scope->channelId, $variantId],
                );
            } else {
                $this->upsert(
                    self::IDENTIFIERS_TABLE,
                    ['store_id' => $scope->storeId, 'channel_id' => $scope->channelId, 'variant_id' => $variantId],
                    ['gtin' => $gtin, 'mpn' => $mpn, 'condition' => $condition],
                    $now,
                );
            }
            $identifiersSaved++;
        }
        return ['categories_saved' => $categoriesSaved, 'identifiers_saved' => $identifiersSaved];
    }

    public function recordRun(CommerceScope $scope, string $feedChannel, int $itemCount, int $errorCount, int $warningCount): void
    {
        if (!Schema::hasTable(self::RUNS_TABLE)) {
            return;
        }
        try {
            Database::table(self::RUNS_TABLE)->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'feed_channel' => $feedChannel,
                'locale' => $scope->locale,
                'currency' => $scope->currency,
                'item_count' => $itemCount,
                'error_count' => $errorCount,
                'warning_count' => $warningCount,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            // Keep the log bounded without a cron: prune >90 days for this scope/channel.
            $this->execute(
                'DELETE FROM ' . self::RUNS_TABLE
                . ' WHERE store_id = ? AND channel_id = ? AND feed_channel = ? AND created_at < ?',
                [$scope->storeId, $scope->channelId, $feedChannel, date('Y-m-d H:i:s', time() - 90 * 86400)],
            );
        } catch (\Throwable) {
            // A feed fetch must never fail because its log row could not be written.
        }
    }

    /** @return array{last_fetched_at: ?string, fetches_7d: int, last_item_count: ?int} */
    public function runSummary(CommerceScope $scope, string $feedChannel): array
    {
        if (!Schema::hasTable(self::RUNS_TABLE)) {
            return ['last_fetched_at' => null, 'fetches_7d' => 0, 'last_item_count' => null];
        }
        $stmt = Database::connection()->prepare(
            'SELECT item_count, created_at FROM ' . self::RUNS_TABLE
            . ' WHERE store_id = ? AND channel_id = ? AND feed_channel = ? ORDER BY created_at DESC LIMIT 1'
        );
        $lastAt = null;
        $lastCount = null;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $feedChannel]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $clean = $this->cleanRow($row);
                $lastAt = is_string($clean['created_at'] ?? null) ? $clean['created_at'] : null;
                $lastCount = Arr::int($clean, 'item_count');
            }
        }
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ' . self::RUNS_TABLE
            . ' WHERE store_id = ? AND channel_id = ? AND feed_channel = ? AND created_at >= ?'
        );
        $fetches = 0;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $feedChannel, date('Y-m-d H:i:s', time() - 7 * 86400)]);
            $fetches = (int) $stmt->fetchColumn();
        }
        return ['last_fetched_at' => $lastAt, 'fetches_7d' => $fetches, 'last_item_count' => $lastCount];
    }

    /** @param list<string> $params */
    private function exists(string $sql, array $params): bool
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $stmt->execute($params);
        return $stmt->fetch(\PDO::FETCH_ASSOC) !== false;
    }

    /** @param list<string> $params */
    private function execute(string $sql, array $params): void
    {
        $stmt = Database::connection()->prepare($sql);
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute($params);
        }
    }

    /**
     * @param array<string, string> $keys unique-key columns
     * @param array<string, string> $values
     */
    private function upsert(string $table, array $keys, array $values, string $now): void
    {
        $where = implode(' AND ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($keys)));
        $stmt = Database::connection()->prepare('SELECT id FROM ' . $table . ' WHERE ' . $where . ' LIMIT 1');
        $existingId = null;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute(array_values($keys));
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $existingId = Arr::str($this->cleanRow($row), 'id');
            }
        }
        if ($existingId !== null && $existingId !== '') {
            $set = implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($values)));
            $this->execute(
                'UPDATE ' . $table . ' SET ' . $set . ', updated_at = ? WHERE id = ?',
                array_merge(array_values($values), [$now, $existingId]),
            );
            return;
        }
        try {
            Database::table($table)->insert(array_merge(
                ['id' => Ids::new()],
                $keys,
                $values,
                ['created_at' => $now, 'updated_at' => $now],
            ));
        } catch (\Throwable $exception) {
            // Concurrent save won the unique key: update that row instead.
            $stmt = Database::connection()->prepare('SELECT id FROM ' . $table . ' WHERE ' . $where . ' LIMIT 1');
            $winnerId = '';
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute(array_values($keys));
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $winnerId = Arr::str($this->cleanRow($row), 'id');
                }
            }
            if ($winnerId === '') {
                throw new \RuntimeException('Feed mapping could not be saved', 0, $exception);
            }
            $set = implode(', ', array_map(static fn (string $k): string => $k . ' = ?', array_keys($values)));
            $this->execute(
                'UPDATE ' . $table . ' SET ' . $set . ', updated_at = ? WHERE id = ?',
                array_merge(array_values($values), [$now, $winnerId]),
            );
        }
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
