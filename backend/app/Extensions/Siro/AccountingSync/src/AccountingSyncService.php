<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AccountingSync;

use App\Modules\Shared\Domain\Currency;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;

/**
 * Accounting sync (QuickBooks Online / Xero) scoped by store/channel.
 *
 * Mirrors customers, paid order invoices and refund credit notes into the
 * merchant's accounting system. Every mirrored entity gets one record row
 * keyed by (scope, provider, entity_type, entity_id) with a deterministic
 * idempotency key, so re-running a sync never creates a duplicate at the
 * provider: an already-synced record returns as-is with no provider call,
 * a failed record can be retried and increments its attempt counter.
 * Each attempt also appends to the sync log for the admin panel.
 *
 * OAuth credentials (client id/secret, access/refresh tokens) are stored
 * encrypted (SecretBox, APP_KEY/JWT_SECRET) and returned masked.
 *
 * Modes: `sandbox` uses a deterministic fake transport (no network, stable
 * external ids, provider-shaped JSON) so the whole flow is testable
 * without an account. `live` speaks the documented provider HTTP contract
 * but is NOT live-verified: it needs a merchant QuickBooks/Xero account
 * plus an OAuth app per provider before production use (see README).
 */
final class AccountingSyncService
{
    public const PROVIDER_QUICKBOOKS = 'quickbooks';
    public const PROVIDER_XERO = 'xero';
    public const ENTITY_CUSTOMER = 'customer';
    public const ENTITY_INVOICE = 'invoice';
    public const ENTITY_CREDIT_NOTE = 'credit_note';
    public const MAX_SYNC_BATCH = 200;

    /** Order states whose invoices belong in accounting. */
    private const SYNCABLE_ORDER_STATES = [
        'paid', 'processing', 'ready_to_ship', 'shipped', 'ready_for_pickup',
        'picked_up', 'delivered', 'partially_refunded', 'refunded',
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, provider, mode, qb_realm_id, '
        . 'qb_client_id_enc, qb_client_secret_enc, qb_access_token_enc, qb_refresh_token_enc, '
        . 'xero_tenant_id, xero_client_id_enc, xero_client_secret_enc, xero_access_token_enc, '
        . 'xero_refresh_token_enc, income_account_ref, sync_customers, sync_orders, sync_refunds, '
        . 'created_at, updated_at';

    private const RECORD_COLUMNS = 'id, store_id, channel_id, provider, entity_type, entity_id, '
        . 'external_id, status, attempts, idempotency_key, last_error, last_synced_at, created_at, updated_at';

    /** Secret settings fields: input name => storage column. */
    private const SECRET_FIELDS = [
        'qb_client_id' => 'qb_client_id_enc',
        'qb_client_secret' => 'qb_client_secret_enc',
        'qb_access_token' => 'qb_access_token_enc',
        'qb_refresh_token' => 'qb_refresh_token_enc',
        'xero_client_id' => 'xero_client_id_enc',
        'xero_client_secret' => 'xero_client_secret_enc',
        'xero_access_token' => 'xero_access_token_enc',
        'xero_refresh_token' => 'xero_refresh_token_enc',
    ];

    /** @var \Closure(string, string, array<string, string>, ?string): HttpResponse|null */
    private readonly ?\Closure $transport;

    /** @param \Closure(string, string, array<string, string>, ?string): HttpResponse|null $transport */
    public function __construct(?\Closure $transport = null)
    {
        $this->transport = $transport;
        class_exists(\Siro\Core\Http::class);
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * Idempotent upsert; missing fields and masked secret placeholders keep
     * current values, empty string clears a secret/field explicitly.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, false),
            'provider' => $this->enumField($data, 'provider', $current, [self::PROVIDER_QUICKBOOKS, self::PROVIDER_XERO], self::PROVIDER_QUICKBOOKS),
            'mode' => $this->enumField($data, 'mode', $current, ['sandbox', 'live'], 'sandbox'),
            'qb_realm_id' => $this->textField($data, 'qb_realm_id', $current, '/^[A-Za-z0-9_-]{1,64}$/', 'qb_realm_id must be 1-64 letters, digits, dashes or underscores'),
            'xero_tenant_id' => $this->textField($data, 'xero_tenant_id', $current, '/^[A-Za-z0-9_-]{1,64}$/', 'xero_tenant_id must be 1-64 letters, digits, dashes or underscores'),
            'income_account_ref' => $this->textField($data, 'income_account_ref', $current, '/^[A-Za-z0-9_.-]{1,64}$/', 'income_account_ref must be 1-64 letters, digits, dashes, dots or underscores'),
            'sync_customers' => $this->boolField($data, 'sync_customers', $current, true),
            'sync_orders' => $this->boolField($data, 'sync_orders', $current, true),
            'sync_refunds' => $this->boolField($data, 'sync_refunds', $current, true),
        ];
        foreach (self::SECRET_FIELDS as $field => $column) {
            $values[$column] = $this->keyField($data, $field, $current, $column);
        }

        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $this->updateSettings($scope, $values, $now);
        } else {
            try {
                Database::table('ext_accounting_sync')->insert($this->settingsRow($values) + [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Accounting sync settings could not be saved', 0, $exception);
                }
                $this->updateSettings($scope, $values, $now);
            }
        }

        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Accounting sync settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $row = $this->findSettings($scope);
        $counts = [];
        foreach ([self::ENTITY_CUSTOMER, self::ENTITY_INVOICE, self::ENTITY_CREDIT_NOTE] as $type) {
            $counts[$type] = ['synced' => 0, 'failed' => 0, 'pending' => 0];
        }
        $stmt = Database::connection()->prepare(
            'SELECT entity_type, status, COUNT(*) AS total FROM ext_accounting_sync_records '
            . 'WHERE store_id = ? AND channel_id = ? GROUP BY entity_type, status'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $countRow) {
                if (!is_array($countRow)) {
                    continue;
                }
                $clean = $this->cleanRow($countRow);
                $type = Arr::str($clean, 'entity_type');
                $state = Arr::str($clean, 'status');
                if (isset($counts[$type][$state])) {
                    $counts[$type][$state] = Arr::int($clean, 'total');
                }
            }
        }
        $lastSyncedAt = null;
        $lastStmt = Database::connection()->prepare(
            'SELECT MAX(last_synced_at) FROM ext_accounting_sync_records WHERE store_id = ? AND channel_id = ?'
        );
        if ($lastStmt instanceof \PDOStatement) {
            $lastStmt->execute([$scope->storeId, $scope->channelId]);
            $value = $lastStmt->fetchColumn();
            $lastSyncedAt = is_string($value) && $value !== '' ? $value : null;
        }
        return [
            'enabled' => $settings['enabled'],
            'provider' => $settings['provider'],
            'mode' => $settings['mode'],
            'configured' => $row !== null && $this->isConfigured($row),
            'records' => $counts,
            'last_synced_at' => $lastSyncedAt,
        ];
    }

    /**
     * Recent sync records for the admin panel, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function records(CommerceScope $scope, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::RECORD_COLUMNS . ' FROM ext_accounting_sync_records '
            . 'WHERE store_id = ? AND channel_id = ? ORDER BY updated_at DESC, id DESC LIMIT ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $limit]);
        $records = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $records[] = $this->presentRecord($this->cleanRow($row));
            }
        }
        return $records;
    }

    /**
     * Recent sync log entries for the admin panel, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function log(CommerceScope $scope, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT id, provider, entity_type, entity_id, action, status, message, created_at '
            . 'FROM ext_accounting_sync_log WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $limit]);
        $entries = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = $this->cleanRow($row);
            $entries[] = [
                'id' => Arr::str($clean, 'id'),
                'provider' => Arr::str($clean, 'provider'),
                'entity_type' => Arr::str($clean, 'entity_type'),
                'entity_id' => Arr::str($clean, 'entity_id'),
                'action' => Arr::str($clean, 'action'),
                'status' => Arr::str($clean, 'status'),
                'message' => Arr::str($clean, 'message'),
                'created_at' => is_string($clean['created_at'] ?? null) ? $clean['created_at'] : null,
            ];
        }
        return $entries;
    }

    // -- single-entity sync ----------------------------------------------------

    /** @return array<string, mixed> */
    public function syncCustomer(CommerceScope $scope, string $customerId, bool $force = false): array
    {
        $settings = $this->requireConfigured($scope);
        $customer = $this->findCustomer($customerId);
        if ($customer === null) {
            throw new \InvalidArgumentException('Customer not found');
        }
        $this->assertScope($scope, $customer, 'Customer');
        return $this->pushCustomer($scope, $settings, $customerId, Arr::str($customer, 'name'), Arr::str($customer, 'email'), $force);
    }

    /** @return array<string, mixed> */
    public function syncOrder(CommerceScope $scope, string $orderId, bool $force = false): array
    {
        $settings = $this->requireConfigured($scope);
        $order = $this->findOrder($orderId);
        if ($order === null) {
            throw new \InvalidArgumentException('Order not found');
        }
        $this->assertScope($scope, $order, 'Order');
        if (!in_array(Arr::str($order, 'state'), self::SYNCABLE_ORDER_STATES, true)) {
            throw new \InvalidArgumentException('Order state is not syncable: ' . Arr::str($order, 'state'));
        }
        $provider = Arr::str($settings, 'provider');
        $existing = $this->findRecord($scope, $provider, self::ENTITY_INVOICE, $orderId);
        if ($existing !== null && Arr::str($existing, 'status') === 'synced' && !$force) {
            return $this->presentRecord($existing) + ['already_synced' => true];
        }
        $customerExternalId = $this->ensureOrderCustomer($scope, $settings, $order);
        $lines = $this->orderLines($orderId);
        $payload = $provider === self::PROVIDER_XERO
            ? $this->xeroInvoicePayload($order, $lines, $customerExternalId, Arr::str($settings, 'income_account_ref'))
            : $this->quickbooksInvoicePayload($order, $lines, $customerExternalId, Arr::str($settings, 'income_account_ref'));
        return $this->pushEntity($scope, $settings, self::ENTITY_INVOICE, $orderId, $payload, $force);
    }

    /** @return array<string, mixed> */
    public function syncCreditNote(CommerceScope $scope, string $creditMemoId, bool $force = false): array
    {
        $settings = $this->requireConfigured($scope);
        $memo = $this->findCreditMemo($creditMemoId);
        if ($memo === null) {
            throw new \InvalidArgumentException('Credit memo not found');
        }
        $order = $this->findOrder(Arr::str($memo, 'order_id'));
        if ($order === null) {
            throw new \InvalidArgumentException('Credit memo order not found');
        }
        $this->assertScope($scope, $order, 'Order');
        $provider = Arr::str($settings, 'provider');
        $existing = $this->findRecord($scope, $provider, self::ENTITY_CREDIT_NOTE, $creditMemoId);
        if ($existing !== null && Arr::str($existing, 'status') === 'synced' && !$force) {
            return $this->presentRecord($existing) + ['already_synced' => true];
        }
        $customerExternalId = $this->ensureOrderCustomer($scope, $settings, $order);
        $payload = $provider === self::PROVIDER_XERO
            ? $this->xeroCreditNotePayload($memo, $customerExternalId, Arr::str($settings, 'income_account_ref'))
            : $this->quickbooksCreditMemoPayload($memo, $customerExternalId, Arr::str($settings, 'income_account_ref'));
        return $this->pushEntity($scope, $settings, self::ENTITY_CREDIT_NOTE, $creditMemoId, $payload, $force);
    }

    /**
     * Batch-sync everything syncable in scope (customers, paid orders,
     * issued credit memos) honouring the per-entity toggles. Already
     * synced records are skipped without a provider call.
     *
     * @return array{customers: array{synced: int, skipped: int, failed: int}, invoices: array{synced: int, skipped: int, failed: int}, credit_notes: array{synced: int, skipped: int, failed: int}}
     */
    public function syncBatch(CommerceScope $scope, int $limit = 100): array
    {
        $settings = $this->requireConfigured($scope);
        $limit = max(1, min(self::MAX_SYNC_BATCH, $limit));
        $result = [
            'customers' => ['synced' => 0, 'skipped' => 0, 'failed' => 0],
            'invoices' => ['synced' => 0, 'skipped' => 0, 'failed' => 0],
            'credit_notes' => ['synced' => 0, 'skipped' => 0, 'failed' => 0],
        ];

        if ($this->boolValue($settings['sync_customers'] ?? null)) {
            foreach ($this->scopedIds('SELECT id FROM customers WHERE store_id = ? AND channel_id = ? ORDER BY created_at ASC, id ASC LIMIT ?', $scope, $limit) as $id) {
                $this->tally($result['customers'], $this->syncCustomer($scope, $id));
            }
        }
        if ($this->boolValue($settings['sync_orders'] ?? null)) {
            $states = implode(',', array_fill(0, count(self::SYNCABLE_ORDER_STATES), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT id FROM orders WHERE store_id = ? AND channel_id = ? AND state IN (' . $states . ') '
                . 'ORDER BY created_at ASC, id ASC LIMIT ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute(array_merge([$scope->storeId, $scope->channelId], self::SYNCABLE_ORDER_STATES, [$limit]));
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                    if (is_string($id) && $id !== '') {
                        $this->tally($result['invoices'], $this->syncOrder($scope, $id));
                    }
                }
            }
        }
        if ($this->boolValue($settings['sync_refunds'] ?? null)) {
            $stmt = Database::connection()->prepare(
                'SELECT cm.id FROM credit_memos cm JOIN orders o ON o.id = cm.order_id '
                . 'WHERE o.store_id = ? AND o.channel_id = ? ORDER BY cm.created_at ASC, cm.id ASC LIMIT ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$scope->storeId, $scope->channelId, $limit]);
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                    if (is_string($id) && $id !== '') {
                        $this->tally($result['credit_notes'], $this->syncCreditNote($scope, $id));
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Re-push failed records (oldest first). Synced records are untouched.
     *
     * @return array{retried: int, synced: int, failed: int}
     */
    public function retryFailed(CommerceScope $scope, int $limit = 50): array
    {
        $settings = $this->requireConfigured($scope);
        $limit = max(1, min(self::MAX_SYNC_BATCH, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT entity_type, entity_id FROM ext_accounting_sync_records '
            . 'WHERE store_id = ? AND channel_id = ? AND provider = ? AND status = ? '
            . 'ORDER BY updated_at ASC, id ASC LIMIT ?'
        );
        $retried = 0;
        $synced = 0;
        $failed = 0;
        if (!$stmt instanceof \PDOStatement) {
            return ['retried' => 0, 'synced' => 0, 'failed' => 0];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, Arr::str($settings, 'provider'), 'failed', $limit]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = $this->cleanRow($row);
            $type = Arr::str($clean, 'entity_type');
            $entityId = Arr::str($clean, 'entity_id');
            try {
                $record = match ($type) {
                    self::ENTITY_CUSTOMER => $this->retryCustomer($scope, $settings, $entityId),
                    self::ENTITY_INVOICE => $this->syncOrder($scope, $entityId, true),
                    self::ENTITY_CREDIT_NOTE => $this->syncCreditNote($scope, $entityId, true),
                    default => null,
                };
            } catch (\InvalidArgumentException) {
                $record = null;
            }
            if ($record === null) {
                continue;
            }
            $retried++;
            if (($record['status'] ?? '') === 'synced') {
                $synced++;
            } else {
                $failed++;
            }
        }
        return ['retried' => $retried, 'synced' => $synced, 'failed' => $failed];
    }

    /**
     * OAuth refresh-token exchange. Stores the new access token (and a
     * rotated refresh token when the provider returns one) encrypted.
     * Sandbox mode returns a deterministic fake token with no network.
     *
     * @return array{provider: string, mode: string, access_token: string, has_access_token: bool, refreshed: bool}
     */
    public function refreshAccessToken(CommerceScope $scope): array
    {
        $settings = $this->findSettings($scope);
        if ($settings === null || !$this->boolValue($settings['enabled'] ?? null)) {
            throw new \RuntimeException('Accounting sync is disabled for this scope');
        }
        $provider = Arr::str($settings, 'provider');
        $mode = Arr::str($settings, 'mode');
        $prefix = $provider === self::PROVIDER_XERO ? 'xero' : 'qb';
        $clientId = SecretBox::decrypt(Arr::str($settings, $prefix . '_client_id_enc'));
        $clientSecret = SecretBox::decrypt(Arr::str($settings, $prefix . '_client_secret_enc'));
        $refreshToken = SecretBox::decrypt(Arr::str($settings, $prefix . '_refresh_token_enc'));
        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            throw new \RuntimeException('OAuth client credentials and refresh token are required to refresh');
        }

        $url = $provider === self::PROVIDER_XERO
            ? 'https://identity.xero.com/connect/token'
            : 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
            'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
        ];
        $body = http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        $response = $this->send($settings, 'POST', $url, $headers, $body, 'token', $scope->storeId . ':' . $scope->channelId);
        $this->assertOk($response, $provider . ' token refresh');
        $decoded = json_decode($response->body(), true);
        $accessToken = is_array($decoded) && is_string($decoded['access_token'] ?? null) ? $decoded['access_token'] : '';
        if ($accessToken === '') {
            throw new \RuntimeException($provider . ' token refresh returned no access token');
        }
        $accessColumn = $prefix . '_access_token_enc';
        $encryptedAccessToken = SecretBox::encrypt($accessToken);
        $values = [$accessColumn => $encryptedAccessToken];
        $rotated = is_string($decoded['refresh_token'] ?? null) ? $decoded['refresh_token'] : '';
        if ($rotated !== '') {
            $values[$prefix . '_refresh_token_enc'] = SecretBox::encrypt($rotated);
        }
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_accounting_sync SET ' . $set . ', updated_at = ? WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Refreshed token could not be saved');
        }
        $stmt->execute(array_merge(array_values($values), [date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId]));
        $this->appendLog($scope, $provider, 'token', $scope->storeId . ':' . $scope->channelId, 'refresh', 'synced', '');
        return [
            'provider' => $provider,
            'mode' => $mode,
            'access_token' => SecretBox::mask($encryptedAccessToken),
            'has_access_token' => true,
            'refreshed' => true,
        ];
    }

    // -- payload mapping (public for contract tests) ---------------------------

    /** @return array<string, mixed> */
    public function quickbooksCustomerPayload(string $name, string $email): array
    {
        return [
            'DisplayName' => $name !== '' ? $name : $email,
            'PrimaryEmailAddr' => ['Address' => $email],
        ];
    }

    /** @return array<string, mixed> */
    public function xeroContactPayload(string $name, string $email): array
    {
        return [
            'Name' => $name !== '' ? $name : $email,
            'EmailAddress' => $email,
            'ContactStatus' => 'ACTIVE',
            'IsCustomer' => true,
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    public function quickbooksInvoicePayload(array $order, array $lines, string $customerExternalId, string $incomeAccountRef): array
    {
        $currency = strtoupper(Arr::str($order, 'currency', 'USD'));
        $payloadLines = [];
        foreach ($lines as $line) {
            $qty = max(1, Arr::int($line, 'qty', 1));
            $unitMinor = Arr::int($line, 'unit_price_minor');
            $payloadLines[] = [
                'DetailType' => 'SalesItemLineDetail',
                'Amount' => $this->major($unitMinor * $qty, $currency),
                'Description' => Arr::str($line, 'name') . ' (' . Arr::str($line, 'sku') . ')',
                'SalesItemLineDetail' => [
                    'ItemRef' => ['value' => $incomeAccountRef !== '' ? $incomeAccountRef : '1'],
                    'Qty' => $qty,
                    'UnitPrice' => $this->major($unitMinor, $currency),
                ],
            ];
        }
        $payload = [
            'CustomerRef' => ['value' => $customerExternalId],
            'DocNumber' => Arr::str($order, 'number'),
            'CurrencyRef' => ['value' => $currency],
            'Line' => $payloadLines,
            'PrivateNote' => 'SiroCommerce order ' . Arr::str($order, 'number'),
        ];
        $createdAt = Arr::str($order, 'created_at');
        if ($createdAt !== '') {
            $payload['TxnDate'] = substr($createdAt, 0, 10);
        }
        return $payload;
    }

    /**
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    public function xeroInvoicePayload(array $order, array $lines, string $customerExternalId, string $incomeAccountRef): array
    {
        $currency = strtoupper(Arr::str($order, 'currency', 'USD'));
        $payloadLines = [];
        foreach ($lines as $line) {
            $payloadLines[] = [
                'Description' => Arr::str($line, 'name') . ' (' . Arr::str($line, 'sku') . ')',
                'Quantity' => max(1, Arr::int($line, 'qty', 1)),
                'UnitAmount' => $this->major(Arr::int($line, 'unit_price_minor'), $currency),
                'AccountCode' => $incomeAccountRef !== '' ? $incomeAccountRef : '200',
            ];
        }
        $payload = [
            'Type' => 'ACCREC',
            'Contact' => ['ContactID' => $customerExternalId],
            'InvoiceNumber' => Arr::str($order, 'number'),
            'CurrencyCode' => $currency,
            'Status' => 'AUTHORISED',
            'LineItems' => $payloadLines,
            'Reference' => 'SiroCommerce order ' . Arr::str($order, 'number'),
        ];
        $createdAt = Arr::str($order, 'created_at');
        if ($createdAt !== '') {
            $payload['Date'] = substr($createdAt, 0, 10);
        }
        return $payload;
    }

    /**
     * @param array<string, mixed> $memo
     * @return array<string, mixed>
     */
    public function quickbooksCreditMemoPayload(array $memo, string $customerExternalId, string $incomeAccountRef): array
    {
        $currency = strtoupper(Arr::str($memo, 'currency', 'USD'));
        $amount = $this->major(Arr::int($memo, 'amount_minor'), $currency);
        return [
            'CustomerRef' => ['value' => $customerExternalId],
            'DocNumber' => Arr::str($memo, 'number'),
            'CurrencyRef' => ['value' => $currency],
            'Line' => [[
                'DetailType' => 'SalesItemLineDetail',
                'Amount' => $amount,
                'Description' => 'Refund credit note ' . Arr::str($memo, 'number'),
                'SalesItemLineDetail' => [
                    'ItemRef' => ['value' => $incomeAccountRef !== '' ? $incomeAccountRef : '1'],
                    'Qty' => 1,
                    'UnitPrice' => $amount,
                ],
            ]],
            'PrivateNote' => 'SiroCommerce credit memo ' . Arr::str($memo, 'number'),
        ];
    }

    /**
     * @param array<string, mixed> $memo
     * @return array<string, mixed>
     */
    public function xeroCreditNotePayload(array $memo, string $customerExternalId, string $incomeAccountRef): array
    {
        $currency = strtoupper(Arr::str($memo, 'currency', 'USD'));
        return [
            'Type' => 'ACCRECCREDIT',
            'Contact' => ['ContactID' => $customerExternalId],
            'CreditNoteNumber' => Arr::str($memo, 'number'),
            'CurrencyCode' => $currency,
            'Status' => 'AUTHORISED',
            'LineItems' => [[
                'Description' => 'Refund credit note ' . Arr::str($memo, 'number'),
                'Quantity' => 1,
                'UnitAmount' => $this->major(Arr::int($memo, 'amount_minor'), $currency),
                'AccountCode' => $incomeAccountRef !== '' ? $incomeAccountRef : '200',
            ]],
            'Reference' => 'SiroCommerce credit memo ' . Arr::str($memo, 'number'),
        ];
    }

    /**
     * Deterministic sandbox transport: same provider/entity input, same
     * external id, no network. Returns provider-shaped JSON so response
     * parsing is exercised exactly as in live mode.
     */
    public static function fakeTransport(string $provider, string $entityType, string $entityId): HttpResponse
    {
        $seed = $provider . '|' . $entityType . '|' . $entityId;
        $externalId = ($provider === self::PROVIDER_XERO ? 'xero-' : 'qb-')
            . $entityType . '-' . substr(hash('sha256', $seed), 0, 16);
        if ($entityType === 'token') {
            return new HttpResponse(200, (string) json_encode([
                'access_token' => 'sandbox-access-' . substr(hash('sha256', $seed), 0, 16),
                'refresh_token' => 'sandbox-refresh-' . substr(hash('sha256', $seed . '|refresh'), 0, 16),
                'expires_in' => 3600,
                'token_type' => 'Bearer',
                'fake' => true,
            ]), '');
        }
        if ($provider === self::PROVIDER_XERO) {
            $key = match ($entityType) {
                self::ENTITY_CUSTOMER => 'Contacts',
                self::ENTITY_CREDIT_NOTE => 'CreditNotes',
                default => 'Invoices',
            };
            $idKey = $entityType === self::ENTITY_CUSTOMER ? 'ContactID' : 'InvoiceID';
            if ($entityType === self::ENTITY_CREDIT_NOTE) {
                $idKey = 'CreditNoteID';
            }
            return new HttpResponse(200, (string) json_encode([$key => [[$idKey => $externalId]]]), '');
        }
        $key = match ($entityType) {
            self::ENTITY_CUSTOMER => 'Customer',
            self::ENTITY_CREDIT_NOTE => 'CreditMemo',
            default => 'Invoice',
        };
        return new HttpResponse(200, (string) json_encode([$key => ['Id' => $externalId]]), '');
    }

    // -- push machinery ----------------------------------------------------------

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function pushCustomer(
        CommerceScope $scope,
        array $settings,
        string $entityId,
        string $name,
        string $email,
        bool $force
    ): array {
        $provider = Arr::str($settings, 'provider');
        $existing = $this->findRecord($scope, $provider, self::ENTITY_CUSTOMER, $entityId);
        if ($existing !== null && Arr::str($existing, 'status') === 'synced' && !$force) {
            return $this->presentRecord($existing) + ['already_synced' => true];
        }
        $payload = $provider === self::PROVIDER_XERO
            ? $this->xeroContactPayload($name, $email)
            : $this->quickbooksCustomerPayload($name, $email);
        return $this->pushEntity($scope, $settings, self::ENTITY_CUSTOMER, $entityId, $payload, $force);
    }

    /**
     * Resolve (and if needed sync) the accounting customer for an order:
     * registered customer by id, otherwise a guest contact keyed by email.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $order
     */
    private function ensureOrderCustomer(CommerceScope $scope, array $settings, array $order): string
    {
        $customerId = Arr::str($order, 'customer_id');
        if ($customerId !== '') {
            $customer = $this->findCustomer($customerId);
            if ($customer !== null) {
                $record = $this->pushCustomer($scope, $settings, $customerId, Arr::str($customer, 'name'), Arr::str($customer, 'email'), false);
                $externalId = is_string($record['external_id'] ?? null) ? $record['external_id'] : '';
                if ($externalId !== '') {
                    return $externalId;
                }
                throw new \RuntimeException('Customer sync failed before invoice sync: ' . (is_string($record['last_error'] ?? null) ? $record['last_error'] : 'unknown error'));
            }
        }
        $guestEmail = strtolower(trim(Arr::str($order, 'guest_email')));
        if ($guestEmail === '' || filter_var($guestEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Order has no customer or guest email to sync');
        }
        $record = $this->pushCustomer($scope, $settings, 'guest:' . $guestEmail, '', $guestEmail, false);
        $externalId = is_string($record['external_id'] ?? null) ? $record['external_id'] : '';
        if ($externalId === '') {
            throw new \RuntimeException('Guest customer sync failed before invoice sync: ' . (is_string($record['last_error'] ?? null) ? $record['last_error'] : 'unknown error'));
        }
        return $externalId;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function retryCustomer(CommerceScope $scope, array $settings, string $entityId): array
    {
        if (str_starts_with($entityId, 'guest:')) {
            $email = substr($entityId, strlen('guest:'));
            return $this->pushCustomer($scope, $settings, $entityId, '', $email, true);
        }
        return $this->syncCustomer($scope, $entityId, true);
    }

    /**
     * Push one entity to the provider and persist the record + log row.
     * Provider failure is recorded (status=failed) and returned, never
     * hidden behind a fake success.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function pushEntity(
        CommerceScope $scope,
        array $settings,
        string $entityType,
        string $entityId,
        array $payload,
        bool $force
    ): array {
        $provider = Arr::str($settings, 'provider');
        $existing = $this->findRecord($scope, $provider, $entityType, $entityId);
        if ($existing !== null && Arr::str($existing, 'status') === 'synced' && !$force) {
            return $this->presentRecord($existing) + ['already_synced' => true];
        }
        $idempotencyKey = hash('sha256', implode('|', [
            $scope->storeId, $scope->channelId, $provider, $entityType, $entityId,
        ]));
        $attempts = ($existing !== null ? Arr::int($existing, 'attempts') : 0) + 1;
        $status = 'synced';
        $error = '';
        $externalId = $existing !== null ? Arr::str($existing, 'external_id') : '';
        try {
            $response = $this->providerCall($settings, $entityType, $entityId, $payload, $idempotencyKey);
            $this->assertOk($response, $provider . ' ' . $entityType . ' sync');
            $parsed = $this->parseExternalId($provider, $entityType, $response->body());
            if ($parsed === '') {
                throw new \RuntimeException($provider . ' ' . $entityType . ' sync returned no external id');
            }
            $externalId = $parsed;
        } catch (\Throwable $exception) {
            $status = 'failed';
            $error = substr($exception->getMessage(), 0, 512);
        }

        $record = $this->upsertRecord($scope, $provider, $entityType, $entityId, $externalId, $status, $attempts, $idempotencyKey, $error);
        $this->appendLog($scope, $provider, $entityType, $entityId, $force ? 'retry' : 'sync', $status, $error);
        return $this->presentRecord($record) + ['already_synced' => false];
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $payload
     */
    private function providerCall(array $settings, string $entityType, string $entityId, array $payload, string $idempotencyKey): HttpResponse
    {
        $provider = Arr::str($settings, 'provider');
        if ($provider === self::PROVIDER_XERO) {
            $path = match ($entityType) {
                self::ENTITY_CUSTOMER => 'Contacts',
                self::ENTITY_CREDIT_NOTE => 'CreditNotes',
                default => 'Invoices',
            };
            $url = 'https://api.xero.com/api.xro/2.0/' . $path;
            $headers = [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . SecretBox::decrypt(Arr::str($settings, 'xero_access_token_enc')),
                'Xero-tenant-id' => Arr::str($settings, 'xero_tenant_id'),
                'Idempotency-Key' => $idempotencyKey,
            ];
            // Xero create endpoints take a wrapped collection.
            $body = json_encode([$path => [$payload]], JSON_THROW_ON_ERROR);
        } else {
            $path = match ($entityType) {
                self::ENTITY_CUSTOMER => 'customer',
                self::ENTITY_CREDIT_NOTE => 'creditmemo',
                default => 'invoice',
            };
            $url = 'https://quickbooks.api.intuit.com/v3/company/'
                . rawurlencode(Arr::str($settings, 'qb_realm_id')) . '/' . $path . '?minorversion=65';
            $headers = [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . SecretBox::decrypt(Arr::str($settings, 'qb_access_token_enc')),
                'Idempotency-Key' => $idempotencyKey,
            ];
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        return $this->send($settings, 'POST', $url, $headers, $body, $entityType, $entityId);
    }

    /**
     * Transport dispatch: injected fake (tests) > sandbox deterministic
     * fake > live HTTP contract.
     *
     * @param array<string, mixed> $settings
     * @param array<string, string> $headers
     */
    private function send(array $settings, string $method, string $url, array $headers, ?string $body, string $entityType, string $entityId): HttpResponse
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }
        if (Arr::str($settings, 'mode') !== 'live') {
            return self::fakeTransport(Arr::str($settings, 'provider'), $entityType, $entityId);
        }
        if ($method === '') {
            throw new \RuntimeException('HTTP method is required');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize accounting request');
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body ?? '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => 10000,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
        ]);
        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($responseBody)) {
            throw new \RuntimeException('Accounting request failed: ' . $error);
        }
        return new HttpResponse($status, $responseBody, '');
    }

    private function assertOk(HttpResponse $response, string $action): void
    {
        if ($response->status() >= 200 && $response->status() < 300) {
            return;
        }
        throw new \RuntimeException($action . ' failed with status ' . (string) $response->status());
    }

    private function parseExternalId(string $provider, string $entityType, string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return '';
        }
        if ($provider === self::PROVIDER_XERO) {
            $key = match ($entityType) {
                self::ENTITY_CUSTOMER => 'Contacts',
                self::ENTITY_CREDIT_NOTE => 'CreditNotes',
                default => 'Invoices',
            };
            $idKey = match ($entityType) {
                self::ENTITY_CUSTOMER => 'ContactID',
                self::ENTITY_CREDIT_NOTE => 'CreditNoteID',
                default => 'InvoiceID',
            };
            $list = $decoded[$key] ?? null;
            if (is_array($list) && is_array($list[0] ?? null)) {
                $value = $list[0][$idKey] ?? null;
                return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
            }
            return '';
        }
        $key = match ($entityType) {
            self::ENTITY_CUSTOMER => 'Customer',
            self::ENTITY_CREDIT_NOTE => 'CreditMemo',
            default => 'Invoice',
        };
        $entity = $decoded[$key] ?? null;
        if (is_array($entity)) {
            $value = $entity['Id'] ?? null;
            return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
        }
        return '';
    }

    // -- local data lookup -------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function findCustomer(string $customerId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, email, name, store_id, channel_id FROM customers WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findOrder(string $orderId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, number, customer_id, guest_email, currency, subtotal_minor, discount_minor, '
            . 'shipping_minor, tax_minor, grand_total_minor, state, store_id, channel_id, created_at '
            . 'FROM orders WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return list<array<string, mixed>> */
    private function orderLines(string $orderId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, variant_id, sku, name, qty, unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$orderId]);
        $lines = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $lines[] = $this->cleanRow($row);
            }
        }
        return $lines;
    }

    /** @return array<string, mixed>|null */
    private function findCreditMemo(string $creditMemoId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, number, order_id, state, currency, amount_minor, reason, created_at '
            . 'FROM credit_memos WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$creditMemoId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /**
     * Rows with a recorded scope must match the request scope; legacy rows
     * without scope (null) are syncable from any scope.
     *
     * @param array<string, mixed> $row
     */
    private function assertScope(CommerceScope $scope, array $row, string $label): void
    {
        $storeId = $row['store_id'] ?? null;
        $channelId = $row['channel_id'] ?? null;
        if (is_string($storeId) && $storeId !== '' && $storeId !== $scope->storeId) {
            throw new \InvalidArgumentException($label . ' belongs to a different store scope');
        }
        if (is_string($channelId) && $channelId !== '' && $channelId !== $scope->channelId) {
            throw new \InvalidArgumentException($label . ' belongs to a different channel scope');
        }
    }

    /** @return list<string> */
    private function scopedIds(string $sql, CommerceScope $scope, int $limit): array
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $limit]);
        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * @param array{synced: int, skipped: int, failed: int} $bucket
     * @param array<string, mixed> $record
     */
    private function tally(array &$bucket, array $record): void
    {
        if (($record['already_synced'] ?? false) === true) {
            $bucket['skipped']++;
        } elseif (($record['status'] ?? '') === 'synced') {
            $bucket['synced']++;
        } else {
            $bucket['failed']++;
        }
    }

    private function major(int $amountMinor, string $currency): float
    {
        try {
            $minorUnit = Currency::minorUnit($currency);
        } catch (\InvalidArgumentException) {
            $minorUnit = 2;
        }
        return round($amountMinor / (10 ** $minorUnit), $minorUnit);
    }

    // -- persistence ---------------------------------------------------------------

    /** @return array<string, mixed> */
    private function requireConfigured(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
            throw new \RuntimeException('Accounting sync is disabled for this scope');
        }
        if (!$this->isConfigured($row)) {
            throw new \RuntimeException('Accounting provider is not fully configured');
        }
        return $row;
    }

    /** @param array<string, mixed> $row */
    private function isConfigured(array $row): bool
    {
        if (Arr::str($row, 'provider') === self::PROVIDER_XERO) {
            return Arr::str($row, 'xero_tenant_id') !== ''
                && SecretBox::decrypt(Arr::str($row, 'xero_access_token_enc')) !== '';
        }
        return Arr::str($row, 'qb_realm_id') !== ''
            && SecretBox::decrypt(Arr::str($row, 'qb_access_token_enc')) !== '';
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_accounting_sync WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findRecord(CommerceScope $scope, string $provider, string $entityType, string $entityId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::RECORD_COLUMNS . ' FROM ext_accounting_sync_records '
            . 'WHERE store_id = ? AND channel_id = ? AND provider = ? AND entity_type = ? AND entity_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $provider, $entityType, $entityId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed> */
    private function upsertRecord(
        CommerceScope $scope,
        string $provider,
        string $entityType,
        string $entityId,
        string $externalId,
        string $status,
        int $attempts,
        string $idempotencyKey,
        string $error
    ): array {
        $now = date('Y-m-d H:i:s');
        $existing = $this->findRecord($scope, $provider, $entityType, $entityId);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_accounting_sync_records SET external_id = ?, status = ?, attempts = ?, '
                . 'last_error = ?, last_synced_at = ?, updated_at = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([
                    $externalId, $status, $attempts, $error,
                    $status === 'synced' ? $now : ($existing['last_synced_at'] ?? null),
                    $now, Arr::str($existing, 'id'),
                ]);
            }
        } else {
            try {
                Database::table('ext_accounting_sync_records')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'provider' => $provider,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'external_id' => $externalId,
                    'status' => $status,
                    'attempts' => $attempts,
                    'idempotency_key' => $idempotencyKey,
                    'last_error' => $error,
                    'last_synced_at' => $status === 'synced' ? $now : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findRecord($scope, $provider, $entityType, $entityId) === null) {
                    throw new \RuntimeException('Accounting sync record could not be saved', 0, $exception);
                }
                return $this->upsertRecord($scope, $provider, $entityType, $entityId, $externalId, $status, $attempts, $idempotencyKey, $error);
            }
        }
        $saved = $this->findRecord($scope, $provider, $entityType, $entityId);
        if ($saved === null) {
            throw new \RuntimeException('Accounting sync record could not be saved');
        }
        return $saved;
    }

    private function appendLog(
        CommerceScope $scope,
        string $provider,
        string $entityType,
        string $entityId,
        string $action,
        string $status,
        string $message
    ): void {
        Database::table('ext_accounting_sync_log')->insert([
            'id' => Ids::new(),
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'provider' => $provider,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'status' => $status,
            'message' => substr($message, 0, 512),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function settingsRow(array $values): array
    {
        $row = $values;
        foreach (['enabled', 'sync_customers', 'sync_orders', 'sync_refunds'] as $flag) {
            $row[$flag] = ($values[$flag] ?? false) === true ? 1 : 0;
        }
        return $row;
    }

    /** @param array<string, mixed> $values */
    private function updateSettings(CommerceScope $scope, array $values, string $now): void
    {
        $row = $this->settingsRow($values);
        $columns = [
            'enabled', 'provider', 'mode', 'qb_realm_id', 'qb_client_id_enc', 'qb_client_secret_enc',
            'qb_access_token_enc', 'qb_refresh_token_enc', 'xero_tenant_id', 'xero_client_id_enc',
            'xero_client_secret_enc', 'xero_access_token_enc', 'xero_refresh_token_enc',
            'income_account_ref', 'sync_customers', 'sync_orders', 'sync_refunds',
        ];
        $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', $columns));
        $stmt = Database::connection()->prepare(
            'UPDATE ext_accounting_sync SET ' . $set . ', updated_at = ? WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Accounting sync settings could not be saved');
        }
        $params = [];
        foreach ($columns as $column) {
            $value = $row[$column] ?? '';
            $params[] = is_int($value) || is_string($value) ? $value : '';
        }
        $params[] = $now;
        $params[] = $scope->storeId;
        $params[] = $scope->channelId;
        $stmt->execute($params);
    }

    /**
     * @param array<int|string, mixed> $row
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

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        $settings = [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'provider' => self::PROVIDER_QUICKBOOKS,
            'mode' => 'sandbox',
            'qb_realm_id' => '',
            'xero_tenant_id' => '',
            'income_account_ref' => '',
            'sync_customers' => true,
            'sync_orders' => true,
            'sync_refunds' => true,
            'created_at' => null,
            'updated_at' => null,
        ];
        foreach (array_keys(self::SECRET_FIELDS) as $field) {
            $settings[$field] = '';
            $settings['has_' . $field] = false;
        }
        return $settings;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        $settings = [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'provider' => Arr::str($row, 'provider'),
            'mode' => Arr::str($row, 'mode'),
            'qb_realm_id' => Arr::str($row, 'qb_realm_id'),
            'xero_tenant_id' => Arr::str($row, 'xero_tenant_id'),
            'income_account_ref' => Arr::str($row, 'income_account_ref'),
            'sync_customers' => $this->boolValue($row['sync_customers'] ?? null),
            'sync_orders' => $this->boolValue($row['sync_orders'] ?? null),
            'sync_refunds' => $this->boolValue($row['sync_refunds'] ?? null),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
        foreach (self::SECRET_FIELDS as $field => $column) {
            $settings[$field] = SecretBox::mask(Arr::str($row, $column));
            $settings['has_' . $field] = Arr::str($row, $column) !== '';
        }
        return $settings;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentRecord(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'provider' => Arr::str($row, 'provider'),
            'entity_type' => Arr::str($row, 'entity_type'),
            'entity_id' => Arr::str($row, 'entity_id'),
            'external_id' => Arr::str($row, 'external_id'),
            'status' => Arr::str($row, 'status'),
            'attempts' => Arr::int($row, 'attempts'),
            'idempotency_key' => Arr::str($row, 'idempotency_key'),
            'last_error' => Arr::str($row, 'last_error'),
            'last_synced_at' => is_string($row['last_synced_at'] ?? null) ? $row['last_synced_at'] : null,
        ];
    }

    // -- field normalization -------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $field, ?array $current, bool $default): bool
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? $this->boolValue($current[$field] ?? null) : $default;
        }
        $value = $data[$field];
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

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     * @param list<string> $allowed
     */
    private function enumField(array $data, string $field, ?array $current, array $allowed, string $default): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $field, $default) : $default;
        }
        $value = $data[$field];
        if (!is_string($value) || !in_array(strtolower(trim($value)), $allowed, true)) {
            throw new \InvalidArgumentException($field . ' must be one of: ' . implode(', ', $allowed));
        }
        return strtolower(trim($value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function textField(array $data, string $field, ?array $current, string $pattern, string $message): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $field) : '';
        }
        $value = $data[$field];
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match($pattern, $value) !== 1) {
            throw new \InvalidArgumentException($message);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function keyField(array $data, string $field, ?array $current, string $column): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $column) : '';
        }
        $value = $data[$field];
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if (SecretBox::isMaskedPlaceholder($value)) {
            return $current !== null ? Arr::str($current, $column) : '';
        }
        if (strlen($value) < 8 || strlen($value) > 1024) {
            throw new \InvalidArgumentException($field . ' must be 8-1024 characters');
        }
        return SecretBox::encrypt($value);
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
