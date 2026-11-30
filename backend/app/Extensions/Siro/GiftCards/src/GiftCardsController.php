<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GiftCards;

use App\Modules\Customer\Application\CustomerCommerceService;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use App\Support\Skeleton;
use Siro\Core\Container;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/gift-cards/. */
final class GiftCardsController extends Controller
{
    public function __construct(private readonly GiftCardsService $service = new GiftCardsService())
    {
    }

    // ------------------------------------------------------------ public

    public function productStatus(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $productId = trim($request->queryString('product_id'));
        if ($productId === '') return $this->error('product_id is required', 422);
        return $this->success($this->service->productStatus($scope, $productId), 'Gift card product status');
    }

    public function createIntent(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'variant_id' => 'required|string',
            'recipient_name' => 'nullable|string',
            'recipient_email' => 'required|string',
            'message' => 'nullable|string',
            'deliver_at' => 'nullable|string',
            'cart_id' => 'nullable|string',
            'cart_token' => 'nullable|string',
            'buyer_email' => 'nullable|string',
        ]);
        try {
            $result = $this->service->createIntent($scope, $data, $this->sessionHash($request));
        } catch (GiftCardsRateLimited $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'not authorized')) return $this->error($exception->getMessage(), 401);
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($result, 'Gift card intent saved');
    }

    public function updateIntent(Request $request): Response
    {
        $cartId = trim($request->queryString('cart_id'));
        if ($cartId === '') return $this->error('cart_id is required', 422);
        $token = $request->queryString('token');
        if ($token === '') $token = $request->header('X-Cart-Token', '') ?? '';
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'variant_id' => 'required|string',
            'recipient_name' => 'nullable|string',
            'recipient_email' => 'required|string',
            'message' => 'nullable|string',
        ]);
        try {
            $result = $this->service->updateIntent($cartId, $token === '' ? null : $token, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'not authorized')) return $this->error($exception->getMessage(), 401);
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($result, 'Gift card recipient updated');
    }

    public function deleteIntent(Request $request): Response
    {
        $cartId = trim($request->queryString('cart_id'));
        if ($cartId === '') return $this->error('cart_id is required', 422);
        $token = $request->queryString('token');
        if ($token === '') $token = $request->header('X-Cart-Token', '') ?? '';
        /** @var array<string, mixed> $data */
        $data = $request->validate(['variant_id' => 'required|string']);
        try {
            $this->service->deleteIntent($cartId, $token === '' ? null : $token, Arr::str($data, 'variant_id'));
        } catch (\RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'not authorized')) return $this->error($exception->getMessage(), 401);
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['cart_id' => $cartId], 'Gift card intent removed');
    }

    public function cart(Request $request): Response
    {
        $cartId = $request->param('cart_id');
        $cartId = is_string($cartId) ? $cartId : '';
        if ($cartId === '') return $this->error('cart_id is required', 422);
        $token = $request->queryString('token');
        if ($token === '') $token = $request->header('X-Cart-Token', '') ?? '';
        try {
            $result = $this->service->cartGiftCards($cartId, $token === '' ? null : $token);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 401);
        }
        return $this->success($result, 'Gift card cart lines');
    }

    public function myGiftCards(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        return $this->success($this->service->myGiftCards(Arr::requiredStr($customer, 'id')), 'My gift cards');
    }

    public function cardBalance(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        $id = $request->param('id');
        $id = is_string($id) ? $id : '';
        if ($id === '') return $this->error('Gift card id is required', 422);
        $balance = $this->service->cardBalance(Arr::requiredStr($customer, 'id'), $id);
        if ($balance === null) return $this->error('Not found', 404);
        return $this->success($balance, 'Gift card balance');
    }

    public function resend(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        $id = $request->param('id');
        $id = is_string($id) ? $id : '';
        if ($id === '') return $this->error('Gift card id is required', 422);
        try {
            $this->service->resend(Arr::requiredStr($customer, 'id'), $id);
        } catch (GiftCardsRateLimited $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['id' => $id], 'Gift card delivery resent');
    }

    public function orderStatus(Request $request): Response
    {
        $orderId = trim($request->queryString('order_id'));
        if ($orderId === '') $orderId = trim($request->queryString('order'));
        if ($orderId === '') return $this->error('order_id is required', 422);
        $token = (string) ($request->header('X-Order-Token', '') ?? '');
        if ($token === '') $token = trim($request->queryString('guest_token'));
        $customerId = null;
        $customer = $this->accountCustomer($request);
        if ($customer !== null) $customerId = Arr::str($customer, 'id');
        try {
            $result = $this->service->orderGiftCards($orderId, $token === '' ? null : $token, $customerId);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
        return $this->success($result, 'Order gift cards');
    }

    // ------------------------------------------------------------ admin

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'Gift cards overview');
    }

    public function cards(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $filters */
        $filters = ['status' => $request->queryString('status')];
        return $this->success($this->service->cardsTable($scope, $filters), 'Gift cards');
    }

    public function deliveries(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->deliveriesTable($scope), 'Gift card deliveries');
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->settingsAdmin($scope), 'Gift card settings');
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
            'product_ids' => 'nullable',
            'min_amount_minor' => 'nullable',
            'max_amount_minor' => 'nullable',
            'max_units_per_line' => 'nullable',
            'default_expiry_months' => 'nullable',
            'max_purchases_per_buyer_per_day' => 'nullable',
            'max_purchases_per_session_per_hour' => 'nullable',
        ]);
        try {
            $settings = $this->service->saveSettings($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($settings, 'Gift card settings saved');
    }

    public function voidCard(Request $request): Response
    {
        $id = $request->param('id');
        $id = is_string($id) ? $id : '';
        if ($id === '') return $this->error('Gift card id is required', 422);
        try {
            $this->service->adminVoid($id);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['id' => $id], 'Gift card voided');
    }

    public function resendDelivery(Request $request): Response
    {
        $id = $request->param('id');
        $id = is_string($id) ? $id : '';
        if ($id === '') return $this->error('Delivery id is required', 422);
        try {
            $this->service->adminResend($id);
        } catch (GiftCardsRateLimited $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['id' => $id], 'Gift card delivery resent');
    }

    public function reissue(Request $request): Response
    {
        $id = $request->param('id');
        $id = is_string($id) ? $id : '';
        if ($id === '') return $this->error('Gift card id is required', 422);
        try {
            $this->service->reissueRow($id);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['id' => $id], 'Gift card re-issued');
    }

    // ------------------------------------------------------------ helpers

    /**
     * Velocity session hash (§3.1.6d): sha256 of the client IP — never
     * a raw IP in the table. Per session/IP, as specced.
     */
    private function sessionHash(Request $request): string
    {
        return hash('sha256', $request->ip());
    }

    /**
     * Resolve the signed-in customer the core way (user email ->
     * customer profile). Reads only — a missing profile stays missing.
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
