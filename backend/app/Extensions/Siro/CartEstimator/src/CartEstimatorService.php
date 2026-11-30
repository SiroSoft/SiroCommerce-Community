<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CartEstimator;

use App\Modules\Extension\Application\ExtensionScope;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped Cart Estimator settings. Every read and write filters
 * by CommerceScope through ExtensionScope (never a hand-written scope
 * fragment). A scope owns at most one settings row (unique
 * store_id + channel_id), so saving is naturally idempotent.
 *
 * This is the plugin's ONLY table. The plugin stores no shopper data
 * server-side at all: destinations live only in the shopper's browser
 * (form state + sessionStorage) and go to core's two endpoints
 * (shipping-estimate + cart quote), which need them to compute. No rates,
 * no fees, no thresholds, no tax rules and no coupons are stored here —
 * the coupon half of the original C4 is CUT (G14, see README.md).
 */
final class CartEstimatorService
{
    public const DEFAULT_ENABLED = true;
    public const DEFAULT_COUNTRY = 'VN';
    public const DEFAULT_CACHE_TTL_SECONDS = 300;
    public const DEFAULT_SHOW_TAX_LINE = true;

    public const MIN_CACHE_TTL_SECONDS = 60;
    public const MAX_CACHE_TTL_SECONDS = 3600;

    private const COLUMNS = 'id, store_id, channel_id, enabled, default_country, cache_ttl_seconds, show_tax_line, created_at, updated_at';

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
            'default_country' => self::DEFAULT_COUNTRY,
            'cache_ttl_seconds' => self::DEFAULT_CACHE_TTL_SECONDS,
            'show_tax_line' => self::DEFAULT_SHOW_TAX_LINE,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Seed the defaults row for the scope (spec §9: seeded on first
     * enable, so the admin panel shows the defaults without a first save).
     * No-op when a row already exists, so a merchant-edited row is never
     * overwritten. Best effort: callers (Extension::boot) swallow failures;
     * reads fall back to the same defaults.
     */
    public function seedSettings(CommerceScope $scope): void
    {
        if ($this->find($scope) !== null) {
            return;
        }
        $this->save($scope, [
            'enabled' => self::DEFAULT_ENABLED,
            'default_country' => self::DEFAULT_COUNTRY,
            'cache_ttl_seconds' => self::DEFAULT_CACHE_TTL_SECONDS,
            'show_tax_line' => self::DEFAULT_SHOW_TAX_LINE,
        ]);
    }

    /**
     * Public payload for the storefront gate. Never reads across scopes.
     *
     * @return array{enabled: bool, default_country: string, cache_ttl_seconds: int, show_tax_line: bool}
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        return [
            'enabled' => $settings['enabled'] === true,
            'default_country' => $this->stringValue($settings['default_country'] ?? null) !== '' ? $this->stringValue($settings['default_country'] ?? null) : self::DEFAULT_COUNTRY,
            'cache_ttl_seconds' => $this->intValue($settings['cache_ttl_seconds'] ?? null) ?? self::DEFAULT_CACHE_TTL_SECONDS,
            'show_tax_line' => $settings['show_tax_line'] === true,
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
                'UPDATE ext_cart_estimator_settings SET enabled = ?, default_country = ?, cache_ttl_seconds = ?, show_tax_line = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Cart Estimator settings could not be saved');
            }
            $stmt->execute([
                $normalized['enabled'] ? 1 : 0,
                $normalized['default_country'],
                $normalized['cache_ttl_seconds'],
                $normalized['show_tax_line'] ? 1 : 0,
                $now,
                ...$params,
                $this->stringValue($existing['id'] ?? ''),
            ]);
            $saved = $this->find($scope);
            if ($saved === null) {
                throw new \RuntimeException('Cart Estimator settings could not be saved');
            }
            return $this->present($saved);
        }

        $id = Ids::new();
        $payload = ExtensionScope::merge([
            'id' => $id,
            'enabled' => $normalized['enabled'] ? 1 : 0,
            'default_country' => $normalized['default_country'],
            'cache_ttl_seconds' => $normalized['cache_ttl_seconds'],
            'show_tax_line' => $normalized['show_tax_line'] ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $scope);
        try {
            Database::table('ext_cart_estimator_settings')->insert($payload);
        } catch (\Throwable $exception) {
            $winner = $this->find($scope);
            if ($winner !== null) {
                return $this->present($winner);
            }
            throw new \RuntimeException('Cart Estimator settings could not be saved', 0, $exception);
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Cart Estimator settings could not be saved');
        }
        return $this->present($saved);
    }

    /** @return array<string, mixed>|null */
    public function find(CommerceScope $scope): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ext_cart_estimator_settings WHERE ' . $where . ' LIMIT 1'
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
        $country = strtoupper($this->stringValue($row['default_country'] ?? null));
        $ttl = $this->intValue($row['cache_ttl_seconds'] ?? null) ?? self::DEFAULT_CACHE_TTL_SECONDS;
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'enabled' => $this->boolValue($row['enabled'] ?? null) ?? self::DEFAULT_ENABLED,
            'default_country' => preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : self::DEFAULT_COUNTRY,
            'cache_ttl_seconds' => $ttl >= self::MIN_CACHE_TTL_SECONDS && $ttl <= self::MAX_CACHE_TTL_SECONDS ? $ttl : self::DEFAULT_CACHE_TTL_SECONDS,
            'show_tax_line' => $this->boolValue($row['show_tax_line'] ?? null) ?? self::DEFAULT_SHOW_TAX_LINE,
            'created_at' => $this->stringValue($row['created_at'] ?? null),
            'updated_at' => $this->stringValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{enabled: bool, default_country: string, cache_ttl_seconds: int, show_tax_line: bool}
     */
    private function normalize(array $data): array
    {
        $enabled = $this->boolValue($data['enabled'] ?? null);
        if ($enabled === null) {
            throw new \InvalidArgumentException('enabled must be a boolean');
        }

        $country = isset($data['default_country']) && is_string($data['default_country']) ? strtoupper(trim($data['default_country'])) : '';
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new \InvalidArgumentException('default_country must be a 2-letter country code');
        }

        $ttl = $data['cache_ttl_seconds'] ?? null;
        if (is_string($ttl) && filter_var($ttl, FILTER_VALIDATE_INT) !== false) {
            $ttl = (int) $ttl;
        }
        if (!is_int($ttl) || $ttl < self::MIN_CACHE_TTL_SECONDS || $ttl > self::MAX_CACHE_TTL_SECONDS) {
            throw new \InvalidArgumentException('cache_ttl_seconds must be an integer between 60 and 3600');
        }

        $showTaxLine = $this->boolValue($data['show_tax_line'] ?? null);
        if ($showTaxLine === null) {
            throw new \InvalidArgumentException('show_tax_line must be a boolean');
        }

        return [
            'enabled' => $enabled,
            'default_country' => $country,
            'cache_ttl_seconds' => $ttl,
            'show_tax_line' => $showTaxLine,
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
