<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TableRateShipping;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/table-rate-shipping/. */
final class TableRateController extends Controller
{
    public function __construct(private readonly TableRateService $service = new TableRateService())
    {
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Table rate shipping status');
    }

    public function zones(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $zones = $this->service->zones($scope);
        return $this->success(['zones' => $zones, 'table' => $this->zonesTable($zones)], 'Shipping zones');
    }

    public function saveZone(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'id' => 'nullable|string|max:64',
            'name' => 'required|string|max:120',
            'countries' => 'nullable|string|max:512',
            'regions' => 'nullable|string|max:512',
            'priority' => 'nullable',
            'enabled' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(['zone' => $this->service->saveZone($scope, $data)], 'Zone saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function deleteZone(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['id' => 'required|string|max:64']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->deleteZone($scope, $this->str($data, 'id')), 'Zone deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function rates(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $rates = $this->service->rates($scope, trim($request->queryString('zone_id', '')));
        return $this->success(['rates' => $rates, 'table' => $this->ratesTable($rates)], 'Shipping rates');
    }

    public function saveRate(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'id' => 'nullable|string|max:64',
            'zone_id' => 'required|string|max:64',
            'label' => 'required|string|max:120',
            'condition_type' => 'nullable|string|max:16',
            'min_value' => 'nullable',
            'max_value' => 'nullable',
            'price_minor' => 'nullable',
            'per_unit_minor' => 'nullable',
            'per_unit_step' => 'nullable',
            'free_over_minor' => 'nullable',
            'currency' => 'nullable|string|max:3',
            'priority' => 'nullable',
            'enabled' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(['rate' => $this->service->saveRate($scope, $data)], 'Rate saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function deleteRate(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['id' => 'required|string|max:64']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->deleteRate($scope, $this->str($data, 'id')), 'Rate deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    /** Admin quote preview: what would this shipment pay? */
    public function preview(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'country' => 'nullable|string|max:2',
            'region' => 'nullable|string|max:120',
            'subtotal_minor' => 'nullable',
            'weight_g' => 'nullable',
            'item_count' => 'nullable',
            'currency' => 'nullable|string|max:3',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $currency = strtoupper(trim($this->str($data, 'currency', $scope->currency)));
        $rates = $this->service->quote(
            $scope,
            $currency === '' ? $scope->currency : $currency,
            $this->str($data, 'country'),
            $this->str($data, 'region'),
            $this->intValue($data['subtotal_minor'] ?? null) ?? 0,
            $this->intValue($data['weight_g'] ?? null) ?? 0,
            $this->intValue($data['item_count'] ?? null) ?? 0,
        );
        return $this->success(['rates' => $rates, 'currency' => $currency], 'Quote preview');
    }

    public function exportCsv(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return Response::raw($this->service->exportCsv($scope), 'text/csv; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="table-rate-shipping.csv"');
    }

    public function importCsv(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['csv' => 'required|string']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->importCsv($scope, $this->str($data, 'csv')), 'Rate table imported');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    // -- public ----------------------------------------------------------

    public function publicRates(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->publicRates(
                $scope,
                trim($request->queryString('cart_id', '')),
                $this->cartToken($request, null),
                trim($request->queryString('country', '')),
                trim($request->queryString('region', '')),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 403);
        }
        return $this->success($result, 'Shipping rates');
    }

    public function publicSelect(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'cart_id' => 'required|string|max:64',
            'cart_token' => 'nullable|string|max:256',
            'rate_id' => 'required|string|max:64',
            'country' => 'nullable|string|max:2',
            'region' => 'nullable|string|max:120',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->selectRate(
                $scope,
                $this->str($data, 'cart_id'),
                $this->cartToken($request, $this->str($data, 'cart_token')),
                $this->str($data, 'rate_id'),
                $this->str($data, 'country'),
                $this->str($data, 'region'),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 403);
        }
        return $this->success($result, 'Shipping rate selected');
    }

    private function cartToken(Request $request, ?string $bodyToken): ?string
    {
        $header = trim((string) $request->header('x-cart-token', ''));
        if ($header !== '') {
            return $header;
        }
        $query = trim($request->queryString('cart_token', ''));
        if ($query !== '') {
            return $query;
        }
        return $bodyToken !== null && trim($bodyToken) !== '' ? trim($bodyToken) : null;
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    /** @param array<string, mixed> $data */
    private function str(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : $default;
    }

    private function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $columns = [
            ['key' => 'zones_enabled', 'label' => 'Enabled zones'],
            ['key' => 'rates_enabled', 'label' => 'Enabled rates'],
            ['key' => 'shipping_provider', 'label' => 'SHIPPING_PROVIDER'],
            ['key' => 'provider_active', 'label' => 'Table provider active'],
        ];
        $row = [];
        foreach ($columns as $column) {
            $value = $status[$column['key']] ?? null;
            $row[$column['key']] = is_bool($value) ? ($value ? 'yes' : 'no') : (is_scalar($value) ? (string) $value : '');
        }
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param list<array<string, mixed>> $zones
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function zonesTable(array $zones): array
    {
        $columns = [
            ['key' => 'name', 'label' => 'Zone'],
            ['key' => 'countries', 'label' => 'Countries'],
            ['key' => 'regions', 'label' => 'Regions'],
            ['key' => 'priority', 'label' => 'Priority'],
            ['key' => 'enabled', 'label' => 'Enabled'],
        ];
        return ['columns' => $columns, 'rows' => $this->tableRows($zones, $columns)];
    }

    /**
     * @param list<array<string, mixed>> $rates
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function ratesTable(array $rates): array
    {
        $columns = [
            ['key' => 'label', 'label' => 'Rate'],
            ['key' => 'condition_type', 'label' => 'Condition'],
            ['key' => 'min_value', 'label' => 'Min'],
            ['key' => 'max_value', 'label' => 'Max'],
            ['key' => 'price_minor', 'label' => 'Price (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'enabled', 'label' => 'Enabled'],
        ];
        return ['columns' => $columns, 'rows' => $this->tableRows($rates, $columns)];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{key: string, label: string}> $columns
     * @return list<array<string, string>>
     */
    private function tableRows(array $rows, array $columns): array
    {
        $out = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $value = $row[$column['key']] ?? null;
                $cells[$column['key']] = is_bool($value) ? ($value ? 'yes' : 'no') : (is_scalar($value) ? (string) $value : '');
            }
            $out[] = $cells;
        }
        return $out;
    }
}
