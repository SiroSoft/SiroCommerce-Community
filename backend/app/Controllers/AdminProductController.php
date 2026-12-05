<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Modules\Catalog\Application\CatalogAdminService;
use App\Modules\Catalog\Domain\CatalogConflict;
use App\Support\Arr;
use App\Support\LocaleResolver;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use App\Repositories\ProductRepository;
use Siro\Core\Controller;
use Siro\Core\Lang;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Str;
use App\Modules\Shared\Domain\Currency;

/**
 * Merchant product admin (spec 04: create simple product ≤ 60s).
 * Routes gated by `auth:admin,owner,marketer` + DemoGuard.
 */
final class AdminProductController extends Controller
{
    public function __construct(
        private readonly CatalogAdminService $products,
        private readonly ProductRepository $productRows,
    ) {
    }

    public function index(Request $request): Response
    {
        Lang::setLocale(LocaleResolver::resolve($request));
        $page = max($request->queryInt('page', 1), 1);
        $perPage = min(max($request->queryInt('per_page', 20), 1), 100);
        try { $scope = CommerceScope::fromRequest($request); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        $filters = [
            'search' => $request->queryString('search', '') ?: $request->queryString('q', ''),
            'status' => $request->queryString('status', ''),
            'category_id' => $request->queryString('category_id', ''),
            'in_stock' => $request->queryString('in_stock', '') === '1',
        ];
        foreach (['min_price', 'max_price'] as $key) {
            $value = $request->queryString($key, '');
            if ($value !== '' && is_numeric($value)) $filters[$key] = (int) $value;
        }
        $result = $this->productRows->paginateAdmin($page, $perPage, $scope, $filters);
        return $this->paginated($result['data'], $result['meta'], Lang::get('commerce.product.list'));
    }

    public function store(Request $request): Response
    {
        Lang::setLocale(LocaleResolver::resolve($request));
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'name' => 'required|string',
            'slug' => 'nullable|string',
            'status' => 'nullable|string',
            'vendor_id' => 'nullable|string',
            'price_minor' => 'nullable|integer',
            'price' => 'nullable|numeric',
            'compare_price_minor' => 'nullable|integer',
            'compare_price' => 'nullable|numeric',
            'stock' => 'nullable|integer',
            'sku' => 'nullable|string',
            'type' => 'nullable|string',
            'category_id' => 'nullable|string',
            'description' => 'nullable|string',
            'tags' => 'nullable|array',
            'min_tier' => 'nullable|string',
            'allow_backorder' => 'nullable|boolean',
            'is_preorder' => 'nullable|boolean',
            'meta_title' => 'nullable|string',
            'meta_description' => 'nullable|string',
            'publish_state' => 'nullable|string',
            'publish_at' => 'nullable|string',
            'delivery_metadata' => 'nullable|array',
            'eligibility_rules' => 'nullable|array',
        ]);
        try { $scope = CommerceScope::fromRequest($request); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        $minorUnit = Currency::minorUnit($scope->currency);
        if (array_key_exists('price', $data)) { $data['price_minor'] = (int) round((float) $data['price'] * (10 ** $minorUnit)); unset($data['price']); }
        if (array_key_exists('compare_price', $data)) { $data['compare_price_minor'] = (int) round((float) $data['compare_price'] * (10 ** $minorUnit)); unset($data['compare_price']); }
        if (isset($data['price_minor']) && $data['price_minor'] < 0) return $this->error('Price cannot be negative', 422, ['price_minor' => ['Must be zero or greater']]);
        if (isset($data['stock']) && $data['stock'] < 0) return $this->error('Stock cannot be negative', 422, ['stock' => ['Must be zero or greater']]);
        if (isset($data['compare_price_minor']) && (!isset($data['price_minor']) || $data['compare_price_minor'] < $data['price_minor'])) return $this->error('Compare-at price must be greater than or equal to price', 422, ['compare_price_minor' => ['Must be greater than or equal to price']]);
        if (isset($data['tags']) && !is_array($data['tags'])) return $this->error('Tags must contain strings', 422);
        if (isset($data['tags'])) {
            $tags = array_values(array_filter(array_map(static fn (mixed $tag): string => is_string($tag) ? trim($tag) : '', $data['tags']), static fn (string $tag): bool => $tag !== ''));
            $data['tags_json'] = json_encode(array_values(array_unique($tags)), JSON_THROW_ON_ERROR); unset($data['tags']);
        }
        foreach (['delivery_metadata' => 'delivery_metadata_json', 'eligibility_rules' => 'eligibility_rules_json'] as $input => $column) {
            if (isset($data[$input]) && is_array($data[$input])) { $data[$column] = json_encode($data[$input], JSON_THROW_ON_ERROR); unset($data[$input]); }
        }
        try { $product = $this->products->create($scope->metadata() + $data); } catch (\InvalidArgumentException $e) { return $this->error($e->getMessage(), 422, str_contains($e->getMessage(), 'Slug') ? ['slug' => [$e->getMessage()]] : []); }
        return $this->created($product, Lang::get('commerce.product.detail'));
    }

    public function show(Request $request): Response
    {
        Lang::setLocale(LocaleResolver::resolve($request));
        try { $scope = CommerceScope::fromRequest($request); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        $product = $this->productRows->findAdminInScope(Arr::requiredParam($request, 'id'), $scope);
        if ($product === null) return $this->error(Lang::get('commerce.product.not_found'), 404);
        return $this->success($product, Lang::get('commerce.product.detail'));
    }

    public function component(Request $request): Response
    {
        $data = $request->validate(['product_id' => 'required|string', 'component_variant_id' => 'required|string', 'qty' => 'required|integer']);
        try { $scope = CommerceScope::fromRequest($request); if ($this->productRows->findInScope(Arr::requiredStr($data, 'product_id'), $scope) === null) return $this->error('Product not found', 404); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        if (!is_int($data['qty'] ?? null) || $data['qty'] <= 0) return $this->error('Component quantity must be positive', 422);
        return $this->created($this->products->addComponent($data), 'Product component added');
    }

    public function digitalAsset(Request $request): Response
    {
        $data = $request->validate(['variant_id' => 'required|string', 'name' => 'required|string', 'url' => 'required|string', 'access_key' => 'required|string', 'download_limit' => 'nullable|integer', 'expires_at' => 'nullable|string']);
        try { $scope = CommerceScope::fromRequest($request); if (!$this->productRows->variantInScope(Arr::requiredStr($data, 'variant_id'), $scope)) return $this->error('Variant not found', 404); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        return $this->created($this->products->addDigitalAsset($data), 'Digital asset added');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'name' => 'nullable|string',
            'slug' => 'nullable|string',
            'status' => 'nullable|string',
            'description' => 'nullable|string',
            'category_id' => 'nullable|string',
            'vendor_id' => 'nullable|string',
            'version' => 'nullable|integer',
            'min_tier' => 'nullable|string',
            'is_preorder' => 'nullable|boolean',
            'price' => 'nullable|numeric',
            'compare_price' => 'nullable|numeric',
            'price_minor' => 'nullable|integer',
            'compare_price_minor' => 'nullable|integer',
            'stock' => 'nullable|integer',
            'sku' => 'nullable|string',
            'subscription_plan_ids' => 'nullable|array',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            $id = Arr::requiredParam($request, 'id');
            if ($this->productRows->findInScope($id, $scope) === null) return $this->error('Product not found', 404);
            // Variant-level fields (price/stock/sku) ride the same path as
            // bulk edit; silently dropping them made form edits no-op.
            $minorUnit = Currency::minorUnit($scope->currency);
            $variantPatch = [];
            if (is_numeric($data['price'] ?? null)) $variantPatch['price_minor'] = (int) round((float) $data['price'] * (10 ** $minorUnit));
            if (is_numeric($data['compare_price'] ?? null)) $variantPatch['compare_price_minor'] = (int) round((float) $data['compare_price'] * (10 ** $minorUnit));
            if (is_numeric($data['price_minor'] ?? null)) $variantPatch['price_minor'] = (int) $data['price_minor'];
            if (is_numeric($data['compare_price_minor'] ?? null)) $variantPatch['compare_price_minor'] = (int) $data['compare_price_minor'];
            if (is_numeric($data['stock'] ?? null)) $variantPatch['stock'] = (int) $data['stock'];
            unset($data['price'], $data['compare_price'], $data['price_minor'], $data['compare_price_minor'], $data['stock']);
            $sku = array_key_exists('sku', $data) ? trim(is_string($data['sku'] ?? null) ? $data['sku'] : '') : null;
            unset($data['sku']);
            if (($variantPatch['price_minor'] ?? 0) < 0) return $this->error('Price cannot be negative', 422, ['price' => ['Must be zero or greater']]);
            if (($variantPatch['stock'] ?? 0) < 0) return $this->error('Stock cannot be negative', 422, ['stock' => ['Must be zero or greater']]);
            if ($sku !== null && $sku !== '') {
                $variant = \App\Models\ProductVariant::query()->where('product_id', $id)->orderBy('id', 'asc')->first();
                if ($variant !== null && Arr::str(Arr::row($variant), 'sku') !== $sku) {
                    $taken = \App\Models\ProductVariant::query()->where('sku', $sku)->first();
                    if ($taken !== null) return $this->error('SKU is already in use', 422, ['sku' => ['SKU is already in use']]);
                    $variant->update(['sku' => $sku]);
                }
            }
            if ($variantPatch !== []) {
                $result = $this->products->bulkUpdate([$id], $variantPatch);
                foreach ($result['failed'] as $failure) return $this->error($failure['message'], 422);
            }
            $updated = $this->products->update($id, $data);
        }
        catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        catch (CatalogConflict $e) { return $this->error($e->getMessage(), 409, ['version' => [$e->actualVersion]]); }
        catch (\InvalidArgumentException $e) { return $this->error($e->getMessage(), 422); }
        if ($updated === null) {
            return $this->error(Lang::get('commerce.product.not_found'), 404);
        }
        if (array_key_exists('subscription_plan_ids', $data)) {
            if (!is_array($data['subscription_plan_ids'])) return $this->error('subscription_plan_ids must be an array', 422);
            try {
                $this->productRows->syncSubscriptionPlans($id, array_values($data['subscription_plan_ids']));
                $updated['subscription_plan_ids'] = $this->productRows->subscriptionPlanIdsForProduct($id);
            } catch (\InvalidArgumentException $e) {
                return $this->error($e->getMessage(), 422);
            }
        }
        return $this->success($updated, Lang::get('commerce.product.detail'));
    }

    public function destroy(Request $request): Response
    {
        try { $scope = CommerceScope::fromRequest($request); $id = Arr::requiredParam($request, 'id'); if ($this->productRows->findInScope($id, $scope) === null) return $this->error('Product not found', 404); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        $ok = $this->products->delete($id);
        if (!$ok) {
            return $this->error(Lang::get('commerce.product.not_found'), 404);
        }
        return $this->noContent();
    }

    /**
     * Bulk edit (C3): one patch for 1-100 products. Patch fields are the
     * Woo Bulk Edit set Siro can apply server-side: status, vendor_id,
     * min_tier, is_preorder, price_minor, compare_price_minor, stock.
     * Unknown or mistyped patch keys are rejected; per-product failures
     * (missing product, unknown vendor) are reported per id, never
     * aborting the batch. Money stays in minor units end to end.
     */
    public function bulkUpdate(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'ids' => 'required|array',
            'patch' => 'required|array',
        ]);
        $key = $request->header('Idempotency-Key', '');
        if (!is_string($key) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $key) !== 1) return $this->error('A valid Idempotency-Key is required', 422);
        $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '', is_array($data['ids'] ?? null) ? $data['ids'] : []), static fn (string $id): bool => $id !== '')));
        if (count($ids) < 1 || count($ids) > 100) return $this->error('Bulk actions support 1-100 products', 422, ['ids' => ['Provide between 1 and 100 product ids.']]);
        /** @var array<string, mixed> $patch */
        $patch = is_array($data['patch'] ?? null) ? $data['patch'] : [];
        $allowed = ['status', 'vendor_id', 'min_tier', 'is_preorder', 'price_minor', 'compare_price_minor', 'stock'];
        foreach (array_keys($patch) as $field) {
            if (!in_array($field, $allowed, true)) return $this->error("Unknown bulk patch field: {$field}", 422, ['patch' => ["Unknown field: {$field}"]]);
        }
        if ($patch === []) return $this->error('Bulk patch must change at least one field', 422, ['patch' => ['Provide at least one field to update.']]);
        foreach (['price_minor', 'compare_price_minor', 'stock'] as $intField) {
            if (array_key_exists($intField, $patch) && !is_int($patch[$intField])) return $this->error("{$intField} must be an integer in minor units", 422, ['patch' => ["{$intField} must be an integer."]]);
        }
        if (array_key_exists('is_preorder', $patch) && !is_bool($patch['is_preorder'])) return $this->error('is_preorder must be a boolean', 422, ['patch' => ['is_preorder must be a boolean.']]);
        foreach (['status', 'vendor_id', 'min_tier'] as $strField) {
            if (array_key_exists($strField, $patch) && $patch[$strField] !== null && !is_string($patch[$strField])) return $this->error("{$strField} must be a string", 422, ['patch' => ["{$strField} must be a string."]]);
        }
        try { $scope = CommerceScope::fromRequest($request); } catch (CommerceScopeException $e) { return $this->error($e->getMessage(), 400); }
        $inScope = [];
        /** @var array<int, array{id: string, message: string}> $failed */
        $failed = [];
        foreach ($ids as $id) {
            if ($this->productRows->findInScope($id, $scope) === null) $failed[] = ['id' => $id, 'message' => 'Product not found'];
            else $inScope[] = $id;
        }
        try {
            $result = $this->products->bulkUpdate($inScope, $patch);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422, ['patch' => [$e->getMessage()]]);
        }
        $result['failed'] = array_merge($failed, $result['failed']);
        return $this->success($result, 'Bulk product update completed');
    }
}
