<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ProductCompare;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate -> service. Served under
 * /api/ext/siro/product-compare/.
 *
 * Audit note: no audit-log middleware exists for extension routes (the
 * loader only maps auth/cap/throttle + idempotency; no Audit middleware
 * class exists in the repo), the same as all first-party extensions.
 * Settings mutations are written to the error log with scope so they are
 * traceable until Platform adds an audit contract.
 */
final class ProductCompareController extends Controller
{
    public function __construct(private readonly ProductCompareService $service = new ProductCompareService())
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
        return $this->success($settings + ['table' => $this->table($settings)], 'Product Compare settings');
    }

    public function stats(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $settings = $this->service->settings($scope);
        // Deliberately config state only: the compare list is device-local
        // in Free, so the server cannot see usage — any "compares" count
        // here would be fabricated. The note says so plainly.
        return $this->success(['stats' => [
            ['label' => 'Compare enabled', 'value' => $settings['enabled'] === true ? 'Yes' : 'No'],
            ['label' => 'Max items', 'value' => $this->stringValue($settings['max_items'] ?? ProductCompareService::DEFAULT_MAX_ITEMS)],
            ['label' => 'Highlight differences', 'value' => $settings['highlight_differences'] === true ? 'Yes' : 'No'],
            ['label' => 'Show on cards', 'value' => $settings['show_on_cards'] === true ? 'Yes' : 'No'],
            ['label' => 'Storage key', 'value' => 'sirocommerce:product-compare'],
            ['label' => 'Item cap', 'value' => '4'],
            ['label' => 'Scope', 'value' => $scope->storeId . ' / ' . $scope->channelId],
            ['label' => 'Note', 'value' => 'Usage is device-local in Free; see Pro for saved-comparison reporting.'],
        ]], 'Product Compare overview');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'required',
            'max_items' => 'required|integer|min:2|max:4',
            'highlight_differences' => 'required',
            'show_on_cards' => 'required',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            $saved = $this->service->save($scope, $data);
            error_log('[product-compare] settings updated scope=' . $scope->storeId . '/' . $scope->channelId . ' enabled=' . ($saved['enabled'] === true ? '1' : '0'));
            return $this->success($saved, 'Product Compare saved');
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
        return $this->success($this->service->publicSettings($scope), 'Product Compare');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function table(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'max_items', 'label' => 'Max items'],
            ['key' => 'highlight_differences', 'label' => 'Highlight differences'],
            ['key' => 'show_on_cards', 'label' => 'Show on cards'],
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
