<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FlatRateShipping;

use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped flat-rate shipping settings. Every read and write
 * filters by CommerceScope. A scope owns at most one settings row (unique
 * store_id + channel_id), so saving is naturally idempotent.
 *
 * There is intentionally no `active` flag: on/off is the extension
 * lifecycle (enabled in the registry) plus the operator's SHIPPING_PROVIDER
 * choice. The settings are only the two numbers.
 */
final class FlatRateSettingsService
{
    /**
     * Shipped manifest config defaults — the single source is
     * Extension::configDefaults() (manifest `config`). These aliases exist
     * so the service never restates the literals: 30000 / 500000 are
     * explicit, documented, merchant-overridable defaults, not hidden
     * magic numbers. The migration column defaults mirror the same values.
     */
    public const DEFAULT_FLAT_MINOR = Extension::DEFAULT_FLAT_MINOR;
    public const DEFAULT_FREE_OVER_MINOR = Extension::DEFAULT_FREE_OVER_MINOR;

    private const COLUMNS = 'id, store_id, channel_id, flat_minor, free_over_minor, created_at, updated_at';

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
            'flat_minor' => self::DEFAULT_FLAT_MINOR,
            'free_over_minor' => self::DEFAULT_FREE_OVER_MINOR,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * Public payload for storefront display. Never reads across scopes.
     *
     * @return array{flat_minor: int, free_over_minor: int, currency: string}
     */
    public function publicSettings(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        return [
            'flat_minor' => $this->intValue($settings['flat_minor'] ?? null) ?? self::DEFAULT_FLAT_MINOR,
            'free_over_minor' => $this->intValue($settings['free_over_minor'] ?? null) ?? self::DEFAULT_FREE_OVER_MINOR,
            'currency' => $scope->currency !== '' ? $scope->currency : 'VND',
        ];
    }

    /**
     * Upsert the rates for the scope. Replays with the same payload return
     * the same canonical row; a concurrent insert race retries as an
     * UPDATE with this caller's values (last-write-wins) instead of
     * silently returning the winner's row.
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
            return $this->updateRow($scope, $existing, $normalized, $now);
        }

        $id = Ids::new();
        try {
            Database::table('ext_flat_rate_settings')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'flat_minor' => $normalized['flat_minor'],
                'free_over_minor' => $normalized['free_over_minor'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            // Concurrent insert race: the other writer's row won. Retry as
            // an UPDATE with this caller's values (last-write-wins) instead
            // of silently returning the winner's stale row with 200.
            $winner = $this->find($scope);
            if ($winner !== null) {
                return $this->updateRow($scope, $winner, $normalized, $now);
            }
            throw new \RuntimeException('Flat rate settings could not be saved', 0, $exception);
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Flat rate settings could not be saved');
        }
        return $this->present($saved);
    }

    /**
     * @param array<string, mixed> $existing
     * @param array{flat_minor: int, free_over_minor: int} $normalized
     * @return array<string, mixed>
     */
    private function updateRow(CommerceScope $scope, array $existing, array $normalized, string $now): array
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_flat_rate_settings SET flat_minor = ?, free_over_minor = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Flat rate settings could not be saved');
        }
        $stmt->execute([
            $normalized['flat_minor'],
            $normalized['free_over_minor'],
            $now,
            $scope->storeId,
            $scope->channelId,
            $this->stringValue($existing['id'] ?? ''),
        ]);
        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Flat rate settings could not be saved');
        }
        return $this->present($saved);
    }

    /**
     * @return array<string, mixed>|null
     * @throws \RuntimeException when the row cannot be read (e.g. the
     * statement cannot be prepared or executed). Only "no row for this
     * scope" returns null — a read error must surface, never silently
     * fall back to the defaults.
     */
    public function find(CommerceScope $scope): ?array
    {
        try {
            $stmt = Database::connection()->prepare(
                'SELECT ' . self::COLUMNS . ' FROM ext_flat_rate_settings WHERE store_id = ? AND channel_id = ? LIMIT 1'
            );
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Flat rate settings could not be read', 0, $exception);
        }
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Flat rate settings could not be read');
        }
        try {
            $stmt->execute([$scope->storeId, $scope->channelId]);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Flat rate settings could not be read', 0, $exception);
        }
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

    /**
     * @param array<string, mixed> $data
     * @return array{flat_minor: int, free_over_minor: int}
     */
    private function normalize(array $data): array
    {
        $flat = $this->intValue($data['flat_minor'] ?? null);
        if ($flat === null || $flat < 0) {
            throw new \InvalidArgumentException('flat_minor must be a non-negative integer');
        }
        $freeOver = $this->intValue($data['free_over_minor'] ?? null);
        if ($freeOver === null || $freeOver < 0) {
            throw new \InvalidArgumentException('free_over_minor must be a non-negative integer');
        }
        return ['flat_minor' => $flat, 'free_over_minor' => $freeOver];
    }

    private function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'store_id' => $this->stringValue($row['store_id'] ?? ''),
            'channel_id' => $this->stringValue($row['channel_id'] ?? ''),
            'flat_minor' => $this->intValue($row['flat_minor'] ?? null) ?? self::DEFAULT_FLAT_MINOR,
            'free_over_minor' => $this->intValue($row['free_over_minor'] ?? null) ?? self::DEFAULT_FREE_OVER_MINOR,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    private function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return '';
    }
}
