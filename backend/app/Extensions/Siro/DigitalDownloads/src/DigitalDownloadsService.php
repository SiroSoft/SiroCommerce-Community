<?php

declare(strict_types=1);

namespace App\Extensions\Siro\DigitalDownloads;

use App\Modules\Extension\Application\ExtensionScope;
use App\Repositories\OrderRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Store/channel scoped digital-download delivery.
 *
 * A merchant defines downloadable assets (an external https file URL the
 * merchant hosts, or a storage_path inside the private
 * digital-downloads storage directory) bound to a product SKU and/or
 * slug, with a per-buyer download limit and expiry. Buyers hold
 * entitlements keyed by order number + email, granted either by an
 * admin or automatically on `payment.captured` (the only proven
 * paid-order hook in core — see GiftCards; `order.paid` is not emitted
 * by core checkout). A download token is an HMAC-SHA256 signed,
 * expiring payload naming one entitlement; the download endpoint
 * re-checks signature, expiry, revocation, asset enabled state and the
 * remaining download count in the database before it streams the
 * private file or redirects to the external URL, so a leaked token
 * dies with the entitlement and the private path is never exposed.
 */
final class DigitalDownloadsService
{
    /** @var list<string> */
    public const STATES = ['active', 'revoked', 'expired', 'exhausted', 'disabled'];

    public const MAX_LIST = 100;
    public const DEFAULT_DOWNLOAD_LIMIT = 5;
    public const MAX_DOWNLOAD_LIMIT = 10000;
    public const DEFAULT_EXPIRY_DAYS = 30;
    public const MAX_EXPIRY_DAYS = 3650;
    /** Token lifetime cap when the entitlement itself never expires. */
    public const TOKEN_TTL_DAYS = 30;

    private const ASSET_COLUMNS = 'id, store_id, channel_id, name, file_url, storage_path, product_sku, product_slug, download_limit, expiry_days, enabled, created_at, updated_at';

    private const ENTITLEMENT_COLUMNS = 'e.id, e.store_id, e.channel_id, e.asset_id, e.order_id, e.order_number, e.email, e.download_limit, e.download_count, e.expires_at, e.revoked_at, e.granted_via, e.created_at, e.updated_at, a.name AS asset_name, a.enabled AS asset_enabled';

    // ------------------------------------------------------------- assets

    /** @return list<array<string, mixed>> */
    public function listAssets(CommerceScope $scope): array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT ' . self::ASSET_COLUMNS . ' FROM ext_digital_download_assets WHERE ' . $where . ' ORDER BY created_at DESC, id DESC LIMIT ' . self::MAX_LIST,
            $params
        );
        return array_map(fn (array $row): array => $this->presentAsset($row), $rows);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createAsset(CommerceScope $scope, array $data): array
    {
        $fields = $this->normalizeAsset($data, null);
        $now = date('Y-m-d H:i:s');
        $row = ExtensionScope::merge(array_merge($fields, [
            'id' => Ids::new(),
            'created_at' => $now,
            'updated_at' => $now,
        ]), $scope);
        Database::table('ext_digital_download_assets')->insert($row);
        $saved = $this->findAsset($scope, $this->stringValue($row['id'] ?? null));
        if ($saved === null) {
            throw new \RuntimeException('Downloadable asset could not be saved');
        }
        return $this->presentAsset($saved);
    }

    /**
     * Partial update: missing fields keep the current value; the merged
     * row is re-validated as a whole (exactly one file source, at least
     * one product binding).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null null when the asset is not in scope
     */
    public function updateAsset(CommerceScope $scope, string $id, array $data): ?array
    {
        $current = $this->findAsset($scope, $id);
        if ($current === null) {
            return null;
        }
        $fields = $this->normalizeAsset($data, $current);
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_digital_download_assets SET name = ?, file_url = ?, storage_path = ?, product_sku = ?, product_slug = ?, download_limit = ?, expiry_days = ?, enabled = ?, updated_at = ? WHERE ' . $where . ' AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Downloadable asset could not be saved');
        }
        $stmt->execute(array_merge([
            $fields['name'],
            $fields['file_url'],
            $fields['storage_path'],
            $fields['product_sku'],
            $fields['product_slug'],
            $fields['download_limit'],
            $fields['expiry_days'],
            $fields['enabled'],
            date('Y-m-d H:i:s'),
        ], $params, [$id]));
        $saved = $this->findAsset($scope, $id);
        return $saved === null ? null : $this->presentAsset($saved);
    }

    /** @return string 'deleted'|'not_found'|'in_use' */
    public function deleteAsset(CommerceScope $scope, string $id): string
    {
        if ($this->findAsset($scope, $id) === null) {
            return 'not_found';
        }
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $used = $this->first(
            'SELECT id FROM ext_digital_download_entitlements WHERE ' . $this->prefixScope($where, 'e') . ' AND e.asset_id = ? LIMIT 1',
            array_merge($params, [$id])
        );
        if ($used !== null) {
            return 'in_use';
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_digital_download_assets WHERE ' . $where . ' AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Downloadable asset could not be deleted');
        }
        $stmt->execute(array_merge($params, [$id]));
        return $stmt->rowCount() === 1 ? 'deleted' : 'not_found';
    }

    // ------------------------------------------------------- entitlements

    /**
     * @return list<array<string, mixed>>
     */
    public function listEntitlements(CommerceScope $scope, string $state = 'all', string $orderNumber = '', string $email = ''): array
    {
        $state = strtolower(trim($state));
        if ($state === '') {
            $state = 'all';
        }
        if ($state !== 'all' && !in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException('state must be all, ' . implode(', ', self::STATES));
        }
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $sql = 'SELECT ' . self::ENTITLEMENT_COLUMNS
            . ' FROM ext_digital_download_entitlements e'
            . ' JOIN ext_digital_download_assets a ON a.id = e.asset_id AND a.store_id = e.store_id AND a.channel_id = e.channel_id'
            . ' WHERE ' . $this->prefixScope($where, 'e');
        $bind = $params;
        $orderNumber = trim($orderNumber);
        if ($orderNumber !== '') {
            $sql .= ' AND e.order_number = ?';
            $bind[] = $orderNumber;
        }
        $email = strtolower(trim($email));
        if ($email !== '') {
            $sql .= ' AND e.email = ?';
            $bind[] = $email;
        }
        $sql .= ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . self::MAX_LIST;
        $result = [];
        foreach ($this->rows($sql, $bind) as $row) {
            $presented = $this->presentEntitlement($row);
            if ($state === 'all' || $presented['state'] === $state) {
                $result[] = $presented;
            }
        }
        return $result;
    }

    /**
     * Grant (or replay) an entitlement. Replaying the same
     * Idempotency-Key, or granting again while an active entitlement
     * for the same asset + order number + email exists, returns the
     * existing row with a fresh token instead of a duplicate.
     *
     * @param array<string, mixed> $data asset_id, order_number, email
     * @return array{entitlement: array<string, mixed>, token: string|null, download_url: string|null, replayed: bool}
     */
    public function grant(CommerceScope $scope, array $data, ?string $idempotencyKey = null, string $grantedVia = 'admin', ?string $orderId = null): array
    {
        $key = $this->cleanIdempotencyKey($idempotencyKey);
        if ($key !== null) {
            $existing = $this->findEntitlementByIdempotency($scope, $key);
            if ($existing !== null) {
                return $this->grantResult($existing, true);
            }
        }
        $assetId = $this->cleanRequired($data['asset_id'] ?? null, 'asset_id', 26);
        $orderNumber = $this->cleanRequired($data['order_number'] ?? null, 'order_number', 64);
        $email = $this->cleanEmail($data['email'] ?? null);
        $asset = $this->findAsset($scope, $assetId);
        if ($asset === null) {
            throw new \InvalidArgumentException('asset_id does not reference a downloadable asset in this store/channel');
        }
        if (!$this->boolValue($asset['enabled'] ?? null)) {
            throw new \InvalidArgumentException('asset is disabled');
        }
        $active = $this->findActiveEntitlement($scope, $assetId, $orderNumber, $email);
        if ($active !== null) {
            return $this->grantResult($active, true);
        }
        $expiryDays = $this->intValue($asset['expiry_days'] ?? null, self::DEFAULT_EXPIRY_DAYS);
        $now = time();
        $row = ExtensionScope::merge([
            'id' => Ids::new(),
            'asset_id' => $assetId,
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'email' => $email,
            'download_limit' => $this->intValue($asset['download_limit'] ?? null, self::DEFAULT_DOWNLOAD_LIMIT),
            'download_count' => 0,
            'expires_at' => $expiryDays > 0 ? date('Y-m-d H:i:s', $now + $expiryDays * 86400) : null,
            'revoked_at' => null,
            'granted_via' => $grantedVia,
            'idempotency_key' => $key,
            'created_at' => date('Y-m-d H:i:s', $now),
            'updated_at' => date('Y-m-d H:i:s', $now),
        ], $scope);
        try {
            Database::table('ext_digital_download_entitlements')->insert($row);
        } catch (\Throwable $exception) {
            $winner = ($key !== null ? $this->findEntitlementByIdempotency($scope, $key) : null)
                ?? $this->findActiveEntitlement($scope, $assetId, $orderNumber, $email);
            if ($winner !== null) {
                return $this->grantResult($winner, true);
            }
            throw new \RuntimeException('Entitlement could not be saved', 0, $exception);
        }
        $saved = $this->findEntitlement($scope, $this->stringValue($row['id'] ?? null));
        if ($saved === null) {
            throw new \RuntimeException('Entitlement could not be saved');
        }
        return $this->grantResult($saved, false);
    }

    /** @return array<string, mixed>|null */
    public function revoke(CommerceScope $scope, string $id): ?array
    {
        $row = $this->findEntitlement($scope, $id);
        if ($row === null) {
            return null;
        }
        if ($this->nonEmptyString($row['revoked_at'] ?? null) !== null) {
            return $this->presentEntitlement($row);
        }
        $now = date('Y-m-d H:i:s');
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_digital_download_entitlements SET revoked_at = ?, updated_at = ? WHERE ' . $where . ' AND id = ? AND revoked_at IS NULL'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Entitlement could not be revoked');
        }
        $stmt->execute(array_merge([$now, $now], $params, [$id]));
        $updated = $this->findEntitlement($scope, $id);
        return $updated === null ? null : $this->presentEntitlement($updated);
    }

    /**
     * Customer lookup by order number + email. A mismatch returns an
     * empty list (no oracle for which half was wrong). Active rows
     * carry a freshly minted signed download URL; the file source
     * (external URL / storage path) is never included.
     *
     * @return list<array<string, mixed>>
     */
    public function lookup(CommerceScope $scope, string $orderNumber, string $email): array
    {
        $orderNumber = $this->cleanRequired($orderNumber, 'order_number', 64);
        $email = $this->cleanEmail($email);
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT ' . self::ENTITLEMENT_COLUMNS
            . ' FROM ext_digital_download_entitlements e'
            . ' JOIN ext_digital_download_assets a ON a.id = e.asset_id AND a.store_id = e.store_id AND a.channel_id = e.channel_id'
            . ' WHERE ' . $this->prefixScope($where, 'e') . ' AND e.order_number = ? AND e.email = ?'
            . ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . self::MAX_LIST,
            array_merge($params, [$orderNumber, $email])
        );
        $result = [];
        foreach ($rows as $row) {
            $presented = $this->presentEntitlement($row);
            $presented['download_url'] = null;
            $presented['token_expires_at'] = null;
            if ($presented['state'] === 'active') {
                $token = $this->mintToken($row);
                $presented['download_url'] = $this->downloadUrl($token['token']);
                $presented['token_expires_at'] = date('Y-m-d H:i:s', $token['exp']);
            }
            $result[] = $presented;
        }
        return $result;
    }

    // ------------------------------------------------------------ download

    /**
     * Verify a signed token and claim one download. The count claim is
     * a single conditional UPDATE, so concurrent requests cannot pass
     * the limit. The file source is resolved (and, for private files,
     * checked to exist inside the storage directory) BEFORE the claim,
     * so a missing file never consumes a download.
     *
     * @return array{reason: string, file_path: string|null, filename: string|null, redirect_url: string|null}
     */
    public function download(string $token): array
    {
        $fail = static fn (string $reason): array => ['reason' => $reason, 'file_path' => null, 'filename' => null, 'redirect_url' => null];
        $payload = $this->verifyToken(trim($token));
        if ($payload === null) {
            return $fail('not_found');
        }
        if ($payload['exp'] <= time()) {
            return $fail('expired');
        }
        $scope = new CommerceScope($payload['store_id'], $payload['channel_id'], 'en', 'USD');
        $row = $this->findEntitlement($scope, $payload['entitlement_id']);
        if ($row === null) {
            return $fail('not_found');
        }
        $state = $this->presentEntitlement($row)['state'];
        if ($state !== 'active') {
            return $fail(is_string($state) ? $state : 'unavailable');
        }
        $asset = $this->findAsset($scope, $this->stringValue($row['asset_id'] ?? null));
        if ($asset === null) {
            return $fail('unavailable');
        }
        $fileUrl = $this->nonEmptyString($asset['file_url'] ?? null);
        $storagePath = $this->nonEmptyString($asset['storage_path'] ?? null);
        $filePath = null;
        $filename = null;
        if ($storagePath !== null) {
            $filePath = $this->resolveStorageFile($storagePath);
            if ($filePath === null) {
                return $fail('unavailable');
            }
            $filename = basename($storagePath);
        } elseif ($fileUrl === null) {
            return $fail('unavailable');
        }
        $now = date('Y-m-d H:i:s');
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_digital_download_entitlements SET download_count = download_count + 1, updated_at = ?'
            . ' WHERE ' . $where . ' AND id = ? AND revoked_at IS NULL'
            . ' AND (expires_at IS NULL OR expires_at > ?)'
            . ' AND (download_limit = 0 OR download_count < download_limit)'
        );
        if (!$stmt instanceof \PDOStatement) {
            return $fail('unavailable');
        }
        $stmt->execute(array_merge([$now], $params, [$payload['entitlement_id'], $now]));
        if ($stmt->rowCount() !== 1) {
            $fresh = $this->findEntitlement($scope, $payload['entitlement_id']);
            $freshState = $fresh === null ? 'not_found' : $this->presentEntitlement($fresh)['state'];
            return $fail(is_string($freshState) && $freshState !== 'active' ? $freshState : 'exhausted');
        }
        return [
            'reason' => 'ok',
            'file_path' => $filePath,
            'filename' => $filename,
            'redirect_url' => $storagePath === null ? $fileUrl : null,
        ];
    }

    // --------------------------------------------------- payment.captured

    /** `payment.captured` listener. Never throws into checkout. */
    public function onPaymentCaptured(mixed $payload): void
    {
        try {
            if (!is_array($payload)) {
                return;
            }
            $orderId = $this->nonEmptyString($payload['order_id'] ?? null);
            if ($orderId === null) {
                return;
            }
            $this->grantForPaidOrder($orderId);
        } catch (\Throwable $exception) {
            error_log('[digital-downloads] payment.captured grant failed: ' . $exception->getMessage());
        }
    }

    /**
     * Auto-grant entitlements for every enabled asset bound to a SKU or
     * slug on a fully captured order. Partial captures grant nothing;
     * the next capture re-evaluates. Idempotent per asset + order +
     * email via grant().
     *
     * @return list<array<string, mixed>> presented entitlements
     */
    public function grantForPaidOrder(string $orderId): array
    {
        $order = $this->first(
            'SELECT id, number, customer_id, guest_email, store_id, channel_id FROM orders WHERE id = ? LIMIT 1',
            [$orderId]
        );
        if ($order === null) {
            return [];
        }
        $payments = (new OrderRepository())->payments($orderId);
        if ($payments === []) {
            return [];
        }
        foreach ($payments as $payment) {
            $state = $this->nonEmptyString($payment['state'] ?? null);
            if (!in_array($state, ['captured', 'settled'], true)) {
                return [];
            }
        }
        $email = $this->orderEmail($order);
        $orderNumber = $this->nonEmptyString($order['number'] ?? null);
        if ($email === null || $orderNumber === null) {
            return [];
        }
        $scope = new CommerceScope(
            $this->nonEmptyString($order['store_id'] ?? null) ?? CommerceScope::DEFAULT_STORE_ID,
            $this->nonEmptyString($order['channel_id'] ?? null) ?? CommerceScope::DEFAULT_CHANNEL_ID,
            'en',
            'USD'
        );
        $skus = [];
        $slugs = [];
        foreach ($this->rows(
            'SELECT ol.sku AS sku, p.slug AS slug FROM order_lines ol'
            . ' LEFT JOIN product_variants pv ON pv.id = ol.variant_id'
            . ' LEFT JOIN products p ON p.id = pv.product_id'
            . ' WHERE ol.order_id = ?',
            [$orderId]
        ) as $line) {
            $sku = $this->nonEmptyString($line['sku'] ?? null);
            if ($sku !== null) {
                $skus[] = $sku;
            }
            $slug = $this->nonEmptyString($line['slug'] ?? null);
            if ($slug !== null) {
                $slugs[] = $slug;
            }
        }
        if ($skus === [] && $slugs === []) {
            return [];
        }
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $assets = $this->rows(
            'SELECT ' . self::ASSET_COLUMNS . ' FROM ext_digital_download_assets WHERE ' . $where . ' AND enabled = 1 ORDER BY created_at ASC, id ASC',
            $params
        );
        $granted = [];
        foreach ($assets as $asset) {
            $assetSku = $this->nonEmptyString($asset['product_sku'] ?? null);
            $assetSlug = $this->nonEmptyString($asset['product_slug'] ?? null);
            $matches = ($assetSku !== null && in_array($assetSku, $skus, true))
                || ($assetSlug !== null && in_array($assetSlug, $slugs, true));
            if (!$matches) {
                continue;
            }
            $result = $this->grant($scope, [
                'asset_id' => $this->stringValue($asset['id'] ?? null),
                'order_number' => $orderNumber,
                'email' => $email,
            ], 'payment-captured:' . $orderId . ':' . $this->stringValue($asset['id'] ?? null), 'payment_captured', $orderId);
            $granted[] = $result['entitlement'];
        }
        return $granted;
    }

    // ------------------------------------------------------------- overview

    /** @return array{stats: list<array{label: string, value: string}>, table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}} */
    public function overview(CommerceScope $scope): array
    {
        $assets = $this->listAssets($scope);
        $entitlements = $this->listEntitlements($scope);
        $active = 0;
        $downloads = 0;
        foreach ($entitlements as $entitlement) {
            if (($entitlement['state'] ?? null) === 'active') {
                $active++;
            }
            $downloads += $this->intValue($entitlement['download_count'] ?? null, 0);
        }
        $columns = [
            ['key' => 'asset_name', 'label' => 'Asset'],
            ['key' => 'order_number', 'label' => 'Order'],
            ['key' => 'email', 'label' => 'Email'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'downloads', 'label' => 'Downloads'],
            ['key' => 'expires_at', 'label' => 'Expires'],
            ['key' => 'created_at', 'label' => 'Granted'],
        ];
        $rows = [];
        foreach (array_slice($entitlements, 0, 20) as $entitlement) {
            $limit = $this->intValue($entitlement['download_limit'] ?? null, 0);
            $rows[] = [
                'asset_name' => $this->stringValue($entitlement['asset_name'] ?? null),
                'order_number' => $this->stringValue($entitlement['order_number'] ?? null),
                'email' => $this->stringValue($entitlement['email'] ?? null),
                'state' => $this->stringValue($entitlement['state'] ?? null),
                'downloads' => $this->intValue($entitlement['download_count'] ?? null, 0) . ' / ' . ($limit === 0 ? '∞' : (string) $limit),
                'expires_at' => $this->stringValue($entitlement['expires_at'] ?? null),
                'created_at' => $this->stringValue($entitlement['created_at'] ?? null),
            ];
        }
        return [
            'stats' => [
                ['label' => 'Assets', 'value' => (string) count($assets)],
                ['label' => 'Entitlements', 'value' => (string) count($entitlements)],
                ['label' => 'Active', 'value' => (string) $active],
                ['label' => 'Downloads', 'value' => (string) $downloads],
            ],
            'table' => ['columns' => $columns, 'rows' => $rows],
        ];
    }

    // -------------------------------------------------------------- tokens

    /**
     * @param array<string, mixed> $entitlement joined entitlement row
     * @return array{token: string, exp: int}
     */
    private function mintToken(array $entitlement): array
    {
        $expiresAt = $this->timestamp($entitlement['expires_at'] ?? null);
        $exp = $expiresAt ?? (time() + self::TOKEN_TTL_DAYS * 86400);
        $payload = json_encode([
            'v' => 1,
            'eid' => $this->stringValue($entitlement['id'] ?? null),
            'store_id' => $this->stringValue($entitlement['store_id'] ?? null),
            'channel_id' => $this->stringValue($entitlement['channel_id'] ?? null),
            'exp' => $exp,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $body = $this->base64UrlEncode($payload);
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $body, $this->secret(), true));
        return ['token' => $body . '.' . $signature, 'exp' => $exp];
    }

    /** @return array{entitlement_id: string, store_id: string, channel_id: string, exp: int}|null */
    private function verifyToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$body, $signature] = $parts;
        $expected = $this->base64UrlEncode(hash_hmac('sha256', $body, $this->secret(), true));
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        $json = base64_decode(strtr($body, '-_', '+/'), true);
        if (!is_string($json)) {
            return null;
        }
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($payload)) {
            return null;
        }
        $entitlementId = $this->nonEmptyString($payload['eid'] ?? null);
        $storeId = $this->nonEmptyString($payload['store_id'] ?? null);
        $channelId = $this->nonEmptyString($payload['channel_id'] ?? null);
        $exp = $payload['exp'] ?? null;
        if ($entitlementId === null || $storeId === null || $channelId === null || !is_int($exp)) {
            return null;
        }
        return ['entitlement_id' => $entitlementId, 'store_id' => $storeId, 'channel_id' => $channelId, 'exp' => $exp];
    }

    /**
     * Signing secret from the environment: a dedicated
     * DIGITAL_DOWNLOADS_SECRET when set, else the existing JWT_SECRET.
     * Never a hard-coded fallback — without a secret, token minting and
     * verification fail closed.
     */
    private function secret(): string
    {
        $secret = trim((string) (Env::get('DIGITAL_DOWNLOADS_SECRET', '') ?? ''));
        if ($secret === '') {
            $secret = trim((string) (Env::get('JWT_SECRET', '') ?? ''));
        }
        if (strlen($secret) < 16) {
            throw new \RuntimeException('Digital downloads signing secret is not configured (set DIGITAL_DOWNLOADS_SECRET or JWT_SECRET)');
        }
        return $secret;
    }

    private function downloadUrl(string $token): string
    {
        $path = '/api/ext/siro/digital-downloads/download/' . $token;
        $base = trim((string) (Env::get('APP_URL', '') ?? ''));
        if ($base !== '' && filter_var($base, FILTER_VALIDATE_URL) !== false) {
            return rtrim($base, '/') . $path;
        }
        return $path;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    // ------------------------------------------------------------- storage

    /**
     * Resolve a merchant storage_path inside the private storage
     * directory (DIGITAL_DOWNLOADS_STORAGE_DIR, default
     * backend/storage/app/digital-downloads). Returns null when the
     * file is missing or escapes the directory.
     */
    private function resolveStorageFile(string $storagePath): ?string
    {
        $dir = trim((string) (Env::get('DIGITAL_DOWNLOADS_STORAGE_DIR', '') ?? ''));
        if ($dir === '') {
            $base = defined('BASE_PATH') && is_string(BASE_PATH) ? BASE_PATH : dirname(__DIR__, 5);
            $dir = $base . '/storage/app/digital-downloads';
        }
        $realDir = realpath($dir);
        if ($realDir === false) {
            return null;
        }
        $realFile = realpath($realDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storagePath));
        if ($realFile === false || !is_file($realFile) || !is_readable($realFile)) {
            return null;
        }
        if (!str_starts_with($realFile, rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $realFile;
    }

    // ----------------------------------------------------------- normalize

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current existing row on update
     * @return array{name: string, file_url: string|null, storage_path: string|null, product_sku: string|null, product_slug: string|null, download_limit: int, expiry_days: int, enabled: int}
     */
    private function normalizeAsset(array $data, ?array $current): array
    {
        $pick = static function (string $key) use ($data, $current): mixed {
            if (array_key_exists($key, $data)) {
                return $data[$key];
            }
            return $current[$key] ?? null;
        };
        $name = $this->cleanRequired($pick('name'), 'name', 191);
        $fileUrl = $this->cleanOptional($pick('file_url'), 'file_url', 1024);
        $storagePath = $this->cleanOptional($pick('storage_path'), 'storage_path', 1024);
        if (($fileUrl === null) === ($storagePath === null)) {
            throw new \InvalidArgumentException('exactly one of file_url or storage_path is required');
        }
        if ($fileUrl !== null) {
            $this->validateFileUrl($fileUrl);
        }
        if ($storagePath !== null) {
            $this->validateStoragePath($storagePath);
        }
        $sku = $this->cleanOptional($pick('product_sku'), 'product_sku', 64);
        $slug = $this->cleanOptional($pick('product_slug'), 'product_slug', 191);
        if ($sku === null && $slug === null) {
            throw new \InvalidArgumentException('product_sku or product_slug is required');
        }
        if ($slug !== null && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            throw new \InvalidArgumentException('product_slug must be a lowercase slug');
        }
        return [
            'name' => $name,
            'file_url' => $fileUrl,
            'storage_path' => $storagePath,
            'product_sku' => $sku,
            'product_slug' => $slug,
            'download_limit' => $this->cleanInt($pick('download_limit'), 'download_limit', self::DEFAULT_DOWNLOAD_LIMIT, 0, self::MAX_DOWNLOAD_LIMIT),
            'expiry_days' => $this->cleanInt($pick('expiry_days'), 'expiry_days', self::DEFAULT_EXPIRY_DAYS, 0, self::MAX_EXPIRY_DAYS),
            'enabled' => $this->cleanEnabled($pick('enabled')),
        ];
    }

    private function validateFileUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)
            || strtolower($this->stringValue($parts['scheme'] ?? null)) !== 'https'
            || $this->nonEmptyString($parts['host'] ?? null) === null
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('file_url must be an https URL without embedded credentials');
        }
    }

    private function validateStoragePath(string $path): void
    {
        if (str_starts_with($path, '/')
            || str_contains($path, '\\')
            || preg_match('/(^|\/)\.\.(\/|$)/', $path) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new \InvalidArgumentException('storage_path must be a relative path inside the digital-downloads storage directory');
        }
    }

    private function cleanRequired(mixed $value, string $field, int $max): string
    {
        $clean = $this->cleanOptional($value, $field, $max);
        if ($clean === null) {
            throw new \InvalidArgumentException($field . ' is required');
        }
        return $clean;
    }

    private function cleanOptional(mixed $value, string $field, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException($field . ' is too long');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException($field . ' contains control characters');
        }
        return $value;
    }

    private function cleanEmail(mixed $value): string
    {
        $email = strtolower($this->cleanRequired($value, 'email', 254));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('email must be a valid email address');
        }
        return $email;
    }

    private function cleanInt(mixed $value, string $field, int $default, int $min, int $max): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($field . ' must be an integer between ' . $min . ' and ' . $max);
        }
        return $value;
    }

    private function cleanEnabled(mixed $value): int
    {
        if ($value === null) {
            return 1;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true'], true)) {
                return 1;
            }
            if (in_array($normalized, ['0', 'false'], true)) {
                return 0;
            }
        }
        throw new \InvalidArgumentException('enabled must be a boolean (true/false)');
    }

    private function cleanIdempotencyKey(?string $key): ?string
    {
        $key = $key !== null ? trim($key) : '';
        if ($key === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $key) !== 1) {
            throw new \InvalidArgumentException('Idempotency-Key is invalid');
        }
        return $key;
    }

    // -------------------------------------------------------------- present

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentAsset(array $row): array
    {
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'name' => $this->stringValue($row['name'] ?? null),
            'file_url' => $this->nullableValue($row['file_url'] ?? null),
            'storage_path' => $this->nullableValue($row['storage_path'] ?? null),
            'product_sku' => $this->nullableValue($row['product_sku'] ?? null),
            'product_slug' => $this->nullableValue($row['product_slug'] ?? null),
            'download_limit' => $this->intValue($row['download_limit'] ?? null, self::DEFAULT_DOWNLOAD_LIMIT),
            'expiry_days' => $this->intValue($row['expiry_days'] ?? null, self::DEFAULT_EXPIRY_DAYS),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'created_at' => $this->nullableValue($row['created_at'] ?? null),
            'updated_at' => $this->nullableValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row joined entitlement row
     * @return array<string, mixed>
     */
    private function presentEntitlement(array $row): array
    {
        $limit = $this->intValue($row['download_limit'] ?? null, self::DEFAULT_DOWNLOAD_LIMIT);
        $count = $this->intValue($row['download_count'] ?? null, 0);
        $expiresAt = $this->nullableValue($row['expires_at'] ?? null);
        $revokedAt = $this->nullableValue($row['revoked_at'] ?? null);
        $assetEnabled = $this->boolValue($row['asset_enabled'] ?? true);
        if ($revokedAt !== null) {
            $state = 'revoked';
        } elseif ($expiresAt !== null && ($this->timestamp($expiresAt) ?? PHP_INT_MAX) <= time()) {
            $state = 'expired';
        } elseif ($limit > 0 && $count >= $limit) {
            $state = 'exhausted';
        } elseif (!$assetEnabled) {
            $state = 'disabled';
        } else {
            $state = 'active';
        }
        return [
            'id' => $this->stringValue($row['id'] ?? null),
            'store_id' => $this->stringValue($row['store_id'] ?? null),
            'channel_id' => $this->stringValue($row['channel_id'] ?? null),
            'asset_id' => $this->stringValue($row['asset_id'] ?? null),
            'asset_name' => $this->stringValue($row['asset_name'] ?? null),
            'asset_enabled' => $assetEnabled,
            'order_id' => $this->nullableValue($row['order_id'] ?? null),
            'order_number' => $this->stringValue($row['order_number'] ?? null),
            'email' => $this->stringValue($row['email'] ?? null),
            'state' => $state,
            'download_limit' => $limit,
            'download_count' => $count,
            'downloads_remaining' => $limit === 0 ? null : max(0, $limit - $count),
            'expires_at' => $expiresAt,
            'revoked_at' => $revokedAt,
            'granted_via' => $this->stringValue($row['granted_via'] ?? null),
            'created_at' => $this->nullableValue($row['created_at'] ?? null),
            'updated_at' => $this->nullableValue($row['updated_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row joined entitlement row
     * @return array{entitlement: array<string, mixed>, token: string|null, download_url: string|null, replayed: bool}
     */
    private function grantResult(array $row, bool $replayed): array
    {
        $presented = $this->presentEntitlement($row);
        $token = null;
        $downloadUrl = null;
        if ($presented['state'] === 'active') {
            $minted = $this->mintToken($row);
            $token = $minted['token'];
            $downloadUrl = $this->downloadUrl($token);
        }
        return [
            'entitlement' => $presented,
            'token' => $token,
            'download_url' => $downloadUrl,
            'replayed' => $replayed,
        ];
    }

    // ---------------------------------------------------------------- find

    /** @return array<string, mixed>|null */
    private function findAsset(CommerceScope $scope, string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        return $this->first(
            'SELECT ' . self::ASSET_COLUMNS . ' FROM ext_digital_download_assets WHERE ' . $where . ' AND id = ? LIMIT 1',
            array_merge($params, [$id])
        );
    }

    /** @return array<string, mixed>|null joined entitlement row */
    private function findEntitlement(CommerceScope $scope, string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        return $this->first(
            'SELECT ' . self::ENTITLEMENT_COLUMNS
            . ' FROM ext_digital_download_entitlements e'
            . ' JOIN ext_digital_download_assets a ON a.id = e.asset_id AND a.store_id = e.store_id AND a.channel_id = e.channel_id'
            . ' WHERE ' . $this->prefixScope($where, 'e') . ' AND e.id = ? LIMIT 1',
            array_merge($params, [$id])
        );
    }

    /** @return array<string, mixed>|null joined entitlement row */
    private function findEntitlementByIdempotency(CommerceScope $scope, string $key): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        return $this->first(
            'SELECT ' . self::ENTITLEMENT_COLUMNS
            . ' FROM ext_digital_download_entitlements e'
            . ' JOIN ext_digital_download_assets a ON a.id = e.asset_id AND a.store_id = e.store_id AND a.channel_id = e.channel_id'
            . ' WHERE ' . $this->prefixScope($where, 'e') . ' AND e.idempotency_key = ? LIMIT 1',
            array_merge($params, [$key])
        );
    }

    /** @return array<string, mixed>|null joined entitlement row still usable */
    private function findActiveEntitlement(CommerceScope $scope, string $assetId, string $orderNumber, string $email): ?array
    {
        [$where, $params] = ExtensionScope::where(ExtensionScope::fromScope($scope));
        $rows = $this->rows(
            'SELECT ' . self::ENTITLEMENT_COLUMNS
            . ' FROM ext_digital_download_entitlements e'
            . ' JOIN ext_digital_download_assets a ON a.id = e.asset_id AND a.store_id = e.store_id AND a.channel_id = e.channel_id'
            . ' WHERE ' . $this->prefixScope($where, 'e')
            . ' AND e.asset_id = ? AND e.order_number = ? AND e.email = ? AND e.revoked_at IS NULL'
            . ' ORDER BY e.created_at DESC, e.id DESC',
            array_merge($params, [$assetId, $orderNumber, $email])
        );
        foreach ($rows as $row) {
            if ($this->presentEntitlement($row)['state'] === 'active') {
                return $row;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $order */
    private function orderEmail(array $order): ?string
    {
        $guest = $this->nonEmptyString($order['guest_email'] ?? null);
        if ($guest !== null && filter_var($guest, FILTER_VALIDATE_EMAIL) !== false) {
            return strtolower($guest);
        }
        $customerId = $this->nonEmptyString($order['customer_id'] ?? null);
        if ($customerId === null) {
            return null;
        }
        $customer = $this->first('SELECT email FROM customers WHERE id = ? LIMIT 1', [$customerId]);
        $email = $customer === null ? null : $this->nonEmptyString($customer['email'] ?? null);
        return $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? strtolower($email) : null;
    }

    /** Rewrite `store_id = ? AND channel_id = ?` for a table alias. */
    private function prefixScope(string $where, string $alias): string
    {
        return str_replace(['store_id', 'channel_id'], [$alias . '.store_id', $alias . '.channel_id'], $where);
    }

    // -------------------------------------------------------------- scalar

    private function nonEmptyString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }

    private function nullableValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function intValue(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return $default;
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

    private function timestamp(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime(trim($value));
        return $timestamp === false ? null : $timestamp;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
            $result[] = $clean;
        }
        return $result;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function first(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }
}
