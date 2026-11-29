<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FrequentlyBoughtTogether;

use App\Modules\Extension\Application\ExtensionScope;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped Frequently Bought Together settings. Every read and
 * write filters by CommerceScope through ExtensionScope (never a hand-written
 * scope fragment). A scope owns at most one settings row (unique
 * store_id + channel_id), so saving is naturally idempotent.
 *
 * This is the plugin's ONLY table. Affinity data lives in the core affinity
 * tables, owned by the Smart rollup (`smart:aggregate`, hourly); this plugin
 * never reads them (no SQL, no model) and stores no product relationships,
 * orders, or scores anywhere.
 */
final class FrequentlyBoughtTogetherService
{
    public const DEFAULT_PDP_ENABLED = true;
    public const DEFAULT_CART_ENABLED = true;
    public const DEFAULT_MAX_ITEMS = 4;
    public const DEFAULT_CART_FALLBACK = 'hide';

    /** @var list<string> */
    public const CART_FALLBACKS = ['hide', 'bestsellers'];

    private const COLUMNS = 'id, store_id, channel_id, pdp_enabled, cart_enabled, max_items, cart_fallback, created_at, updated_at';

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
            'pdp_enabled' => self::DEFAULT_PDP_ENABLED,
            'cart_enabled' => self::DEFAULT_CART_ENABLED,
            'max_items' => self::DEFAULT_MAX_ITEMS,
            'cart_fallback' => self::DEFAULT_CART_FALLBACK,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Public payload for the storefront gate + `max_items`. Never reads
     * across scopes.
     *
     * @return array{pdp_enabled: bool, cart_enabled: bool, max_items: int, cart_fallback: string}
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        return [
            'pdp_enabled' => $settings['pdp_enabled'] === true,
            'cart_enabled' => $settings['cart_enabled'] === true,
            'max_items' => $this->intValue($settings['max_items'] ?? null) ?? self::DEFAULT_MAX_ITEMS,
            'cart_fallback' => $this->stringValue($settings['cart_fallback'] ?? null) !== '' ? $this->stringValue($settings['cart_fallback'] ?? null) : self::DEFAULT_CART_FALLBACK,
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
                'UPDATE ext_fbt_settings SET pdp_enabled = ?, cart_enabled = ?, max_items = ?, cart_fallback = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Frequently Bought Together settings could not be saved');
            }
            $stmt->execute([
                $normalized['pdp_enabled'] ? 1 : 0,
                $normalized['cart_enabled'] ? 1 : 0,
                $normalized['max_items'],
                $normalized['cart_fallback'],
                $now,
                ...$params,
                $this->stringValue($existing['id'] ?? ''),
            ]);
            $saved = $this->find($scope);
            if ($saved === null) {
                throw new \RuntimeException('Frequently Bought Together settings could not be saved');
            }
            return $this->present($saved);
        }

        $id = Ids::new();
        $payload = ExtensionScope::merge([
            'id' => $id,
            'pdp_enabled' => $normalized['pdp_enabled'] ? 1 : 0,
            'cart_enabled' => $normalized['cart_enabled'] ? 1 : 0,
            'max_items' => $normalized['max_items'],
            'cart_fallback' => $normalized['cart_fallback'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $scope);
        try {
            Database::table('ext_fbt_settings')->insert($payload);
        } catch (\Throwable $exception) {
            $winner = $this->find($scope);
            if ($winner !== null) {
                return $this->present($winner);
            }
            throw new \RuntimeException('Frequently Bought Together settings could not be saved', 0, $exception);
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Frequently Bought Together settings could not be saved');
        }
        return $this->present($saved);
    }

    /** @return array<string, mixed>|null */
    public function find(CommerceScope $scope): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ext_fbt_settings WHERE ' . $where . ' LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute($params);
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
        ExtensionScope::assertScoped($clean, $scope);
        return $clean;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $maxItems = $this->intValue($row['max_items'] ?? null) ?? self::DEFAULT_MAX_ITEMS;
        $fallback = $this->stringValue($row['cart_fallback'] ?? null);
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'pdp_enabled' => $this->boolValue($row['pdp_enabled'] ?? null) ?? self::DEFAULT_PDP_ENABLED,
            'cart_enabled' => $this->boolValue($row['cart_enabled'] ?? null) ?? self::DEFAULT_CART_ENABLED,
            'max_items' => $maxItems >= 1 && $maxItems <= 4 ? $maxItems : self::DEFAULT_MAX_ITEMS,
            'cart_fallback' => in_array($fallback, self::CART_FALLBACKS, true) ? $fallback : self::DEFAULT_CART_FALLBACK,
            'created_at' => $this->stringValue($row['created_at'] ?? null),
            'updated_at' => $this->stringValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{pdp_enabled: bool, cart_enabled: bool, max_items: int, cart_fallback: string}
     */
    private function normalize(array $data): array
    {
        $pdpEnabled = $this->boolValue($data['pdp_enabled'] ?? null);
        if ($pdpEnabled === null) {
            throw new \InvalidArgumentException('pdp_enabled must be a boolean');
        }

        $cartEnabled = $this->boolValue($data['cart_enabled'] ?? null);
        if ($cartEnabled === null) {
            throw new \InvalidArgumentException('cart_enabled must be a boolean');
        }

        $maxItems = $data['max_items'] ?? null;
        if (is_string($maxItems) && filter_var($maxItems, FILTER_VALIDATE_INT) !== false) {
            $maxItems = (int) $maxItems;
        }
        if (!is_int($maxItems) || $maxItems < 1 || $maxItems > 4) {
            throw new \InvalidArgumentException('max_items must be an integer between 1 and 4');
        }

        $fallback = isset($data['cart_fallback']) && is_string($data['cart_fallback']) ? trim($data['cart_fallback']) : '';
        if (!in_array($fallback, self::CART_FALLBACKS, true)) {
            throw new \InvalidArgumentException('cart_fallback must be one of: hide, bestsellers');
        }

        return [
            'pdp_enabled' => $pdpEnabled,
            'cart_enabled' => $cartEnabled,
            'max_items' => $maxItems,
            'cart_fallback' => $fallback,
        ];
    }

    private function stringValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return is_scalar($value) ? (string) $value : '';
    }

    private function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return (int) $value;
        }
        return null;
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
}
