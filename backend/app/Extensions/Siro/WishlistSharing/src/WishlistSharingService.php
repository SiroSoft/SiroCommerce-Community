<?php

declare(strict_types=1);

namespace App\Extensions\Siro\WishlistSharing;

use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Wishlist\Application\WishlistService;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Wishlist Sharing (siro/wishlist-sharing, Free-only).
 *
 * The plugin owns ONLY the share layer: settings + one share row per owner
 * per scope (token hash + visibility + message + expiry + counters). Item
 * truth stays in core `wishlists`, read exclusively through
 * `WishlistService::list(customerId)` resolved from the container
 * (GiftCardsService precedent: `Container::getInstance()->make(...)`).
 * It never issues raw SQL against core tables and never writes cart rows.
 *
 * Token rules (SPEC §6.1): `bin2hex(random_bytes(32))`, only the SHA-256
 * hash is stored; the raw token is returned to the owner exactly once (in
 * the create/regenerate response) and is never stored, never logged, and
 * never appears in any admin panel or API response again. Revoke deletes
 * the hash (link 404s immediately); regenerate replaces it (old link 404s
 * immediately); toggling private -> link-only reuses the existing hash.
 * Unknown / revoked / private / expired tokens all resolve to the same
 * 404 — there is no oracle.
 *
 * Reads use `Database::select()` + a `firstRow()` helper (never
 * `Database::first()` — PLATFORM-BUG-1: a leftover active statement
 * breaks SQLITE_LOCKED on DROP TABLE during uninstall-with-remove-data).
 * Every read/write filters by CommerceScope through ExtensionScope (never
 * a hand-written scope fragment).
 */
final class WishlistSharingService
{
    public const EXTENSION_ID = 'siro/wishlist-sharing';

    public const DEFAULT_ENABLED = true;
    public const DEFAULT_EXPIRY_DAYS = null;
    public const DEFAULT_MESSAGE_MAX_LENGTH = 280;
    public const MAX_MESSAGE_MAX_LENGTH = 500;

    /** @var list<int> */
    public const EXPIRY_OPTIONS = [7, 30, 90];

    private const SHARE_COLUMNS = 'id, store_id, channel_id, customer_id, visibility, token_hash, message, expires_at, views_count, added_count, added_lines, revoked_at, last_viewed_at, created_at, updated_at';
    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, default_expiry_days, message_max_length, created_at, updated_at';

    public static function storefrontBaseUrl(): string
    {
        $url = trim((string) (Env::get('STOREFRONT_URL', '') !== '' ? Env::get('STOREFRONT_URL', '') : Env::get('APP_URL', 'https://ecommerce.sirophp.com')));
        return rtrim($url, '/') ?: 'https://ecommerce.sirophp.com';
    }

    public static function shareUrl(string $token): string
    {
        return self::storefrontBaseUrl() . '/?wishlist-share=' . $token;
    }

    // ------------------------------------------------------------- settings

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row !== null) {
            return $this->presentSettings($row);
        }
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => self::DEFAULT_ENABLED,
            'default_expiry_days' => self::DEFAULT_EXPIRY_DAYS,
            'message_max_length' => self::DEFAULT_MESSAGE_MAX_LENGTH,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $normalized = $this->normalizeSettings($data);
        $existing = $this->findSettings($scope);
        $now = date('Y-m-d H:i:s');

        if ($existing !== null) {
            [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_wishlist_sharing_settings SET enabled = ?, default_expiry_days = ?, message_max_length = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Wishlist sharing settings could not be saved');
            }
            $stmt->execute([
                $normalized['enabled'] ? 1 : 0,
                $normalized['default_expiry_days'],
                $normalized['message_max_length'],
                $now,
                ...$params,
                $this->stringValue($existing['id'] ?? ''),
            ]);
            $stmt->closeCursor();
            $saved = $this->findSettings($scope);
            if ($saved === null) {
                throw new \RuntimeException('Wishlist sharing settings could not be saved');
            }
            return $this->presentSettings($saved);
        }

        $payload = ExtensionScope::merge([
            'id' => Ids::new(),
            'enabled' => $normalized['enabled'] ? 1 : 0,
            'default_expiry_days' => $normalized['default_expiry_days'],
            'message_max_length' => $normalized['message_max_length'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $scope);
        try {
            Database::table('ext_wishlist_sharing_settings')->insert($payload);
        } catch (\Throwable $exception) {
            $winner = $this->findSettings($scope);
            if ($winner !== null) {
                return $this->presentSettings($winner);
            }
            throw new \RuntimeException('Wishlist sharing settings could not be saved', 0, $exception);
        }

        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Wishlist sharing settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed>|null */
    public function findSettings(CommerceScope $scope): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $row = $this->firstRow(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_wishlist_sharing_settings WHERE ' . $where . ' LIMIT 1',
            $params
        );
        if ($row === null) {
            return null;
        }
        ExtensionScope::assertScoped($row, $scope);
        return $row;
    }

    // ------------------------------------------------------------ owner share

    /** @return array<string, mixed>|null */
    public function myShare(CommerceScope $scope, string $customerId): ?array
    {
        $row = $this->findShare($scope, $customerId);
        if ($row === null) {
            return null;
        }
        return $this->presentShare($row);
    }

    /**
     * Owner update. Returns the share plus `link` — the full share URL —
     * ONLY when a fresh token was minted by this call (first enable or a
     * regenerate). On every other call `link` is null: the raw token is
     * never stored server-side, so it cannot be re-issued later. The
     * storefront keeps the link the owner was just shown (same-browser
     * localStorage, like any bookmark) so it stays copyable there.
     *
     * @param array<string, mixed> $data
     * @return array{share: array<string, mixed>, link: string|null}
     */
    public function updateMine(CommerceScope $scope, string $customerId, array $data): array
    {
        $settings = $this->settings($scope);
        $maxLength = $this->intValue($settings['message_max_length'] ?? null) ?? self::DEFAULT_MESSAGE_MAX_LENGTH;

        $visibility = null;
        if (array_key_exists('visibility', $data) && $data['visibility'] !== null) {
            if (!is_string($data['visibility']) || !in_array($data['visibility'], ['private', 'link_only'], true)) {
                throw new \InvalidArgumentException('visibility must be private or link_only');
            }
            $visibility = $data['visibility'];
        }

        $messageSet = array_key_exists('message', $data) && $data['message'] !== null;
        $message = null;
        if ($messageSet) {
            if (!is_string($data['message'])) {
                throw new \InvalidArgumentException('message must be a string');
            }
            $message = trim($data['message']);
            if ($message !== '' && $maxLength === 0) {
                throw new \InvalidArgumentException('messages are disabled by the store');
            }
            if (mb_strlen($message) > $maxLength) {
                throw new \InvalidArgumentException('message must be at most ' . $maxLength . ' characters');
            }
            $message = $message === '' ? null : $message;
        }

        $expirySet = array_key_exists('expiry_days', $data);
        $expiresAt = null;
        $expiryTouched = false;
        if ($expirySet) {
            $expiryTouched = true;
            $expiryDays = $data['expiry_days'];
            if ($expiryDays === null) {
                $expiresAt = null;
            } elseif (is_int($expiryDays) && in_array($expiryDays, self::EXPIRY_OPTIONS, true)) {
                $expiresAt = date('Y-m-d H:i:s', time() + ($expiryDays * 86400));
            } else {
                throw new \InvalidArgumentException('expiry_days must be null, 7, 30 or 90');
            }
        }

        $now = date('Y-m-d H:i:s');
        $row = $this->findShare($scope, $customerId);
        $link = null;

        if ($row === null) {
            $token = null;
            $tokenHash = null;
            $nextVisibility = $visibility ?? 'private';
            if ($nextVisibility === 'link_only') {
                $token = $this->newToken();
                $tokenHash = hash('sha256', $token);
                $link = self::shareUrl($token);
            }
            if (!$expiryTouched) {
                $expiresAt = $this->defaultExpiresAt($settings);
            }
            $payload = ExtensionScope::merge([
                'id' => Ids::new(),
                'customer_id' => $customerId,
                'visibility' => $nextVisibility,
                'token_hash' => $tokenHash,
                'message' => $message,
                'expires_at' => $nextVisibility === 'link_only' ? $expiresAt : null,
                'views_count' => 0,
                'added_count' => 0,
                'added_lines' => 0,
                'revoked_at' => null,
                'last_viewed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $scope);
            Database::table('ext_wishlist_sharing_shares')->insert($payload);
            $saved = $this->findShare($scope, $customerId);
            if ($saved === null) {
                throw new \RuntimeException('Wishlist share could not be saved');
            }
            return ['share' => $this->presentShare($saved), 'link' => $link];
        }

        $updates = ['updated_at = ?'];
        $params = [$now];
        if ($visibility !== null) {
            $updates[] = 'visibility = ?';
            $params[] = $visibility;
        }
        if ($messageSet) {
            $updates[] = 'message = ?';
            $params[] = $message;
        }
        if ($expiryTouched) {
            $updates[] = 'expires_at = ?';
            $params[] = $expiresAt;
        }
        $nextVisibility = $visibility ?? $this->stringValue($row['visibility'] ?? 'private');
        $hasToken = $this->stringValue($row['token_hash'] ?? null) !== '';
        if ($nextVisibility === 'link_only' && !$hasToken) {
            $token = $this->newToken();
            $updates[] = 'token_hash = ?';
            $params[] = hash('sha256', $token);
            $updates[] = 'revoked_at = ?';
            $params[] = null;
            if (!$expiryTouched) {
                $updates[] = 'expires_at = ?';
                $params[] = $this->defaultExpiresAt($settings);
            }
            $link = self::shareUrl($token);
        }
        if ($nextVisibility === 'link_only' && $hasToken && $this->stringValue($row['revoked_at'] ?? null) !== '') {
            // Re-enabling a revoked link restores it: clear the revoke mark.
            $updates[] = 'revoked_at = ?';
            $params[] = null;
        }
        if ($nextVisibility === 'private') {
            // Toggling off keeps the token hash (U5): re-enabling restores
            // the same link. Only a revoke deletes it.
        }

        [$where, $scopeParams] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_wishlist_sharing_shares SET ' . implode(', ', $updates)
            . ' WHERE ' . $where . ' AND customer_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Wishlist share could not be saved');
        }
        $stmt->execute([...$params, ...$scopeParams, $customerId, $this->stringValue($row['id'] ?? '')]);
        $stmt->closeCursor();

        $saved = $this->findShare($scope, $customerId);
        if ($saved === null) {
            throw new \RuntimeException('Wishlist share could not be saved');
        }
        return ['share' => $this->presentShare($saved), 'link' => $link];
    }

    /** @return array{share: array<string, mixed>, link: string} */
    public function regenerate(CommerceScope $scope, string $customerId): array
    {
        $settings = $this->settings($scope);
        $now = date('Y-m-d H:i:s');
        $token = $this->newToken();
        $row = $this->findShare($scope, $customerId);

        if ($row === null) {
            $payload = ExtensionScope::merge([
                'id' => Ids::new(),
                'customer_id' => $customerId,
                'visibility' => 'link_only',
                'token_hash' => hash('sha256', $token),
                'message' => null,
                'expires_at' => $this->defaultExpiresAt($settings),
                'views_count' => 0,
                'added_count' => 0,
                'added_lines' => 0,
                'revoked_at' => null,
                'last_viewed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $scope);
            Database::table('ext_wishlist_sharing_shares')->insert($payload);
        } else {
            // A regenerate on an expired link clears the stale expiry so
            // the fresh link works immediately; a live expiry is kept.
            $expiresAt = $this->stringValue($row['expires_at'] ?? null);
            $keepExpiry = $expiresAt !== '' && $expiresAt > $now;
            [$where, $scopeParams] = ExtensionScope::where(ExtensionScope::fromScope($scope));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_wishlist_sharing_shares SET visibility = ?, token_hash = ?, expires_at = ?, revoked_at = ?, updated_at = ? WHERE ' . $where . ' AND customer_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Wishlist share could not be regenerated');
            }
            $stmt->execute(['link_only', hash('sha256', $token), $keepExpiry ? $expiresAt : null, null, $now, ...$scopeParams, $customerId, $this->stringValue($row['id'] ?? '')]);
            $stmt->closeCursor();
        }

        error_log('[wishlist-sharing] regenerate scope=' . $scope->storeId . '/' . $scope->channelId . ' customer_id=' . $customerId . ' at=' . $now);
        $saved = $this->findShare($scope, $customerId);
        if ($saved === null) {
            throw new \RuntimeException('Wishlist share could not be regenerated');
        }
        return ['share' => $this->presentShare($saved), 'link' => self::shareUrl($token)];
    }

    /** @return array<string, mixed> */
    public function revoke(CommerceScope $scope, string $customerId): array
    {
        $now = date('Y-m-d H:i:s');
        $row = $this->findShare($scope, $customerId);
        if ($row !== null) {
            [$where, $scopeParams] = ExtensionScope::where(ExtensionScope::fromScope($scope));
            $stmt = Database::connection()->prepare(
                'UPDATE ext_wishlist_sharing_shares SET visibility = ?, token_hash = ?, revoked_at = ?, updated_at = ? WHERE ' . $where . ' AND customer_id = ? AND id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute(['private', null, $now, $now, ...$scopeParams, $customerId, $this->stringValue($row['id'] ?? '')]);
                $stmt->closeCursor();
            }
        }
        error_log('[wishlist-sharing] revoke scope=' . $scope->storeId . '/' . $scope->channelId . ' customer_id=' . $customerId . ' at=' . $now);
        $saved = $this->findShare($scope, $customerId);
        if ($saved === null) {
            return [
                'visibility' => 'private',
                'has_token' => false,
                'message' => null,
                'expires_at' => null,
                'views_count' => 0,
                'added_count' => 0,
                'added_lines' => 0,
                'status' => 'private',
            ];
        }
        return $this->presentShare($saved);
    }

    // ------------------------------------------------------------ public read

    /**
     * Resolve a share token to its live public payload, or null for every
     * failure mode (unknown / revoked / private / expired / sharing
     * disabled) — the caller returns the identical 404 for all of them.
     * A successful read increments the raw-views counter.
     *
     * @return array{message: string|null, items: list<array<string, mixed>>, views_count: int}|null
     */
    public function resolveShared(CommerceScope $scope, string $token): ?array
    {
        $row = $this->findShareByToken($scope, $token);
        if ($row === null) {
            return null;
        }
        if ($this->settings($scope)['enabled'] !== true) {
            return null;
        }
        if ($this->stringValue($row['visibility'] ?? '') !== 'link_only') {
            return null;
        }
        $expiresAt = $this->stringValue($row['expires_at'] ?? null);
        if ($expiresAt !== '' && $expiresAt <= date('Y-m-d H:i:s')) {
            return null;
        }

        $this->bumpViews($scope, $row);
        $customerId = $this->stringValue($row['customer_id'] ?? '');
        $items = $this->resolveItems($scope, $customerId);
        $fresh = $this->findShare($scope, $customerId);

        return [
            'message' => $this->stringValue($row['message'] ?? null) === '' ? null : $this->stringValue($row['message'] ?? null),
            'items' => $items,
            'views_count' => $fresh !== null ? ($this->intValue($fresh['views_count'] ?? null) ?? 0) : 0,
        ];
    }

    /**
     * Add-all beacon: best-effort conversion counting. Returns null when
     * the token does not resolve (caller 404s, same body as the read).
     * Throws InvalidArgumentException on out-of-range counts (caller 422s).
     *
     * @return array{ok: bool}|null
     */
    public function recordConverted(CommerceScope $scope, string $token, int $added, int $skipped): ?array
    {
        if ($added < 0 || $skipped < 0) {
            throw new \InvalidArgumentException('added and skipped must be non-negative integers');
        }
        $row = $this->findShareByToken($scope, $token);
        if ($row === null) {
            return null;
        }
        if ($this->settings($scope)['enabled'] !== true) {
            return null;
        }
        if ($this->stringValue($row['visibility'] ?? '') !== 'link_only') {
            return null;
        }
        $expiresAt = $this->stringValue($row['expires_at'] ?? null);
        if ($expiresAt !== '' && $expiresAt <= date('Y-m-d H:i:s')) {
            return null;
        }
        $customerId = $this->stringValue($row['customer_id'] ?? '');
        $listSize = count($this->wishlistService()->list($customerId));
        if ($added + $skipped > $listSize) {
            throw new \InvalidArgumentException('added + skipped must not exceed the list size');
        }

        [$where, $scopeParams] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_wishlist_sharing_shares SET added_count = added_count + 1, added_lines = added_lines + ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Wishlist share conversion could not be recorded');
        }
        $stmt->execute([$added, date('Y-m-d H:i:s'), ...$scopeParams, $this->stringValue($row['id'] ?? '')]);
        $stmt->closeCursor();
        return ['ok' => true];
    }

    // ------------------------------------------------------------------ admin

    /** @return array<string, mixed> */
    public function overview(CommerceScope $scope): array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $now = date('Y-m-d H:i:s');
        $monthAgo = date('Y-m-d H:i:s', time() - (30 * 86400));
        $active = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_wishlist_sharing_shares WHERE ' . $where . " AND visibility = 'link_only' AND token_hash IS NOT NULL AND (expires_at IS NULL OR expires_at > ?)",
            [...$params, $now]
        );
        $private = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_wishlist_sharing_shares WHERE ' . $where . " AND visibility = 'private'",
            $params
        );
        $revoked = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_wishlist_sharing_shares WHERE ' . $where . ' AND revoked_at IS NOT NULL AND revoked_at >= ?',
            [...$params, $monthAgo]
        );
        $totals = $this->firstRow(
            'SELECT COALESCE(SUM(views_count), 0) AS views, COALESCE(SUM(added_lines), 0) AS lines FROM ext_wishlist_sharing_shares WHERE ' . $where,
            $params
        );
        return ['stats' => [
            ['label' => 'Active shares', 'value' => (string) ($this->intValue($active['n'] ?? null) ?? 0)],
            ['label' => 'Private shares', 'value' => (string) ($this->intValue($private['n'] ?? null) ?? 0)],
            ['label' => 'Revoked (last 30 days)', 'value' => (string) ($this->intValue($revoked['n'] ?? null) ?? 0)],
            ['label' => 'Raw views', 'value' => (string) ($this->intValue($totals['views'] ?? null) ?? 0)],
            ['label' => 'Lines added via shared links', 'value' => (string) ($this->intValue($totals['lines'] ?? null) ?? 0)],
            ['label' => 'Scope', 'value' => $scope->storeId . ' / ' . $scope->channelId],
            ['label' => 'Note', 'value' => 'Views are raw hits, not unique visitors.'],
        ]];
    }

    /** @return array<string, mixed> */
    public function sharesTable(CommerceScope $scope): array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT ' . self::SHARE_COLUMNS . ' FROM ext_wishlist_sharing_shares WHERE ' . $where . ' ORDER BY created_at DESC',
            $params
        );
        $owners = $this->ownerLabels(array_map(
            fn (array $row): string => $this->stringValue($row['customer_id'] ?? ''),
            $rows
        ));
        $tableRows = [];
        foreach ($rows as $row) {
            $customerId = $this->stringValue($row['customer_id'] ?? '');
            $tableRows[] = [
                'id' => $this->stringValue($row['id'] ?? null),
                'owner' => $owners[$customerId] ?? ('customer #' . $customerId),
                'created_at' => $this->stringValue($row['created_at'] ?? null),
                'visibility' => $this->stringValue($row['visibility'] ?? null),
                'expires_at' => $this->stringValue($row['expires_at'] ?? null),
                'views' => (string) ($this->intValue($row['views_count'] ?? null) ?? 0),
                'lines_added' => (string) ($this->intValue($row['added_lines'] ?? null) ?? 0),
                'status' => $this->statusOf($row),
            ];
        }
        return ['table' => [
            'columns' => [
                ['key' => 'owner', 'label' => 'Owner'],
                ['key' => 'created_at', 'label' => 'Created'],
                ['key' => 'visibility', 'label' => 'Visibility'],
                ['key' => 'expires_at', 'label' => 'Expiry'],
                ['key' => 'views', 'label' => 'Raw views'],
                ['key' => 'lines_added', 'label' => 'Lines added'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'rows' => $tableRows,
        ]];
    }

    /** @return array<string, mixed>|null */
    public function adminRevoke(CommerceScope $scope, string $shareId): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $row = $this->firstRow(
            'SELECT ' . self::SHARE_COLUMNS . ' FROM ext_wishlist_sharing_shares WHERE ' . $where . ' AND id = ? LIMIT 1',
            [...$params, $shareId]
        );
        if ($row === null) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        $stmt = Database::connection()->prepare(
            'UPDATE ext_wishlist_sharing_shares SET visibility = ?, token_hash = ?, revoked_at = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute(['private', null, $now, $now, ...$params, $shareId]);
            $stmt->closeCursor();
        }
        error_log('[wishlist-sharing] admin-revoke scope=' . $scope->storeId . '/' . $scope->channelId . ' share_id=' . $shareId . ' at=' . $now);
        $saved = $this->firstRow(
            'SELECT ' . self::SHARE_COLUMNS . ' FROM ext_wishlist_sharing_shares WHERE ' . $where . ' AND id = ? LIMIT 1',
            [...$params, $shareId]
        );
        if ($saved === null) {
            return null;
        }
        return $this->presentShare($saved);
    }

    // -------------------------------------------------------------- internals

    /** @return array<string, mixed>|null */
    private function findShare(CommerceScope $scope, string $customerId): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $row = $this->firstRow(
            'SELECT ' . self::SHARE_COLUMNS . ' FROM ext_wishlist_sharing_shares WHERE ' . $where . ' AND customer_id = ? LIMIT 1',
            [...$params, $customerId]
        );
        if ($row === null) {
            return null;
        }
        ExtensionScope::assertScoped($row, $scope);
        return $row;
    }

    /** @return array<string, mixed>|null */
    private function findShareByToken(CommerceScope $scope, string $token): ?array
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $row = $this->firstRow(
            'SELECT ' . self::SHARE_COLUMNS . ' FROM ext_wishlist_sharing_shares WHERE ' . $where . ' AND token_hash = ? LIMIT 1',
            [...$params, hash('sha256', $token)]
        );
        if ($row === null) {
            return null;
        }
        ExtensionScope::assertScoped($row, $scope);
        return $row;
    }

    /** @param array<string, mixed> $row */
    private function bumpViews(CommerceScope $scope, array $row): void
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_wishlist_sharing_shares SET views_count = views_count + 1, last_viewed_at = ? WHERE ' . $where . ' AND id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([date('Y-m-d H:i:s'), ...$params, $this->stringValue($row['id'] ?? '')]);
            $stmt->closeCursor();
        }
    }

    /**
     * Server-side `product_id` -> slug resolution (SPEC §5.1, RV-10 option
     * (a)). `wishlists.product_id` mixes 26-char ids (signed-in toggle)
     * with slugs (guest -> signed-in migration); the catalog read is
     * slug-only, so id-valued rows are resolved here through a read-only
     * product lookup — never a new catalog API, never raw SQL into
     * `wishlists`. Rows whose product no longer resolves keep their saved
     * id with a null slug so the client renders "no longer available"
     * (never invented, never dropped — same rule as the account page).
     *
     * @return list<array{product_id: string, slug: string|null, variant_id: string|null, added_at: string|null}>
     */
    private function resolveItems(CommerceScope $scope, string $customerId): array
    {
        $items = $this->wishlistService()->list($customerId);
        $out = [];
        foreach ($items as $item) {
            $productId = $this->stringValue($item['product_id'] ?? null);
            if ($productId === '') {
                continue;
            }
            $variantId = $this->stringValue($item['variant_id'] ?? null);
            $out[] = [
                'product_id' => $productId,
                'slug' => $this->resolveSlug($scope, $productId),
                'variant_id' => $variantId === '' ? null : $variantId,
                'added_at' => $this->stringValue($item['created_at'] ?? null) === '' ? null : $this->stringValue($item['created_at'] ?? null),
            ];
        }
        return $out;
    }

    private function resolveSlug(CommerceScope $scope, string $productId): ?string
    {
        $byId = $this->firstRow(
            'SELECT slug FROM products WHERE id = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [$productId, $scope->storeId, $scope->channelId]
        );
        if ($byId !== null) {
            $slug = $this->stringValue($byId['slug'] ?? null);
            return $slug === '' ? null : $slug;
        }
        $bySlug = $this->firstRow(
            'SELECT slug FROM products WHERE slug = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [$productId, $scope->storeId, $scope->channelId]
        );
        if ($bySlug === null) {
            return null;
        }
        $slug = $this->stringValue($bySlug['slug'] ?? null);
        return $slug === '' ? null : $slug;
    }

    private function wishlistService(): WishlistService
    {
        $resolved = Container::getInstance()->make(WishlistService::class);
        if (!$resolved instanceof WishlistService) {
            throw new \RuntimeException('Wishlist service is unavailable');
        }
        return $resolved;
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * @param array<string, mixed> $settings
     * @return string|null
     */
    private function defaultExpiresAt(array $settings): ?string
    {
        $days = $this->intValue($settings['default_expiry_days'] ?? null);
        if ($days === null || !in_array($days, self::EXPIRY_OPTIONS, true)) {
            return null;
        }
        return date('Y-m-d H:i:s', time() + ($days * 86400));
    }

    /**
     * @param array<string, mixed> $row
     * @return string
     */
    private function statusOf(array $row): string
    {
        $visibility = $this->stringValue($row['visibility'] ?? '');
        $hasToken = $this->stringValue($row['token_hash'] ?? null) !== '';
        $expiresAt = $this->stringValue($row['expires_at'] ?? null);
        if ($visibility === 'link_only' && $hasToken && $expiresAt !== '' && $expiresAt <= date('Y-m-d H:i:s')) {
            return 'expired';
        }
        if ($visibility === 'link_only' && $hasToken) {
            return 'active';
        }
        if ($visibility === 'private' && $this->stringValue($row['revoked_at'] ?? null) !== '') {
            return 'revoked';
        }
        return 'private';
    }

    /**
     * @param list<string> $customerIds
     * @return array<int|string, string> Numeric ids coerce to int keys —
     * PHP does the same on access, so lookups by string id still hit.
     */
    private function ownerLabels(array $customerIds): array
    {
        $ids = array_values(array_unique(array_filter($customerIds, static fn (string $id): bool => $id !== '' && is_numeric($id))));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $this->rows(
            'SELECT id, name, email FROM users WHERE id IN (' . $placeholders . ')',
            array_map(static fn (string $id): int => (int) $id, $ids)
        );
        /** @var array<string, string> $labels */
        $labels = [];
        foreach ($rows as $row) {
            $id = (string) (int) ($this->intValue($row['id'] ?? null) ?? 0);
            $name = $this->stringValue($row['name'] ?? null);
            $email = $this->stringValue($row['email'] ?? null);
            $labels[$id] = trim($name . ($email !== '' ? ' <' . $email . '>' : ''));
        }
        return $labels;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentShare(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'visibility' => $this->stringValue($row['visibility'] ?? null),
            'has_token' => $this->stringValue($row['token_hash'] ?? null) !== '',
            'message' => $this->stringValue($row['message'] ?? null) === '' ? null : $this->stringValue($row['message'] ?? null),
            'expires_at' => $this->stringValue($row['expires_at'] ?? null) === '' ? null : $this->stringValue($row['expires_at'] ?? null),
            'views_count' => $this->intValue($row['views_count'] ?? null) ?? 0,
            'added_count' => $this->intValue($row['added_count'] ?? null) ?? 0,
            'added_lines' => $this->intValue($row['added_lines'] ?? null) ?? 0,
            'last_viewed_at' => $this->stringValue($row['last_viewed_at'] ?? null) === '' ? null : $this->stringValue($row['last_viewed_at'] ?? null),
            'status' => $this->statusOf($row),
            'created_at' => $this->stringValue($row['created_at'] ?? null),
            'updated_at' => $this->stringValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'enabled' => $this->boolValue($row['enabled'] ?? null) ?? self::DEFAULT_ENABLED,
            'default_expiry_days' => $this->intValue($row['default_expiry_days'] ?? null),
            'message_max_length' => $this->intValue($row['message_max_length'] ?? null) ?? self::DEFAULT_MESSAGE_MAX_LENGTH,
            'created_at' => $this->stringValue($row['created_at'] ?? null),
            'updated_at' => $this->stringValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{enabled: bool, default_expiry_days: int|null, message_max_length: int}
     */
    private function normalizeSettings(array $data): array
    {
        $enabled = $this->boolValue($data['enabled'] ?? null);
        if ($enabled === null) {
            throw new \InvalidArgumentException('enabled must be a boolean');
        }
        $expiryDays = null;
        if (array_key_exists('default_expiry_days', $data) && $data['default_expiry_days'] !== null) {
            $parsed = $this->intValue($data['default_expiry_days']);
            if ($parsed === null || !in_array($parsed, self::EXPIRY_OPTIONS, true)) {
                throw new \InvalidArgumentException('default_expiry_days must be null, 7, 30 or 90');
            }
            $expiryDays = $parsed;
        }
        $maxLength = $this->intValue($data['message_max_length'] ?? null);
        if ($maxLength === null || $maxLength < 0 || $maxLength > self::MAX_MESSAGE_MAX_LENGTH) {
            throw new \InvalidArgumentException('message_max_length must be an integer between 0 and ' . self::MAX_MESSAGE_MAX_LENGTH);
        }
        return [
            'enabled' => $enabled,
            'default_expiry_days' => $expiryDays,
            'message_max_length' => $maxLength,
        ];
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params = []): ?array
    {
        return $this->rows($sql, $params)[0] ?? null;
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
