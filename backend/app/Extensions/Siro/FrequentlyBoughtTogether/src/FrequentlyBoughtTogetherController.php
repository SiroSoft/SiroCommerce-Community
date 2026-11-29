<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FrequentlyBoughtTogether;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate -> service. Served under
 * /api/ext/siro/frequently-bought-together/.
 *
 * Audit note: Wave 0 ships no audit-log middleware or contract for extension
 * routes (the loader only maps auth/cap/throttle + idempotency; no Audit
 * middleware class exists in the repo), the same as all first-party
 * extensions. Settings mutations are written to the error log with scope so
 * they are traceable until Platform adds an audit contract.
 *
 * Overview stats are a settings summary ONLY (spec-freeze ruling RV-07):
 * this endpoint must never read the core affinity tables — there is no
 * published contract for affinity counts and raw SQL into core tables is
 * forbidden for extensions.
 */
final class FrequentlyBoughtTogetherController extends Controller
{
    public function __construct(private readonly FrequentlyBoughtTogetherService $service = new FrequentlyBoughtTogetherService())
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
        return $this->success($settings + ['table' => $this->table($settings)], 'Frequently Bought Together settings');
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
            ['label' => 'PDP block', 'value' => $settings['pdp_enabled'] === true ? 'On' : 'Off'],
            ['label' => 'Cart block', 'value' => $settings['cart_enabled'] === true ? 'On' : 'Off'],
            ['label' => 'Max items', 'value' => $this->stringValue($settings['max_items'] ?? FrequentlyBoughtTogetherService::DEFAULT_MAX_ITEMS)],
            ['label' => 'Cart fallback', 'value' => $this->stringValue($settings['cart_fallback'] ?? FrequentlyBoughtTogetherService::DEFAULT_CART_FALLBACK)],
            ['label' => 'Affinity engine', 'value' => 'Core Smart rollup, hourly'],
            ['label' => 'Scope', 'value' => $scope->storeId . ' / ' . $scope->channelId],
        ]], 'Frequently Bought Together overview');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'pdp_enabled' => 'required',
            'cart_enabled' => 'required',
            'max_items' => 'required|integer|min:1|max:4',
            'cart_fallback' => 'required|in:hide,bestsellers',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            $saved = $this->service->save($scope, $data);
            error_log('[fbt] settings updated scope=' . $scope->storeId . '/' . $scope->channelId . ' pdp=' . ($saved['pdp_enabled'] === true ? '1' : '0') . ' cart=' . ($saved['cart_enabled'] === true ? '1' : '0'));
            return $this->success($saved, 'Frequently Bought Together saved');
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
        return $this->success($this->service->publicSettings($scope), 'Frequently Bought Together');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function table(array $settings): array
    {
        $columns = [
            ['key' => 'pdp_enabled', 'label' => 'PDP block'],
            ['key' => 'cart_enabled', 'label' => 'Cart block'],
            ['key' => 'max_items', 'label' => 'Max items'],
            ['key' => 'cart_fallback', 'label' => 'Cart fallback'],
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
