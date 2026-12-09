<?php

declare(strict_types=1);

namespace App\Extensions\Siro\HostedSearch;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class HostedSearchController extends Controller
{
    public function __construct(private readonly HostedSearchService $service = new HostedSearchService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Hosted search settings');
    }

    public function update(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'enabled' => 'nullable',
            'provider' => 'nullable|string|max:16',
            'algolia_app_id' => 'nullable|string|max:32',
            'algolia_admin_api_key' => 'nullable|string|max:512',
            'algolia_search_api_key' => 'nullable|string|max:512',
            'algolia_index_name' => 'nullable|string|max:128',
            'typesense_host' => 'nullable|string|max:255',
            'typesense_api_key' => 'nullable|string|max:512',
            'typesense_collection_name' => 'nullable|string|max:128',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Hosted search settings saved');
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
        return $this->success($status + ['table' => $this->statusTable($status)], 'Hosted search status');
    }

    public function reindex(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->reindex($scope), 'Hosted search reindex finished');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function syncProduct(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['product_id' => 'required|string|max:64']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $productId = is_string($data['product_id'] ?? null) ? $data['product_id'] : '';
            return $this->success($this->service->syncProduct($scope, $productId), 'Hosted search product synced');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deleteProduct(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['product_id' => 'required|string|max:64']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $productId = is_string($data['product_id'] ?? null) ? $data['product_id'] : '';
            return $this->success($this->service->deleteProduct($scope, $productId), 'Hosted search product removed');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function search(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $query = $request->query('q');
        $limit = $request->query('limit');
        $offset = $request->query('offset');
        try {
            $result = $this->service->search(
                $scope,
                is_string($query) ? $query : '',
                is_numeric($limit) ? (int) $limit : 20,
                is_numeric($offset) ? (int) $offset : 0
            );
            return $this->success($result, 'Hosted search results');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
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

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'algolia_app_id', 'label' => 'Algolia app ID'],
            ['key' => 'algolia_admin_api_key', 'label' => 'Algolia admin key'],
            ['key' => 'algolia_index_name', 'label' => 'Algolia index'],
            ['key' => 'typesense_host', 'label' => 'Typesense host'],
            ['key' => 'typesense_api_key', 'label' => 'Typesense key'],
            ['key' => 'typesense_collection_name', 'label' => 'Typesense collection'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'provider' => $this->cell($settings['provider'] ?? null),
            'algolia_app_id' => $this->cell($settings['algolia_app_id'] ?? null),
            'algolia_admin_api_key' => $this->cell($settings['algolia_admin_api_key'] ?? null),
            'algolia_index_name' => $this->cell($settings['algolia_index_name'] ?? null),
            'typesense_host' => $this->cell($settings['typesense_host'] ?? null),
            'typesense_api_key' => $this->cell($settings['typesense_api_key'] ?? null),
            'typesense_collection_name' => $this->cell($settings['typesense_collection_name'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $columns = [
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'index_name', 'label' => 'Index'],
            ['key' => 'products_in_scope', 'label' => 'Products in scope'],
            ['key' => 'last_sync_status', 'label' => 'Last sync'],
            ['key' => 'last_sync_count', 'label' => 'Indexed'],
            ['key' => 'last_sync_at', 'label' => 'Last sync at'],
            ['key' => 'last_error', 'label' => 'Last error'],
        ];
        $row = [
            'provider' => $this->cell($status['provider'] ?? null),
            'configured' => ($status['configured'] ?? false) === true ? 'Yes' : 'No',
            'index_name' => $this->cell($status['index_name'] ?? null),
            'products_in_scope' => $this->cell($status['products_in_scope'] ?? null),
            'last_sync_status' => $this->cell($status['last_sync_status'] ?? null),
            'last_sync_count' => $this->cell($status['last_sync_count'] ?? null),
            'last_sync_at' => $this->cell($status['last_sync_at'] ?? null),
            'last_error' => $this->cell($status['last_error'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
