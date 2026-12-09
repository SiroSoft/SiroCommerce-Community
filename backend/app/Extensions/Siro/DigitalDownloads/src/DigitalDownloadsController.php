<?php

declare(strict_types=1);

namespace App\Extensions\Siro\DigitalDownloads;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/digital-downloads/. */
final class DigitalDownloadsController extends Controller
{
    public function __construct(private readonly DigitalDownloadsService $service = new DigitalDownloadsService())
    {
    }

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->overview($scope), 'Digital downloads overview');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    public function assets(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $assets = $this->service->listAssets($scope);
        return $this->success(['assets' => $assets, 'table' => $this->assetTable($assets)], 'Downloadable assets');
    }

    public function createAsset(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate($this->assetRules());
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->createAsset($scope, $data), 'Downloadable asset created', 201);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function updateAsset(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate($this->assetRules());
        try {
            $scope = CommerceScope::fromRequest($request);
            $id = $request->param('id', '');
            $asset = $this->service->updateAsset($scope, is_string($id) ? $id : '', $data);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        if ($asset === null) {
            return $this->error('Downloadable asset not found', 404);
        }
        return $this->success($asset, 'Downloadable asset saved');
    }

    public function deleteAsset(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
            $id = $request->param('id', '');
            $result = $this->service->deleteAsset($scope, is_string($id) ? $id : '');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        if ($result === 'not_found') {
            return $this->error('Downloadable asset not found', 404);
        }
        if ($result === 'in_use') {
            return $this->error('Asset has entitlements; disable it instead of deleting', 409);
        }
        return $this->success(['deleted' => true], 'Downloadable asset deleted');
    }

    public function entitlements(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
            $rows = $this->service->listEntitlements(
                $scope,
                $request->queryString('state', 'all'),
                $request->queryString('order_number', ''),
                $request->queryString('email', '')
            );
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['entitlements' => $rows, 'table' => $this->entitlementTable($rows)], 'Download entitlements');
    }

    public function grant(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'asset_id' => 'nullable|string|max:26',
            'order_number' => 'nullable|string|max:64',
            'email' => 'nullable|string|max:254',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            $key = $request->header('idempotency-key', '');
            $result = $this->service->grant($scope, $data, is_string($key) && $key !== '' ? $key : null);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), $this->runtimeStatus($exception));
        }
        return $this->success($result, $result['replayed'] ? 'Entitlement already granted' : 'Entitlement granted', $result['replayed'] ? 200 : 201);
    }

    public function revoke(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
            $id = $request->param('id', '');
            $row = $this->service->revoke($scope, is_string($id) ? $id : '');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        if ($row === null) {
            return $this->error('Entitlement not found', 404);
        }
        return $this->success($row, 'Entitlement revoked');
    }

    /** Guest/customer lookup: order number + email, scope headers required. */
    public function lookup(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'order_number' => 'nullable|string|max:64',
            'email' => 'nullable|string|max:254',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            $orderNumber = is_string($data['order_number'] ?? null) ? $data['order_number'] : '';
            $email = is_string($data['email'] ?? null) ? $data['email'] : '';
            $rows = $this->service->lookup($scope, $orderNumber, $email);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), $this->runtimeStatus($exception));
        }
        return $this->success(['entitlements' => $rows], 'Your downloads');
    }

    /**
     * Signed-token download. No scope headers: the token carries the
     * scope and the service re-checks the entitlement row. Private
     * files stream from storage (path never exposed); external files
     * redirect only after every check passed.
     */
    public function download(Request $request): Response
    {
        $token = $request->param('token', '');
        try {
            $result = $this->service->download(is_string($token) ? $token : '');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), $this->runtimeStatus($exception));
        }
        if ($result['reason'] === 'ok' && $result['file_path'] !== null) {
            return Response::download($result['file_path'], $result['filename'], [
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        if ($result['reason'] === 'ok' && $result['redirect_url'] !== null) {
            return Response::raw('', 'text/plain', 302)
                ->header('Location', $result['redirect_url'])
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        }
        if ($result['reason'] === 'not_found') {
            return $this->error('Download link not found', 404);
        }
        if ($result['reason'] === 'unavailable') {
            return $this->error('Download is not available', 409);
        }
        return $this->error('Download link is no longer available', 410);
    }

    /** @return array<string, string> */
    private function assetRules(): array
    {
        return [
            'name' => 'nullable|string|max:191',
            'file_url' => 'nullable|string|max:1024',
            'storage_path' => 'nullable|string|max:1024',
            'product_sku' => 'nullable|string|max:64',
            'product_slug' => 'nullable|string|max:191',
            'download_limit' => 'nullable|integer|min:0|max:10000',
            'expiry_days' => 'nullable|integer|min:0|max:3650',
            'enabled' => 'nullable',
        ];
    }

    /** Missing signing secret is a server configuration fault, not a conflict. */
    private function runtimeStatus(\RuntimeException $exception): int
    {
        return str_contains($exception->getMessage(), 'signing secret is not configured') ? 503 : 409;
    }

    /**
     * @param list<array<string, mixed>> $assets
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function assetTable(array $assets): array
    {
        $columns = [
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'product', 'label' => 'Product'],
            ['key' => 'source', 'label' => 'Source'],
            ['key' => 'download_limit', 'label' => 'Limit'],
            ['key' => 'expiry_days', 'label' => 'Expiry (days)'],
            ['key' => 'enabled', 'label' => 'Enabled'],
        ];
        $rows = [];
        foreach ($assets as $asset) {
            $sku = is_string($asset['product_sku'] ?? null) ? $asset['product_sku'] : '';
            $slug = is_string($asset['product_slug'] ?? null) ? $asset['product_slug'] : '';
            $rows[] = [
                'name' => $this->stringValue($asset['name'] ?? null),
                'product' => $sku !== '' ? $sku : $slug,
                'source' => is_string($asset['storage_path'] ?? null) ? 'storage' : 'external URL',
                'download_limit' => $this->stringValue($asset['download_limit'] ?? null),
                'expiry_days' => $this->stringValue($asset['expiry_days'] ?? null),
                'enabled' => ($asset['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $entitlements
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function entitlementTable(array $entitlements): array
    {
        $columns = [
            ['key' => 'asset_name', 'label' => 'Asset'],
            ['key' => 'order_number', 'label' => 'Order'],
            ['key' => 'email', 'label' => 'Email'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'downloads', 'label' => 'Downloads'],
            ['key' => 'expires_at', 'label' => 'Expires'],
        ];
        $rows = [];
        foreach ($entitlements as $entitlement) {
            $limit = is_int($entitlement['download_limit'] ?? null) ? $entitlement['download_limit'] : 0;
            $count = is_int($entitlement['download_count'] ?? null) ? $entitlement['download_count'] : 0;
            $rows[] = [
                'asset_name' => $this->stringValue($entitlement['asset_name'] ?? null),
                'order_number' => $this->stringValue($entitlement['order_number'] ?? null),
                'email' => $this->stringValue($entitlement['email'] ?? null),
                'state' => $this->stringValue($entitlement['state'] ?? null),
                'downloads' => $count . ' / ' . ($limit === 0 ? '∞' : (string) $limit),
                'expires_at' => $this->stringValue($entitlement['expires_at'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
