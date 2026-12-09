<?php

declare(strict_types=1);

namespace App\Extensions\Siro\MarketPricing;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class MarketPricingController extends Controller
{
    public function __construct(private readonly MarketPricingService $service = new MarketPricingService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Market pricing settings');
    }

    public function update(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'enabled' => 'nullable',
            'base_currency' => 'nullable|string|max:3',
            'default_rounding' => 'nullable|string|max:32',
            'fallback_to_base' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Market pricing settings saved');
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
        return $this->success($status + ['table' => $this->statusTable($status)], 'Market pricing status');
    }

    public function markets(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $markets = $this->service->markets($scope);
        return $this->success(
            ['markets' => $markets, 'table' => $this->marketsTable($markets)],
            'Markets'
        );
    }

    public function saveMarket(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'market_code' => 'required|string|max:32',
            'name' => 'nullable|string|max:128',
            'currency' => 'nullable|string|max:3',
            'exchange_rate' => 'nullable',
            'exchange_rate_micro' => 'nullable',
            'price_adjustment_bps' => 'nullable',
            'rounding_mode' => 'nullable|string|max:32',
            'enabled' => 'nullable',
            'sort' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveMarket($scope, $data), 'Market saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deleteMarket(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['market_code' => 'required|string|max:32']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $marketCode = is_string($data['market_code'] ?? null) ? $data['market_code'] : '';
            return $this->success($this->service->deleteMarket($scope, $marketCode), 'Market deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function prices(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $marketCode = $request->query('market_code');
        $prices = $this->service->prices($scope, is_string($marketCode) ? $marketCode : null);
        return $this->success(
            ['prices' => $prices, 'table' => $this->pricesTable($prices)],
            'Market prices'
        );
    }

    public function savePrice(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'market_code' => 'required|string|max:32',
            'variant_id' => 'required|string|max:64',
            'price_minor' => 'nullable',
            'compare_price_minor' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->savePrice($scope, $data), 'Market price saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deletePrice(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'market_code' => 'required|string|max:32',
            'variant_id' => 'required|string|max:64',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $marketCode = is_string($data['market_code'] ?? null) ? $data['market_code'] : '';
            $variantId = is_string($data['variant_id'] ?? null) ? $data['variant_id'] : '';
            return $this->success($this->service->deletePrice($scope, $marketCode, $variantId), 'Market price deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function publicMarkets(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->publicMarkets($scope), 'Markets');
    }

    public function publicPrices(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'market_code' => 'required|string|max:32',
            'variant_ids' => 'nullable|array',
            'product_id' => 'nullable|string|max:64',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $marketCode = is_string($data['market_code'] ?? null) ? $data['market_code'] : '';
            $variantIds = [];
            if (is_array($data['variant_ids'] ?? null)) {
                foreach ($data['variant_ids'] as $variantId) {
                    if (is_string($variantId)) {
                        $variantIds[] = $variantId;
                    }
                }
            }
            $productId = is_string($data['product_id'] ?? null) ? $data['product_id'] : null;
            $prices = $this->service->resolvePrices($scope, $marketCode, $variantIds, $productId);
            return $this->success(
                ['market_code' => strtolower(trim($marketCode)), 'prices' => $prices],
                'Market prices'
            );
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
            ['key' => 'base_currency', 'label' => 'Base currency'],
            ['key' => 'default_rounding', 'label' => 'Default rounding'],
            ['key' => 'fallback_to_base', 'label' => 'Fallback to base'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'base_currency' => $this->cell($settings['base_currency'] ?? null),
            'default_rounding' => $this->cell($settings['default_rounding'] ?? null),
            'fallback_to_base' => ($settings['fallback_to_base'] ?? true) === true ? 'On' : 'Off',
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
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'base_currency', 'label' => 'Base currency'],
            ['key' => 'markets', 'label' => 'Markets'],
            ['key' => 'enabled_markets', 'label' => 'Enabled markets'],
            ['key' => 'explicit_prices', 'label' => 'Explicit prices'],
        ];
        $row = [
            'enabled' => ($status['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'base_currency' => $this->cell($status['base_currency'] ?? null),
            'markets' => $this->cell($status['markets'] ?? null),
            'enabled_markets' => $this->cell($status['enabled_markets'] ?? null),
            'explicit_prices' => $this->cell($status['explicit_prices'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param list<array<string, mixed>> $markets
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function marketsTable(array $markets): array
    {
        $columns = [
            ['key' => 'market_code', 'label' => 'Market'],
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'exchange_rate', 'label' => 'Exchange rate'],
            ['key' => 'price_adjustment_bps', 'label' => 'Adjustment (bps)'],
            ['key' => 'rounding_mode', 'label' => 'Rounding'],
            ['key' => 'enabled', 'label' => 'Enabled'],
        ];
        $rows = [];
        foreach ($markets as $market) {
            $rate = $market['exchange_rate'] ?? null;
            $rows[] = [
                'market_code' => $this->cell($market['market_code'] ?? null),
                'name' => $this->cell($market['name'] ?? null),
                'currency' => $this->cell($market['currency'] ?? null),
                'exchange_rate' => is_int($rate) || is_float($rate) ? rtrim(rtrim(number_format((float) $rate, 6, '.', ''), '0'), '.') : '—',
                'price_adjustment_bps' => $this->cell($market['price_adjustment_bps'] ?? null),
                'rounding_mode' => $this->cell($market['rounding_mode'] ?? null),
                'enabled' => ($market['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $prices
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function pricesTable(array $prices): array
    {
        $columns = [
            ['key' => 'market_code', 'label' => 'Market'],
            ['key' => 'variant_id', 'label' => 'Variant'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'price_minor', 'label' => 'Price (minor)'],
            ['key' => 'compare_price_minor', 'label' => 'Compare (minor)'],
        ];
        $rows = [];
        foreach ($prices as $price) {
            $rows[] = [
                'market_code' => $this->cell($price['market_code'] ?? null),
                'variant_id' => $this->cell($price['variant_id'] ?? null),
                'currency' => $this->cell($price['currency'] ?? null),
                'price_minor' => $this->cell($price['price_minor'] ?? null),
                'compare_price_minor' => $this->cell($price['compare_price_minor'] ?? null),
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
