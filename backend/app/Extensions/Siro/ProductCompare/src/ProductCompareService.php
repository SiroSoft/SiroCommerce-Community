<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ProductCompare;

use App\Modules\Extension\Application\ExtensionScope;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped Product Compare settings. Every read and write
 * filters by CommerceScope through ExtensionScope (never a hand-written
 * scope fragment). A scope owns at most one settings row (unique
 * store_id + channel_id), so saving is naturally idempotent.
 *
 * The plugin stores NO shopper compare list: the list lives only in each
 * shopper's browser localStorage (key `sirocommerce:product-compare`,
 * cap from `max_items`, no TTL). This table holds merchant settings only.
 */
final class ProductCompareService
{
    public const DEFAULT_ENABLED = true;
    public const DEFAULT_MAX_ITEMS = 4;
    public const DEFAULT_HIGHLIGHT_DIFFERENCES = true;
    public const DEFAULT_SHOW_ON_CARDS = true;
    public const MIN_MAX_ITEMS = 2;
    public const MAX_MAX_ITEMS = 4;

    private const COLUMNS = 'id, store_id, channel_id, enabled, max_items, highlight_differences, show_on_cards, created_at, updated_at';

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
            'enabled' => self::DEFAULT_ENABLED,
            'max_items' => self::DEFAULT_MAX_ITEMS,
            'highlight_differences' => self::DEFAULT_HIGHLIGHT_DIFFERENCES,
            'show_on_cards' => self::DEFAULT_SHOW_ON_CARDS,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Public payload for storefront rendering. Never reads across scopes.
     * The public key is `active` (the storefront's on/off flag); it maps
     * the stored `enabled` column.
     *
     * @return array{active: bool, max_items: int, highlight_differences: bool, show_on_cards: bool}
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $active = $settings['enabled'] === true;
        return [
            'active' => $active,
            'max_items' => $active ? ($this->intValue($settings['max_items'] ?? null) ?? self::DEFAULT_MAX_ITEMS) : self::DEFAULT_MAX_ITEMS,
            'highlight_differences' => $active ? ($this->boolValue($settings['highlight_differences'] ?? null) ?? self::DEFAULT_HIGHLIGHT_DIFFERENCES) : self::DEFAULT_HIGHLIGHT_DIFFERENCES,
            'show_on_cards' => $active ? ($this->boolValue($settings['show_on_cards'] ?? null) ?? self::DEFAULT_SHOW_ON_CARDS) : self::DEFAULT_SHOW_ON_CARDS,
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
                'UPDATE ext_compare_settings SET enabled = ?, max_items = ?, highlight_differences = ?, show_on_cards = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Product Compare settings could not be saved');
            }
            $stmt->execute([
                $normalized['enabled'] ? 1 : 0,
                $normalized['max_items'],
                $normalized['highlight_differences'] ? 1 : 0,
                $normalized['show_on_cards'] ? 1 : 0,
                $now,
                ...$params,
                $this->stringValue($existing['id'] ?? ''),
            ]);
            $stmt->closeCursor();
            $saved = $this->find($scope);
            if ($saved === null) {
                throw new \RuntimeException('Product Compare settings could not be saved');
            }
            return $this->present($saved);
        }

        $id = Ids::new();
        $payload = ExtensionScope::merge([
            'id' => $id,
            'enabled' => $normalized['enabled'] ? 1 : 0,
            'max_items' => $normalized['max_items'],
            'highlight_differences' => $normalized['highlight_differences'] ? 1 : 0,
            'show_on_cards' => $normalized['show_on_cards'] ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $scope);
        try {
            Database::table('ext_compare_settings')->insert($payload);
        } catch (\Throwable $exception) {
            $winner = $this->find($scope);
            if ($winner !== null) {
                return $this->present($winner);
            }
            throw new \RuntimeException('Product Compare settings could not be saved', 0, $exception);
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Product Compare settings could not be saved');
        }
        return $this->present($saved);
    }

    /** @return array<string, mixed>|null */
    public function find(CommerceScope $scope): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ext_compare_settings WHERE ' . $where . ' LIMIT 1'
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
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'enabled' => $this->boolValue($row['enabled'] ?? null) ?? self::DEFAULT_ENABLED,
            'max_items' => $this->intValue($row['max_items'] ?? null) ?? self::DEFAULT_MAX_ITEMS,
            'highlight_differences' => $this->boolValue($row['highlight_differences'] ?? null) ?? self::DEFAULT_HIGHLIGHT_DIFFERENCES,
            'show_on_cards' => $this->boolValue($row['show_on_cards'] ?? null) ?? self::DEFAULT_SHOW_ON_CARDS,
            'created_at' => $this->stringValue($row['created_at'] ?? null),
            'updated_at' => $this->stringValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{enabled: bool, max_items: int, highlight_differences: bool, show_on_cards: bool}
     */
    private function normalize(array $data): array
    {
        $enabled = $this->boolValue($data['enabled'] ?? null);
        if ($enabled === null) {
            throw new \InvalidArgumentException('enabled must be a boolean');
        }

        $maxItems = $this->intValue($data['max_items'] ?? null);
        if ($maxItems === null || $maxItems < self::MIN_MAX_ITEMS || $maxItems > self::MAX_MAX_ITEMS) {
            throw new \InvalidArgumentException('max_items must be an integer between ' . self::MIN_MAX_ITEMS . ' and ' . self::MAX_MAX_ITEMS);
        }

        $highlightDifferences = $this->boolValue($data['highlight_differences'] ?? null);
        if ($highlightDifferences === null) {
            throw new \InvalidArgumentException('highlight_differences must be a boolean');
        }

        $showOnCards = $this->boolValue($data['show_on_cards'] ?? null);
        if ($showOnCards === null) {
            throw new \InvalidArgumentException('show_on_cards must be a boolean');
        }

        return [
            'enabled' => $enabled,
            'max_items' => $maxItems,
            'highlight_differences' => $highlightDifferences,
            'show_on_cards' => $showOnCards,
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
