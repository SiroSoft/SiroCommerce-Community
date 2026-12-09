<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AccountingSync;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class AccountingSyncController extends Controller
{
    public function __construct(private readonly AccountingSyncService $service = new AccountingSyncService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Accounting settings');
    }

    public function update(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'enabled' => 'nullable',
            'provider' => 'nullable|string|max:16',
            'mode' => 'nullable|string|max:16',
            'qb_realm_id' => 'nullable|string',
            'qb_client_id' => 'nullable|string|max:1024',
            'qb_client_secret' => 'nullable|string|max:1024',
            'qb_access_token' => 'nullable|string|max:1024',
            'qb_refresh_token' => 'nullable|string|max:1024',
            'xero_tenant_id' => 'nullable|string',
            'xero_client_id' => 'nullable|string|max:1024',
            'xero_client_secret' => 'nullable|string|max:1024',
            'xero_access_token' => 'nullable|string|max:1024',
            'xero_refresh_token' => 'nullable|string|max:1024',
            'income_account_ref' => 'nullable|string',
            'sync_customers' => 'nullable',
            'sync_orders' => 'nullable',
            'sync_refunds' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Accounting settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Accounting sync status');
    }

    public function records(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $records = $this->service->records($scope, $this->limit($request));
        return $this->success(
            ['records' => $records, 'table' => $this->recordsTable($records)],
            'Accounting sync records'
        );
    }

    public function log(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $entries = $this->service->log($scope, $this->limit($request));
        return $this->success(
            ['log' => $entries, 'table' => $this->logTable($entries)],
            'Accounting sync log'
        );
    }

    public function syncBatch(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['limit' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $limit = is_numeric($data['limit'] ?? null) ? (int) $data['limit'] : 100;
            return $this->success($this->service->syncBatch($scope, $limit), 'Accounting sync batch finished');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function syncOrder(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['order_id' => 'required|string|max:64', 'force' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $orderId = is_string($data['order_id'] ?? null) ? $data['order_id'] : '';
            return $this->success(
                $this->service->syncOrder($scope, $orderId, ($data['force'] ?? false) === true),
                'Accounting invoice synced'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function syncCustomer(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['customer_id' => 'required|string|max:64', 'force' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $customerId = is_string($data['customer_id'] ?? null) ? $data['customer_id'] : '';
            return $this->success(
                $this->service->syncCustomer($scope, $customerId, ($data['force'] ?? false) === true),
                'Accounting customer synced'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function syncCreditNote(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['credit_memo_id' => 'required|string|max:64', 'force' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $creditMemoId = is_string($data['credit_memo_id'] ?? null) ? $data['credit_memo_id'] : '';
            return $this->success(
                $this->service->syncCreditNote($scope, $creditMemoId, ($data['force'] ?? false) === true),
                'Accounting credit note synced'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function retry(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['limit' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $limit = is_numeric($data['limit'] ?? null) ? (int) $data['limit'] : 50;
            return $this->success($this->service->retryFailed($scope, $limit), 'Accounting sync retry finished');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function refreshToken(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->refreshAccessToken($scope), 'Accounting access token refreshed');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function limit(Request $request): int
    {
        $limit = $request->query('limit');
        return is_numeric($limit) ? max(1, min(200, (int) $limit)) : 50;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'qb_realm_id', 'label' => 'QuickBooks realm'],
            ['key' => 'qb_access_token', 'label' => 'QuickBooks token'],
            ['key' => 'xero_tenant_id', 'label' => 'Xero tenant'],
            ['key' => 'xero_access_token', 'label' => 'Xero token'],
            ['key' => 'income_account_ref', 'label' => 'Income account'],
            ['key' => 'sync_customers', 'label' => 'Sync customers'],
            ['key' => 'sync_orders', 'label' => 'Sync orders'],
            ['key' => 'sync_refunds', 'label' => 'Sync refunds'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'provider' => $this->cell($settings['provider'] ?? null),
            'mode' => $this->cell($settings['mode'] ?? null),
            'qb_realm_id' => $this->cell($settings['qb_realm_id'] ?? null),
            'qb_access_token' => $this->cell($settings['qb_access_token'] ?? null),
            'xero_tenant_id' => $this->cell($settings['xero_tenant_id'] ?? null),
            'xero_access_token' => $this->cell($settings['xero_access_token'] ?? null),
            'income_account_ref' => $this->cell($settings['income_account_ref'] ?? null),
            'sync_customers' => ($settings['sync_customers'] ?? true) === true ? 'On' : 'Off',
            'sync_orders' => ($settings['sync_orders'] ?? true) === true ? 'On' : 'Off',
            'sync_refunds' => ($settings['sync_refunds'] ?? true) === true ? 'On' : 'Off',
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $records = is_array($status['records'] ?? null) ? $status['records'] : [];
        $columns = [
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'customers_synced', 'label' => 'Customers synced'],
            ['key' => 'invoices_synced', 'label' => 'Invoices synced'],
            ['key' => 'credit_notes_synced', 'label' => 'Credit notes synced'],
            ['key' => 'failed', 'label' => 'Failed'],
            ['key' => 'last_synced_at', 'label' => 'Last synced'],
        ];
        $failed = 0;
        foreach ($records as $bucket) {
            if (is_array($bucket) && is_int($bucket['failed'] ?? null)) {
                $failed += $bucket['failed'];
            }
        }
        $row = [
            'provider' => $this->cell($status['provider'] ?? null),
            'mode' => $this->cell($status['mode'] ?? null),
            'configured' => ($status['configured'] ?? false) === true ? 'Yes' : 'No',
            'customers_synced' => $this->cell($this->bucketCount($records, 'customer')),
            'invoices_synced' => $this->cell($this->bucketCount($records, 'invoice')),
            'credit_notes_synced' => $this->cell($this->bucketCount($records, 'credit_note')),
            'failed' => $this->cell($failed),
            'last_synced_at' => $this->cell($status['last_synced_at'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /** @param array<mixed> $records */
    private function bucketCount(array $records, string $type): int
    {
        $bucket = $records[$type] ?? null;
        return is_array($bucket) && is_int($bucket['synced'] ?? null) ? $bucket['synced'] : 0;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function recordsTable(array $records): array
    {
        $columns = [
            ['key' => 'entity_type', 'label' => 'Type'],
            ['key' => 'entity_id', 'label' => 'Entity'],
            ['key' => 'external_id', 'label' => 'External ID'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'attempts', 'label' => 'Attempts'],
            ['key' => 'last_error', 'label' => 'Last error'],
            ['key' => 'last_synced_at', 'label' => 'Last synced'],
        ];
        $rows = [];
        foreach ($records as $record) {
            $rows[] = [
                'entity_type' => $this->cell($record['entity_type'] ?? null),
                'entity_id' => $this->cell($record['entity_id'] ?? null),
                'external_id' => $this->cell($record['external_id'] ?? null),
                'status' => $this->cell($record['status'] ?? null),
                'attempts' => $this->cell($record['attempts'] ?? null),
                'last_error' => $this->cell($record['last_error'] ?? null),
                'last_synced_at' => $this->cell($record['last_synced_at'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function logTable(array $entries): array
    {
        $columns = [
            ['key' => 'created_at', 'label' => 'Time'],
            ['key' => 'entity_type', 'label' => 'Type'],
            ['key' => 'entity_id', 'label' => 'Entity'],
            ['key' => 'action', 'label' => 'Action'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'message', 'label' => 'Message'],
        ];
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = [
                'created_at' => $this->cell($entry['created_at'] ?? null),
                'entity_type' => $this->cell($entry['entity_type'] ?? null),
                'entity_id' => $this->cell($entry['entity_id'] ?? null),
                'action' => $this->cell($entry['action'] ?? null),
                'status' => $this->cell($entry['status'] ?? null),
                'message' => $this->cell($entry['message'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
