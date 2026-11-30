<?php

declare(strict_types=1);

namespace App\Extensions\Siro\RecentlyViewed;

use App\Modules\Extension\Application\ExtensionScope;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped Recently Viewed strip settings. Every read and write
 * filters by CommerceScope through ExtensionScope (never a hand-written
 * scope fragment). A scope owns at most one settings row (unique
 * store_id + channel_id), so saving is naturally idempotent.
 *
 * The plugin stores NO shopper history: view history lives only in each
 * shopper's browser localStorage (core key
 * `sirocommerce:recently-viewed-products`, 30-day TTL, cap 8). This table
 * holds merchant settings only.
 */
final class RecentlyViewedService
{
    public const DEFAULT_ACTIVE = false;
    public const DEFAULT_MAX_ITEMS = 8;
    public const DEFAULT_PLACEMENT_SCOPE = 'non_product';
    public const MIN_MAX_ITEMS = 1;
    public const MAX_MAX_ITEMS = 8;

    /** @var list<string> */
    public const PLACEMENT_SCOPES = ['non_product', 'all'];

    private const COLUMNS = 'id, store_id, channel_id, active, max_items, placement_scope, created_at, updated_at';

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->find($scope);
        if ($row !== null) {
            return $this->present($row);
        }
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'active' => self::DEFAULT_ACTIVE,
            'max_items' => self::DEFAULT_MAX_ITEMS,
            'placement_scope' => self::DEFAULT_PLACEMENT_SCOPE,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Public payload for storefront rendering. Never reads across scopes.
     *
     * @return array{active: bool, max_items: int, placement_scope: string}
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $active = $settings['active'] === true;
        return [
            'active' => $active,
            'max_items' => $active ? ($this->intValue($settings['max_items'] ?? null) ?? self::DEFAULT_MAX_ITEMS) : self::DEFAULT_MAX_ITEMS,
            'placement_scope' => $active ? $this->stringValue($settings['placement_scope'] ?? null) : self::DEFAULT_PLACEMENT_SCOPE,
        ];
    }

    /**
     * Upsert the settings for the scope. Replays with the same payload return
     * the same canonical row; a concurrent insert race falls back to an update.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $normalized = $this->normalize($data);
        $existing = $this->find($scope);
        $now = date('Y-m-d H:i:s');

        if ($existing !== null) {
            [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_recently_viewed_settings SET active = ?, max_items = ?, placement_scope = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Recently Viewed settings could not be saved');
            }
            $stmt->execute([
                $normalized['active'] ? 1 : 0,
                $normalized['max_items'],
                $normalized['placement_scope'],
                $now,
                ...$params,
                $this->stringValue($existing['id'] ?? ''),
            ]);
            $stmt->closeCursor();
            $saved = $this->find($scope);
            if ($saved === null) {
                throw new \RuntimeException('Recently Viewed settings could not be saved');
            }
            return $this->present($saved);
        }

        $id = Ids::new();
        $payload = ExtensionScope::merge([
            'id' => $id,
            'active' => $normalized['active'] ? 1 : 0,
            'max_items' => $normalized['max_items'],
            'placement_scope' => $normalized['placement_scope'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $scope);
        try {
            Database::table('ext_recently_viewed_settings')->insert($payload);
        } catch (\Throwable $exception) {
            $winner = $this->find($scope);
            if ($winner !== null) {
                return $this->present($winner);
            }
            throw new \RuntimeException('Recently Viewed settings could not be saved', 0, $exception);
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Recently Viewed settings could not be saved');
        }
        return $this->present($saved);
    }

    /** @return array<string, mixed>|null */
    public function find(CommerceScope $scope): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ext_recently_viewed_settings WHERE ' . $where . ' LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        // PLATFORM-BUG-1 guard (C6 pattern): release the statement before any
        // later write/DROP on the same connection, or SQLite reports
        // SQLITE_LOCKED during uninstall-with-remove-data.
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        ExtensionScope::assertScoped($clean, $scope);
        return $clean;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        // Clamp on read, not only on write (normalize()): a row written
        // directly (seed, migration, manual DB edit) can hold an
        // out-of-range max_items, and the storefront strip caps at 8.
        // Out-of-range or unparseable values fall back to the default
        // instead of leaking through to the admin/public payloads.
        $maxItems = $this->intValue($row['max_items'] ?? null) ?? self::DEFAULT_MAX_ITEMS;
        if ($maxItems < self::MIN_MAX_ITEMS || $maxItems > self::MAX_MAX_ITEMS) {
            $maxItems = self::DEFAULT_MAX_ITEMS;
        }
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'active' => $this->boolValue($row['active'] ?? null) ?? self::DEFAULT_ACTIVE,
            'max_items' => $maxItems,
            'placement_scope' => in_array($row['placement_scope'] ?? null, self::PLACEMENT_SCOPES, true)
                ? (string) $row['placement_scope']
                : self::DEFAULT_PLACEMENT_SCOPE,
            'created_at' => $this->stringValue($row['created_at'] ?? null),
            'updated_at' => $this->stringValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{active: bool, max_items: int, placement_scope: string}
     */
    private function normalize(array $data): array
    {
        $active = $this->boolValue($data['active'] ?? null);
        if ($active === null) {
            throw new \InvalidArgumentException('active must be a boolean');
        }

        $maxItems = $this->intValue($data['max_items'] ?? null);
        if ($maxItems === null || $maxItems < self::MIN_MAX_ITEMS || $maxItems > self::MAX_MAX_ITEMS) {
            throw new \InvalidArgumentException('max_items must be an integer between ' . self::MIN_MAX_ITEMS . ' and ' . self::MAX_MAX_ITEMS);
        }

        $placementScope = isset($data['placement_scope']) && is_string($data['placement_scope']) ? trim($data['placement_scope']) : '';
        if (!in_array($placementScope, self::PLACEMENT_SCOPES, true)) {
            throw new \InvalidArgumentException('placement_scope must be one of: ' . implode(', ', self::PLACEMENT_SCOPES));
        }

        return [
            'active' => $active,
            'max_items' => $maxItems,
            'placement_scope' => $placementScope,
        ];
    }

    private function stringValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return is_scalar($value) ? (string) $value : '';
    }

    private function boolValue(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === 0) {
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
        return null;
    }

    private function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && $value === (float) (int) $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }
}
