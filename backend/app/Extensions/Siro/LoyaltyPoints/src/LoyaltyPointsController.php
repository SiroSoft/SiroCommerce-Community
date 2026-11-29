<?php

declare(strict_types=1);

namespace App\Extensions\Siro\LoyaltyPoints;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/loyalty-points/. */
final class LoyaltyPointsController extends Controller
{
    public function __construct(private readonly LoyaltyPointsService $service = new LoyaltyPointsService())
    {
    }

    // ------------------------------------------------------------ customer

    public function history(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        // GET params live in the query string, not the body (validate() is
        // body-only) — read them with queryInt() like the core controllers.
        $limit = min(max($request->queryInt('limit', 50), 1), 100);
        $offset = max($request->queryInt('offset', 0), 0);
        try {
            $rows = $this->service->history(Arr::requiredStr($customer, 'id'), $limit, $offset);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
        return $this->success(['history' => $rows], 'Loyalty history');
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicSettings($scope), 'Loyalty public settings');
    }

    public function burn(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'cart_id' => 'required|string|max:64',
            'points' => 'required|integer|min:1',
        ]);
        try {
            // The cart token proves the shopper holds an unclaimed (guest)
            // cart: platform carts carry no customer_id until place time.
            $cartToken = $request->header('x-cart-token', '');
            $redemption = $this->service->burn($scope, Arr::requiredStr($customer, 'id'), Arr::requiredStr($data, 'cart_id'), Arr::requiredInt($data, 'points'), is_string($cartToken) && $cartToken !== '' ? $cartToken : null);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] burn failed: ' . $exception->getMessage());
            return $this->error('Points burn failed', 422);
        }
        return $this->created($redemption, 'Points burn reserved');
    }

    public function voidBurn(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate(['coupon_code' => 'required|string|max:64']);
        try {
            $redemption = $this->service->voidBurn($scope, Arr::requiredStr($customer, 'id'), Arr::requiredStr($data, 'coupon_code'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] burn void failed: ' . $exception->getMessage());
            return $this->error('Points burn could not be voided', 422);
        }
        return $this->success($redemption, 'Points burn voided');
    }

    public function consume(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'order_id' => 'required|string|max:64',
            'coupon_code' => 'required|string|max:64',
        ]);
        try {
            $redemption = $this->service->consume($scope, Arr::requiredStr($customer, 'id'), Arr::requiredStr($data, 'order_id'), Arr::requiredStr($data, 'coupon_code'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 404);
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] consume failed: ' . $exception->getMessage());
            return $this->error('Points burn could not be consumed', 422);
        }
        return $this->success($redemption, 'Points burn consumed');
    }

    // ------------------------------------------------------------ admin

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'Loyalty overview');
    }

    public function redemptions(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $rawState = $request->query('state');
        $state = is_string($rawState) ? $rawState : null;
        if ($state !== null && !in_array($state, ['reserved', 'consumed', 'voided', 'expired'], true)) {
            return $this->error('Unknown redemption state', 422);
        }
        return $this->success($this->service->redemptionsTable($scope, $state), 'Burn redemptions');
    }

    public function getSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + [
            'earn_rate' => '1 point per 100 minor spent — set by core (see W0-3b)',
        ], 'Loyalty settings');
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
            'points_value_minor' => 'nullable|integer',
            'min_burn_points' => 'nullable|integer',
            'max_burn_points_per_order' => 'nullable|integer',
            'burn_coupon_valid_days' => 'nullable|integer',
            'auto_accrual_enabled' => 'nullable|integer',
            'burn_enabled' => 'nullable|integer',
            'active' => 'nullable|integer',
        ]);
        $input = array_filter($data, static fn (mixed $value): bool => $value !== null);
        // Unknown keys (incl. any earn-rate key) must be rejected, not
        // silently ignored — the validator above only whitelists known
        // fields, so check the raw body for anything extra.
        $raw = $request->body();
        foreach (array_keys($raw) as $key) {
            if (!array_key_exists($key, $data)) {
                return $this->error("Unknown loyalty setting: {$key}", 422);
            }
        }
        try {
            $settings = $this->service->saveSettings($scope, $input);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($settings, 'Loyalty settings updated');
    }

    // ------------------------------------------------------------ helpers

    /** @return array<string, mixed>|null */
    private function accountCustomer(Request $request): ?array
    {
        $user = $request->user();
        return $this->service->customerForUser(is_array($user) ? $user : null);
    }
}
