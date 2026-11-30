<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CartEstimator;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate -> service. Served under
 * /api/ext/siro/cart-estimator/.
 *
 * Audit note: no audit-log middleware or contract exists for extension
 * routes (the loader only maps auth/cap/throttle + idempotency; no Audit
 * middleware class exists in the repo), the same as all first-party
 * extensions. Settings mutations are written to the error log with scope so
 * they are traceable until Platform adds an audit contract (G6).
 *
 * The plugin performs no guest mutation at all: estimates are computed
 * client-side against core's shipping-estimate and cart-quote endpoints,
 * so there is no public mutation route to throttle.
 */
final class CartEstimatorController extends Controller
{
    public function __construct(private readonly CartEstimatorService $service = new CartEstimatorService())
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
        return $this->success($settings + ['table' => $this->table($settings)], 'Cart Estimator settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'required',
            'default_country' => 'required|string',
            'cache_ttl_seconds' => 'required|integer|min:60|max:3600',
            'show_tax_line' => 'required',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            $saved = $this->service->save($scope, $data);
            $country = is_string($saved['default_country'] ?? null) ? $saved['default_country'] : '';
            $ttl = is_int($saved['cache_ttl_seconds'] ?? null) ? $saved['cache_ttl_seconds'] : 0;
            error_log('[cart-estimator] settings updated scope=' . $scope->storeId . '/' . $scope->channelId . ' enabled=' . ($saved['enabled'] === true ? '1' : '0') . ' country=' . $country . ' ttl=' . $ttl . ' tax=' . ($saved['show_tax_line'] === true ? '1' : '0'));
            return $this->success($saved, 'Cart Estimator saved');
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
        return $this->success($this->service->publicSettings($scope), 'Cart Estimator');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function table(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'default_country', 'label' => 'Default country'],
            ['key' => 'cache_ttl_seconds', 'label' => 'Cache TTL (seconds)'],
            ['key' => 'show_tax_line', 'label' => 'Show tax line'],
        ];
        $row = [];
        foreach ($columns as $column) {
            $row[$column['key']] = $this->stringValue($settings[$column['key']] ?? null);
        }
        // Read-only note naming the two core endpoints the plugin calls and
        // the estimate-is-not-a-quote rule (spec §5.4).
        $row['note'] = 'Estimates call core POST /api/storefront/shipping-estimate and GET /api/carts/{id}/quote. Every number shown is an estimate; the checkout total always wins.';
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
