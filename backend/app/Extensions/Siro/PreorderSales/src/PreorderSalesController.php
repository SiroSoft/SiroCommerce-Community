<?php

declare(strict_types=1);

namespace App\Extensions\Siro\PreorderSales;

use App\Modules\Customer\Application\CustomerCommerceService;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use App\Support\Skeleton;
use Siro\Core\Container;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/preorder-sales/. */
final class PreorderSalesController extends Controller
{
    public function __construct(private readonly PreorderSalesService $service = new PreorderSalesService())
    {
    }

    // ------------------------------------------------------------ public

    public function windows(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $productId = trim($request->queryString('product_id'));
        if ($productId === '') return $this->error('product_id is required', 422);
        return $this->success($this->service->windowsForProduct($scope, $productId), 'Pre-order windows');
    }

    public function addToCart(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'variant_id' => 'required|string',
            'qty' => 'nullable|integer',
            'cart_id' => 'nullable|string',
            'cart_token' => 'nullable|string',
            'customer_id' => 'nullable|string',
        ]);
        try {
            $result = $this->service->addToCart($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'not authorized')) return $this->error($exception->getMessage(), 401);
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($result, 'Pre-order added to cart');
    }

    public function cart(Request $request): Response
    {
        $cartId = $request->param('cart_id');
        $cartId = is_string($cartId) ? $cartId : '';
        if ($cartId === '') return $this->error('cart_id is required', 422);
        $token = $request->queryString('token');
        if ($token === '') $token = $request->header('X-Cart-Token', '') ?? '';
        try {
            $result = $this->service->cartPreorders($cartId, $token === '' ? null : $token);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 401);
        }
        return $this->success($result, 'Pre-order cart lines');
    }

    public function myPreorders(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        return $this->success($this->service->myPreorders(Arr::requiredStr($customer, 'id')), 'My pre-orders');
    }

    public function orderStatus(Request $request): Response
    {
        $orderId = trim($request->queryString('order_id'));
        if ($orderId === '') $orderId = trim($request->queryString('order'));
        if ($orderId === '') return $this->error('order_id is required', 422);
        $token = (string) ($request->header('X-Order-Token', '') ?? '');
        if ($token === '') $token = trim($request->queryString('guest_token'));
        // A signed-in customer may also own the order; resolve them the
        // same way core does (user email -> customer profile).
        $customerId = null;
        $customer = $this->accountCustomer($request);
        if ($customer !== null) $customerId = Arr::str($customer, 'id');
        try {
            $result = $this->service->orderPreorders($orderId, $token === '' ? null : $token, $customerId);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
        return $this->success($result, 'Order pre-orders');
    }

    // ------------------------------------------------------------ admin

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'Preorder overview');
    }

    public function queue(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $filters */
        $filters = [
            'state' => $request->queryString('state'),
            'variant_id' => $request->queryString('variant_id'),
        ];
        return $this->success($this->service->queueTable($scope, $filters), 'Preorder queue');
    }

    public function windowsAdmin(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->windowsTable($scope), 'Preorder windows');
    }

    public function dateHistory(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->dateHistoryTable($scope), 'Date history');
    }

    public function allocationLog(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->allocationLogTable($scope), 'Allocation log');
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->settings($scope), 'Pre-order settings');
    }

    public function updateSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'allow_mixed_cart' => 'nullable',
            'notify_on_date_change' => 'nullable',
        ]);
        try {
            $settings = $this->service->saveSettings($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($settings, 'Pre-order settings saved');
    }

    public function createWindow(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'product_id' => 'required|string',
            'variant_id' => 'required|string',
            'expected_date' => 'nullable|string',
            'expected_note' => 'nullable|string',
            'max_qty' => 'nullable|integer',
        ]);
        try {
            $row = $this->service->createWindow($scope, $data, $this->actor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] create window failed: ' . $exception->getMessage());
            return $this->error('Pre-order window could not be created', 422);
        }
        return $this->success($row, 'Pre-order window created');
    }

    public function updateWindow(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Window id is required', 422);
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'expected_note' => 'nullable|string',
            'max_qty' => 'nullable|integer',
            'expected_date' => 'nullable|string',
            'status' => 'nullable|string',
        ]);
        try {
            $row = $this->service->updateWindow($scope, $id, $data, $this->actor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] update window failed: ' . $exception->getMessage());
            return $this->error('Pre-order window could not be updated', 422);
        }
        return $this->success($row, 'Pre-order window updated');
    }

    public function changeDatePreview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Window id is required', 422);
        /** @var array<string, mixed> $data */
        $data = $request->validate(['expected_date' => 'nullable|string']);
        try {
            $preview = $this->service->changeDatePreview($scope, $id, Arr::nullableStr($data, 'expected_date'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($preview, 'Date-change preview');
    }

    public function changeDate(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Window id is required', 422);
        /** @var array<string, mixed> $data */
        $data = $request->validate(['expected_date' => 'nullable|string']);
        try {
            $row = $this->service->changeDate($scope, $id, Arr::nullableStr($data, 'expected_date'), $this->actor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] change date failed: ' . $exception->getMessage());
            return $this->error('Expected date could not be changed', 422);
        }
        return $this->success($row, 'Expected date changed');
    }

    public function closeWindow(Request $request): Response
    {
        return $this->setWindowStatus($request, 'closed', 'Pre-order window closed');
    }

    public function reopenWindow(Request $request): Response
    {
        return $this->setWindowStatus($request, 'open', 'Pre-order window reopened');
    }

    private function setWindowStatus(Request $request, string $status, string $message): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Window id is required', 422);
        try {
            $row = $status === 'closed'
                ? $this->service->closeWindow($scope, $id, $this->actor($request))
                : $this->service->reopenWindow($scope, $id, $this->actor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($row, $message);
    }

    public function allocate(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Queue id is required', 422);
        /** @var array<string, mixed> $data */
        $data = $request->validate(['reason' => 'required|string']);
        try {
            $row = $this->service->manualAllocate($scope, $id, $this->actor($request), Arr::str($data, 'reason'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] manual allocate failed: ' . $exception->getMessage());
            return $this->error('Pre-order could not be allocated', 422);
        }
        return $this->success($row, 'Pre-order allocated');
    }

    public function cancel(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Queue id is required', 422);
        /** @var array<string, mixed> $data */
        $data = $request->validate(['reason' => 'required|string']);
        try {
            $row = $this->service->cancelQueueRow($scope, $id, $this->actor($request), Arr::str($data, 'reason'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[preorder-sales] cancel failed: ' . $exception->getMessage());
            return $this->error('Pre-order could not be cancelled', 422);
        }
        return $this->success($row, 'Pre-order cancelled');
    }

    public function runAllocation(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->runAllocation($scope), 'Allocation scan finished');
    }

    // ------------------------------------------------------------ helpers

    private function routeId(Request $request): string
    {
        $raw = $request->param('id');
        return is_string($raw) ? $raw : '';
    }

    private function actor(Request $request): string
    {
        $user = $request->user();
        if (is_array($user) && array_key_exists('email', $user) && is_string($user['email']) && $user['email'] !== '') return $user['email'];
        return 'admin';
    }

    /**
     * Resolve the signed-in customer the core way (user email ->
     * customer profile). Reads only — unlike core, a missing profile
     * stays missing (a read never provisions a customer).
     *
     * B-02 (third leg): `order-status` is a PUBLIC route (guest-visible
     * via token), so the auth middleware never runs and
     * `$request->user()` is null even when the storefront sends the
     * member JWT — which it does (see PreorderOrderStatus.tsx). Resolve
     * the bearer best-effort via the platform's
     * `Skeleton::optionalUser()` instead; guests (no/invalid token)
     * still resolve to null and fall through to the guest token.
     * @return array<string, mixed>|null
     */
    private function accountCustomer(Request $request): ?array
    {
        $user = Skeleton::optionalUser($request);
        $email = is_array($user) && is_string($user['email'] ?? null) ? (string) $user['email'] : '';
        if ($email === '') return null;
        try {
            $commerce = Container::getInstance()->make(CustomerCommerceService::class);
            if (!$commerce instanceof CustomerCommerceService) return null;
            return $commerce->customerForEmail($email);
        } catch (\Throwable) {
            return null;
        }
    }
}
