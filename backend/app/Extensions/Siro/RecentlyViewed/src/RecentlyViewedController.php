<?php

declare(strict_types=1);

namespace App\Extensions\Siro\RecentlyViewed;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate -> service. Served under
 * /api/ext/siro/recently-viewed/.
 *
 * Audit note: no audit-log middleware exists for extension routes (the
 * loader only maps auth/cap/throttle + idempotency; no Audit middleware
 * class exists in the repo), the same as all first-party extensions.
 * Settings mutations are written to the error log with scope so they are
 * traceable until Platform adds an audit contract.
 */
final class RecentlyViewedController extends Controller
{
    public function __construct(private readonly RecentlyViewedService $service = new RecentlyViewedService())
    {
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->table($settings)], 'Recently Viewed settings');
    }

    public function stats(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $settings = $this->service->settings($scope);
        return $this->success(['stats' => [
            ['label' => 'Strip active', 'value' => $settings['active'] === true ? 'Yes' : 'No'],
            ['label' => 'Max items', 'value' => $this->stringValue($settings['max_items'] ?? RecentlyViewedService::DEFAULT_MAX_ITEMS)],
            ['label' => 'Placement scope', 'value' => $this->stringValue($settings['placement_scope'] ?? null)],
            ['label' => 'Storage key', 'value' => 'sirocommerce:recently-viewed-products'],
            ['label' => 'Retention', 'value' => '30 days'],
            ['label' => 'Item cap', 'value' => '8'],
            ['label' => 'Scope', 'value' => $scope->storeId . ' / ' . $scope->channelId],
            ['label' => 'Note', 'value' => 'History lives in each shopper\'s browser only — no cross-device continuity, no server copy.'],
        ]], 'Recently Viewed overview');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'active' => 'required',
            'max_items' => 'required|integer|min:1|max:8',
            'placement_scope' => 'required|string|in:non_product,all',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            $saved = $this->service->save($scope, $data);
            error_log('[recently-viewed] settings updated scope=' . $scope->storeId . '/' . $scope->channelId . ' active=' . ($saved['active'] === true ? '1' : '0'));
            return $this->success($saved, 'Recently Viewed saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicSettings($scope), 'Recently Viewed');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function table(array $settings): array
    {
        $columns = [
            ['key' => 'active', 'label' => 'Active'],
            ['key' => 'max_items', 'label' => 'Max items'],
            ['key' => 'placement_scope', 'label' => 'Placement scope'],
        ];
        $row = [];
        foreach ($columns as $column) {
            $row[$column['key']] = $this->stringValue($settings[$column['key']] ?? null);
        }
        return ['columns' => $columns, 'rows' => [$row]];
    }

    private function stringValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return is_scalar($value) ? (string) $value : '';
    }
}
