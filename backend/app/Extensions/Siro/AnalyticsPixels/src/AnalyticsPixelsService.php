<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AnalyticsPixels;

use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Store/channel scoped analytics pixel settings (GA4, Meta, TikTok,
 * Pinterest). A scope owns at most one row (UNIQUE store_id + channel_id),
 * and every read/write filters by CommerceScope.
 *
 * Pixel identifiers are public by design (they ship in page source on every
 * storefront that uses them); no secret, access token or server-side event
 * credential is stored here. An empty identifier disables that channel.
 * A disabled scope exposes no identifiers through the public payload.
 */
final class AnalyticsPixelsService
{
    /** GA4 measurement id, e.g. G-ABC123XYZ0. */
    public const GA4_PATTERN = '/^G-[A-Z0-9]{4,20}$/';

    /** Meta pixel id: numeric, issued ids are 15-16 digits. */
    public const META_PATTERN = '/^\d{5,20}$/';

    /** TikTok pixel id: alphanumeric SDK id, e.g. C9A1B2C3D4E5F6G7H8I9. */
    public const TIKTOK_PATTERN = '/^[A-Za-z0-9]{10,32}$/';

    /** Pinterest tag id: numeric, issued ids are 13 digits. */
    public const PINTEREST_PATTERN = '/^\d{5,20}$/';

    private const COLUMNS = 'id, store_id, channel_id, enabled, ga4_measurement_id, meta_pixel_id, '
        . 'tiktok_pixel_id, pinterest_tag_id, consent_required, created_at, updated_at';

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->find($scope);
        if ($row !== null) {
            return $this->present($row);
        }
        return $this->defaults($scope);
    }

    /**
     * Public storefront payload. Disabled scopes expose no identifiers, and
     * an empty identifier is reported as null so the loader skips that
     * channel instead of injecting a script with a blank id.
     *
     * @return array{enabled: bool, consent_required: bool, ga4_measurement_id: ?string,
     *               meta_pixel_id: ?string, tiktok_pixel_id: ?string, pinterest_tag_id: ?string}
     */
    public function publicData(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $enabled = ($settings['enabled'] ?? false) === true;
        return [
            'enabled' => $enabled,
            'consent_required' => ($settings['consent_required'] ?? true) === true,
            'ga4_measurement_id' => $enabled ? $this->nullableId($settings['ga4_measurement_id'] ?? null) : null,
            'meta_pixel_id' => $enabled ? $this->nullableId($settings['meta_pixel_id'] ?? null) : null,
            'tiktok_pixel_id' => $enabled ? $this->nullableId($settings['tiktok_pixel_id'] ?? null) : null,
            'pinterest_tag_id' => $enabled ? $this->nullableId($settings['pinterest_tag_id'] ?? null) : null,
        ];
    }

    /**
     * Idempotent upsert for the scope. Missing fields keep the current value
     * (or the default), so replaying the same body returns the same row.
     * An empty string (or null) identifier clears that channel.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->find($scope);
        $present = $current !== null ? $this->present($current) : $this->defaults($scope);

        /** @var array{enabled: bool, ga4_measurement_id: string, meta_pixel_id: string,
         *              tiktok_pixel_id: string, pinterest_tag_id: string, consent_required: bool} $normalized */
        $normalized = [
            'enabled' => array_key_exists('enabled', $data)
                ? $this->normalizeBool($data['enabled'], 'enabled')
                : (($present['enabled'] ?? false) === true),
            'ga4_measurement_id' => array_key_exists('ga4_measurement_id', $data)
                ? $this->normalizeGa4($data['ga4_measurement_id'])
                : $this->stringValue($present['ga4_measurement_id'] ?? ''),
            'meta_pixel_id' => array_key_exists('meta_pixel_id', $data)
                ? $this->normalizeNumericId($data['meta_pixel_id'], 'meta_pixel_id', self::META_PATTERN)
                : $this->stringValue($present['meta_pixel_id'] ?? ''),
            'tiktok_pixel_id' => array_key_exists('tiktok_pixel_id', $data)
                ? $this->normalizeTikTok($data['tiktok_pixel_id'])
                : $this->stringValue($present['tiktok_pixel_id'] ?? ''),
            'pinterest_tag_id' => array_key_exists('pinterest_tag_id', $data)
                ? $this->normalizeNumericId($data['pinterest_tag_id'], 'pinterest_tag_id', self::PINTEREST_PATTERN)
                : $this->stringValue($present['pinterest_tag_id'] ?? ''),
            'consent_required' => array_key_exists('consent_required', $data)
                ? $this->normalizeBool($data['consent_required'], 'consent_required')
                : (($present['consent_required'] ?? true) === true),
        ];

        $now = date('Y-m-d H:i:s');

        if ($current !== null) {
            return $this->updateExisting($scope, $current, $normalized, $now);
        }

        try {
            Database::table('ext_analytics_pixels')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'enabled' => $normalized['enabled'] ? 1 : 0,
                'ga4_measurement_id' => $normalized['ga4_measurement_id'],
                'meta_pixel_id' => $normalized['meta_pixel_id'],
                'tiktok_pixel_id' => $normalized['tiktok_pixel_id'],
                'pinterest_tag_id' => $normalized['pinterest_tag_id'],
                'consent_required' => $normalized['consent_required'] ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            $winner = $this->find($scope);
            if ($winner === null) {
                throw new \RuntimeException('Analytics pixel settings could not be saved', 0, $exception);
            }
            return $this->updateExisting($scope, $winner, $normalized, $now);
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Analytics pixel settings could not be saved');
        }
        return $this->present($saved);
    }

    /**
     * @param array<string, mixed> $current
     * @param array{enabled: bool, ga4_measurement_id: string, meta_pixel_id: string,
     *              tiktok_pixel_id: string, pinterest_tag_id: string, consent_required: bool} $normalized
     * @return array<string, mixed>
     */
    private function updateExisting(CommerceScope $scope, array $current, array $normalized, string $now): array
    {
        $id = is_string($current['id'] ?? null) ? $current['id'] : '';
        if ($id === '') {
            throw new \RuntimeException('Analytics pixel settings could not be saved');
        }
        $stmt = Database::connection()->prepare(
            'UPDATE ext_analytics_pixels SET enabled = ?, ga4_measurement_id = ?, meta_pixel_id = ?, '
            . 'tiktok_pixel_id = ?, pinterest_tag_id = ?, consent_required = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Analytics pixel settings could not be saved');
        }
        $stmt->execute([
            $normalized['enabled'] ? 1 : 0,
            $normalized['ga4_measurement_id'],
            $normalized['meta_pixel_id'],
            $normalized['tiktok_pixel_id'],
            $normalized['pinterest_tag_id'],
            $normalized['consent_required'] ? 1 : 0,
            $now,
            $scope->storeId,
            $scope->channelId,
            $id,
        ]);

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Analytics pixel settings could not be saved');
        }
        return $this->present($saved);
    }

    /** @return array<string, mixed>|null */
    private function find(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ext_analytics_pixels WHERE store_id = ? AND channel_id = ? LIMIT 1'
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

    /** @return array<string, mixed> */
    private function defaults(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'ga4_measurement_id' => '',
            'meta_pixel_id' => '',
            'tiktok_pixel_id' => '',
            'pinterest_tag_id' => '',
            'consent_required' => true,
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
        return [
            'id' => $this->stringValue($row['id'] ?? ''),
            'store_id' => $this->stringValue($row['store_id'] ?? ''),
            'channel_id' => $this->stringValue($row['channel_id'] ?? ''),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'ga4_measurement_id' => $this->stringValue($row['ga4_measurement_id'] ?? ''),
            'meta_pixel_id' => $this->stringValue($row['meta_pixel_id'] ?? ''),
            'tiktok_pixel_id' => $this->stringValue($row['tiktok_pixel_id'] ?? ''),
            'pinterest_tag_id' => $this->stringValue($row['pinterest_tag_id'] ?? ''),
            'consent_required' => $this->boolValue($row['consent_required'] ?? null),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    private function nullableId(mixed $value): ?string
    {
        $id = trim($this->stringValue($value));
        return $id !== '' ? $id : null;
    }

    private function normalizeGa4(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('ga4_measurement_id must be a string');
        }
        $id = strtoupper(trim($value));
        if ($id === '') {
            return '';
        }
        if (preg_match(self::GA4_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException('ga4_measurement_id must look like G-XXXXXXXXXX');
        }
        return $id;
    }

    private function normalizeTikTok(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('tiktok_pixel_id must be a string');
        }
        $id = trim($value);
        if ($id === '') {
            return '';
        }
        if (preg_match(self::TIKTOK_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException('tiktok_pixel_id must be 10-32 alphanumeric characters');
        }
        return $id;
    }

    private function normalizeNumericId(mixed $value, string $field, string $pattern): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $id = trim($value);
        if ($id === '') {
            return '';
        }
        if (preg_match($pattern, $id) !== 1) {
            throw new \InvalidArgumentException($field . ' must be 5-20 digits');
        }
        return $id;
    }

    private function normalizeBool(mixed $value, string $field): bool
    {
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
