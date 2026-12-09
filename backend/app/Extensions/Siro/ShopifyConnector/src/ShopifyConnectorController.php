<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer for siro/shopify-connector. Admin routes require the
 * shopify-connector:manage capability; the webhook route is public and
 * HMAC-verified in the service (Shopify cannot send auth headers).
 */
final class ShopifyConnectorController extends Controller
{
    public function __construct(private readonly ShopifyConnectorService $service = new ShopifyConnectorService())
    {
    }

    public function accounts(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $result = $this->service->accounts($scope);
        return $this->success($result + ['table' => $this->accountsTable($result['accounts'])], 'Shopify accounts');
    }

    public function createAccount(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'name' => 'nullable|string',
            'provider' => 'nullable|string',
            'shop_domain' => 'nullable|string',
            'access_token' => 'nullable|string',
            'webhook_secret' => 'nullable|string',
            'api_version' => 'nullable|string',
            'currency' => 'nullable|string',
            'locale' => 'nullable|string',
            'remote_location_id' => 'nullable|string',
            'inventory_buffer' => 'nullable|integer',
            'rate_budget_per_min' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
            'sync_products' => 'nullable|boolean',
            'sync_inventory' => 'nullable|boolean',
            'sync_orders' => 'nullable|boolean',
            'publish_products' => 'nullable|boolean',
        ]);
        return $this->guard(fn (): array => $this->service->createAccount($scope, $data), 'Shopify account connected');
    }

    public function updateAccount(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'name' => 'nullable|string',
            'provider' => 'nullable|string',
            'shop_domain' => 'nullable|string',
            'access_token' => 'nullable|string',
            'webhook_secret' => 'nullable|string',
            'api_version' => 'nullable|string',
            'currency' => 'nullable|string',
            'locale' => 'nullable|string',
            'remote_location_id' => 'nullable|string',
            'inventory_buffer' => 'nullable|integer',
            'rate_budget_per_min' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
            'sync_products' => 'nullable|boolean',
            'sync_inventory' => 'nullable|boolean',
            'sync_orders' => 'nullable|boolean',
            'publish_products' => 'nullable|boolean',
        ]);
        return $this->guard(
            fn (): array => $this->service->updateAccount($scope, Arr::requiredParam($request, 'id'), $data),
            'Shopify account saved'
        );
    }

    public function deleteAccount(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->deleteAccount($scope, Arr::requiredParam($request, 'id')),
            'Shopify account disconnected'
        );
    }

    public function testConnection(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->testConnection($scope, Arr::requiredParam($request, 'id')),
            'Shopify connection tested'
        );
    }

    public function registerWebhooks(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $body */
        $body = $request->validate(['callback_url' => 'required|string']);
        return $this->guard(
            fn (): array => $this->service->registerWebhooks($scope, Arr::requiredParam($request, 'id'), Arr::str($body, 'callback_url')),
            'Shopify webhooks registered'
        );
    }

    public function health(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->health($scope, Arr::requiredParam($request, 'id')),
            'Shopify sync health'
        );
    }

    public function syncLog(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->syncLog($scope, Arr::requiredParam($request, 'id'), $this->stringQuery($request, 'status'), $this->intQuery($request, 'limit', 50), $this->intQuery($request, 'offset', 0)),
            'Shopify sync log'
        );
    }

    public function jobs(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->jobs($scope, Arr::requiredParam($request, 'id'), $this->stringQuery($request, 'status'), $this->intQuery($request, 'limit', 50), $this->intQuery($request, 'offset', 0)),
            'Shopify sync jobs'
        );
    }

    public function retryJob(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $body */
        $body = $request->validate(['job_id' => 'required|string']);
        return $this->guard(
            fn (): array => $this->service->retryJob($scope, Arr::requiredParam($request, 'id'), Arr::str($body, 'job_id')),
            'Sync job re-queued'
        );
    }

    public function mappings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->mappings($scope, Arr::requiredParam($request, 'id'), $this->stringQuery($request, 'entity_type'), $this->intQuery($request, 'limit', 100), $this->intQuery($request, 'offset', 0)),
            'Shopify entity mappings'
        );
    }

    public function categoryMappings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->categoryMappings($scope, Arr::requiredParam($request, 'id')),
            'Shopify category mappings'
        );
    }

    public function saveCategoryMapping(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $body */
        $body = $request->validate(['category_id' => 'required|string', 'shopify_product_type' => 'nullable|string']);
        return $this->guard(
            fn (): array => $this->service->saveCategoryMapping($scope, Arr::requiredParam($request, 'id'), Arr::str($body, 'category_id'), Arr::str($body, 'shopify_product_type')),
            'Category mapping saved'
        );
    }

    public function orderImports(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->orderImports($scope, Arr::requiredParam($request, 'id'), $this->intQuery($request, 'limit', 50), $this->intQuery($request, 'offset', 0)),
            'Imported Shopify orders'
        );
    }

    public function enqueueSync(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $body */
        $body = $request->validate(['type' => 'required|string', 'entity_id' => 'nullable|string']);
        return $this->guard(
            fn (): array => $this->service->enqueueSync($scope, Arr::requiredParam($request, 'id'), Arr::str($body, 'type'), Arr::str($body, 'entity_id')),
            'Sync queued'
        );
    }

    public function processQueue(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->processQueue($scope, $this->intQuery($request, 'limit', 50)),
            'Sync queue processed'
        );
    }

    public function simulateOrder(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->guard(
            fn (): array => $this->service->simulateOrder($scope, Arr::requiredParam($request, 'id')),
            'Sandbox order simulated'
        );
    }

    public function pushFulfillment(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $body */
        $body = $request->validate([
            'local_order_id' => 'required|string',
            'tracking_number' => 'nullable|string',
            'carrier' => 'nullable|string',
            'tracking_url' => 'nullable|string',
        ]);
        return $this->guard(
            fn (): array => $this->service->pushFulfillment(
                $scope,
                Arr::requiredParam($request, 'id'),
                Arr::str($body, 'local_order_id'),
                Arr::str($body, 'tracking_number'),
                Arr::str($body, 'carrier'),
                Arr::str($body, 'tracking_url')
            ),
            'Fulfillment pushed to Shopify'
        );
    }

    /** Public Shopify webhook: HMAC-verified + replay-deduped in the service. */
    public function webhook(Request $request): Response
    {
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        $headers = [];
        foreach ($request->headers() as $name => $value) {
            $headers[strtolower((string) $name)] = (string) $value;
        }
        try {
            return $this->success($this->service->handleWebhook($rawBody, $headers), 'Shopify webhook handled');
        } catch (\DomainException $exception) {
            return $this->error($exception->getMessage(), 401);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    // -- helpers -------------------------------------------------------------------

    /** @param \Closure(): array<string, mixed> $action */
    private function guard(\Closure $action, string $message): Response
    {
        try {
            return $this->success($action(), $message);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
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

    private function intQuery(Request $request, string $key, int $default): int
    {
        $value = $request->query($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    private function stringQuery(Request $request, string $key): string
    {
        $value = $request->query($key);
        return is_string($value) ? substr(trim($value), 0, 32) : '';
    }

    /**
     * @param list<array<string, mixed>> $accounts
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function accountsTable(array $accounts): array
    {
        $columns = [
            ['key' => 'shop_domain', 'label' => 'Shop'],
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'last_sync_at', 'label' => 'Last sync'],
        ];
        $rows = [];
        foreach ($accounts as $account) {
            $rows[] = [
                'shop_domain' => $this->cell($account['shop_domain'] ?? null),
                'provider' => $this->cell($account['provider'] ?? null),
                'status' => $this->cell($account['status'] ?? null),
                'enabled' => ($account['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
                'last_sync_at' => $this->cell($account['last_sync_at'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
