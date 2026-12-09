<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Shared HTTP surface for feed channel plugins:
 *   GET  admin/settings     cap:<channel>:manage
 *   PUT  admin/settings     cap:<channel>:manage
 *   GET  admin/diagnostics  cap:<channel>:manage
 *   GET  admin/mappings     cap:<channel>:manage
 *   PUT  admin/mappings     cap:<channel>:manage
 *   GET  feed (+ feed.xml alias)  public, throttled, scope via query params
 * The public feed carries only data the storefront already publishes
 * (title, price, image, availability) and only when the merchant
 * enabled the feed for that scope.
 */
abstract class AbstractProductFeedController extends Controller
{
    abstract protected function feedService(): AbstractProductFeedService;

    abstract protected function channelLabel(): string;

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->feedService()->settings($scope), $this->channelLabel() . ' feed settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'storefront_base_url' => 'nullable|string',
            'external_account_id' => 'nullable|string',
            'target_country' => 'nullable|string',
            'additional_targets' => 'nullable|array',
            'default_brand' => 'nullable|string',
            'default_channel_category' => 'nullable|string',
            'condition' => 'nullable|string',
            'include_out_of_stock' => 'nullable',
            'include_variants' => 'nullable',
            'max_items' => 'nullable',
            'shipping_price_minor' => 'nullable',
            'shipping_country' => 'nullable|string',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->feedService()->saveSettings($scope, $data), $this->channelLabel() . ' feed settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function diagnostics(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->feedService()->diagnostics(
                    $scope,
                    $this->queryString($request, 'target_locale'),
                    $this->queryString($request, 'target_currency'),
                    $this->queryString($request, 'country'),
                ),
                $this->channelLabel() . ' feed diagnostics',
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function mappings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->feedService()->adminMappings($scope), $this->channelLabel() . ' feed mappings');
    }

    public function updateMappings(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'category_mappings' => 'nullable|array',
            'identifiers' => 'nullable|array',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $categoryMappings = $data['category_mappings'] ?? [];
        $identifiers = $data['identifiers'] ?? [];
        if (!is_array($categoryMappings) || !is_array($identifiers)) {
            return $this->error('category_mappings and identifiers must be lists', 422);
        }
        try {
            $result = $this->feedService()->saveMappings(
                $scope,
                $this->listOfRows($categoryMappings),
                $this->listOfRows($identifiers),
            );
            return $this->success($result + $this->feedService()->adminMappings($scope), $this->channelLabel() . ' feed mappings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function feed(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->feedService()->feed(
                $scope,
                $this->queryString($request, 'locale'),
                $this->queryString($request, 'currency'),
                $this->queryString($request, 'country'),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($result === null) {
            return $this->error($this->channelLabel() . ' feed is not enabled for this scope', 404);
        }
        return Response::raw($result['xml'], 'application/xml; charset=UTF-8')
            ->header('X-Feed-Item-Count', (string) $result['item_count'])
            ->header('X-Feed-Error-Count', (string) $result['error_count'])
            ->header('Cache-Control', 'public, max-age=300');
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<array<string, mixed>>
     */
    private function listOfRows(array $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('each mapping must be an object');
            }
            $clean = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $clean[$key] = $value;
                }
            }
            $list[] = $clean;
        }
        return $list;
    }
}
