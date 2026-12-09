<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CustomerWallet;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer for siro/customer-wallet. Served under
 * /api/ext/siro/customer-wallet/.
 *
 * Authz shape:
 * - customer routes ('auth'): the wallet is always resolved from the
 *   signed-in user; no customer_id parameter is accepted, so one
 *   customer can never read or spend another's wallet.
 * - admin routes ('cap:customer-wallet:manage'): staff money movements
 *   require an Idempotency-Key header and a reason; both are recorded
 *   on the immutable ledger entry.
 */
final class CustomerWalletController extends Controller
{
    public function __construct(private readonly CustomerWalletService $service = new CustomerWalletService())
    {
    }

    // ------------------------------------------------------------ customer

    public function myWallet(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) {
            return $this->error('Not found', 404);
        }
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $limit = min(max($request->queryInt('limit', 50), 1), 100);
        $offset = max($request->queryInt('offset', 0), 0);
        return $this->success(
            $this->service->myWallet($scope, Arr::requiredStr($customer, 'id'), $limit, $offset),
            'Customer wallet'
        );
    }

    public function publicSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->publicSettings($scope), 'Customer wallet settings');
    }

    public function selection(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) {
            return $this->error('Not found', 404);
        }
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $cartId = $request->query('cart_id');
        // Header first: cart tokens must not ride in URLs/logs. The
        // query form stays accepted for older storefront builds.
        $cartToken = $request->header('x-cart-token', '');
        if (!is_string($cartToken) || $cartToken === '') {
            $cartToken = $request->query('cart_token');
        }
        if (!is_string($cartId) || $cartId === '') {
            return $this->error('cart_id is required', 422);
        }
        try {
            $selection = $this->service->selection(
                $scope,
                Arr::requiredStr($customer, 'id'),
                $cartId,
                is_string($cartToken) && $cartToken !== '' ? $cartToken : null
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(['selection' => $selection], 'Wallet selection');
    }

    public function select(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) {
            return $this->error('Not found', 404);
        }
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'cart_id' => 'required|string|max:64',
            'amount_minor' => 'required|integer|min:1',
        ]);
        try {
            $selection = $this->service->selectTender(
                $scope,
                Arr::requiredStr($customer, 'id'),
                Arr::requiredStr($data, 'cart_id'),
                $this->cartToken($request),
                Arr::requiredInt($data, 'amount_minor')
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        return $this->success($selection, 'Wallet amount selected');
    }

    public function release(Request $request): Response
    {
        $customer = $this->accountCustomer($request);
        if ($customer === null) {
            return $this->error('Not found', 404);
        }
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate(['cart_id' => 'required|string|max:64']);
        try {
            $result = $this->service->releaseTender(
                $scope,
                Arr::requiredStr($customer, 'id'),
                Arr::requiredStr($data, 'cart_id'),
                $this->cartToken($request)
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($result, 'Wallet selection released');
    }

    /**
     * Customer self top-up is intentionally NOT faked: there is no
     * generic payment-link flow to charge a card for stored value yet,
     * so this refuses clearly instead of crediting unpaid money.
     * Admin credit and refund returns are the funded paths today.
     */
    public function topup(Request $request): Response
    {
        unset($request);
        return $this->error(
            'Customer wallet top-up by card is not available yet. '
            . 'Wallet balance can be added by the store or returned from refunds.',
            422
        );
    }

    // ------------------------------------------------------------ admin

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Customer wallet settings');
    }

    public function updateSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'allow_partial' => 'nullable',
        ]);
        try {
            return $this->success($this->service->saveSettings($scope, $data), 'Customer wallet settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function overview(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $overview = $this->service->overview($scope);
        return $this->success($overview + ['table' => $this->overviewTable($overview)], 'Customer wallet overview');
    }

    public function wallets(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $search = $request->query('search');
        $result = $this->service->adminWallets(
            $scope,
            is_string($search) ? $search : '',
            min(max($request->queryInt('limit', 50), 1), 100),
            max($request->queryInt('offset', 0), 0)
        );
        return $this->success($result + ['table' => $this->walletsTable($result)], 'Customer wallets');
    }

    public function wallet(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $id = $request->param('id', '');
        try {
            $result = $this->service->adminWallet(
                $scope,
                is_string($id) ? $id : '',
                min(max($request->queryInt('limit', 50), 1), 100),
                max($request->queryInt('offset', 0), 0)
            );
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
        return $this->success($result + ['table' => $this->entriesTable($result)], 'Customer wallet');
    }

    public function credit(Request $request): Response
    {
        return $this->adminMove($request, false);
    }

    public function adjust(Request $request): Response
    {
        return $this->adminMove($request, true);
    }

    private function adminMove(Request $request, bool $signed): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $key = $request->header('Idempotency-Key', '');
        if (!is_string($key) || trim($key) === '') {
            return $this->error('Idempotency-Key header is required for wallet money movements', 422);
        }
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'customer_id' => 'required|string|max:191',
            'currency' => 'required|string|max:3',
            'amount_minor' => 'required|integer',
            'reason' => 'required|string|max:255',
        ]);
        try {
            $entry = $signed
                ? $this->service->adminAdjust(
                    $scope,
                    Arr::requiredStr($data, 'customer_id'),
                    Arr::requiredStr($data, 'currency'),
                    Arr::requiredInt($data, 'amount_minor'),
                    $key,
                    $this->actor($request),
                    Arr::requiredStr($data, 'reason')
                )
                : $this->service->adminCredit(
                    $scope,
                    Arr::requiredStr($data, 'customer_id'),
                    Arr::requiredStr($data, 'currency'),
                    Arr::requiredInt($data, 'amount_minor'),
                    $key,
                    $this->actor($request),
                    Arr::requiredStr($data, 'reason')
                );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        return $this->created($entry, $signed ? 'Wallet adjusted' : 'Wallet credited');
    }

    // ------------------------------------------------------------ helpers

    /** @return array<string, mixed>|null */
    private function accountCustomer(Request $request): ?array
    {
        $user = $request->user();
        return $this->service->customerForUser(is_array($user) ? Arr::row($user) : null);
    }

    private function cartToken(Request $request): ?string
    {
        $token = $request->header('x-cart-token', '');
        return is_string($token) && $token !== '' ? $token : null;
    }

    private function actor(Request $request): string
    {
        $user = $request->user();
        if (is_array($user)) {
            foreach (['email', 'name', 'id'] as $key) {
                $value = $user[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    return $value;
                }
                if (is_int($value)) {
                    return (string) $value;
                }
            }
        }
        return 'admin';
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    // ------------------------------------------------------------ admin tables

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        return [
            'columns' => [
                ['key' => 'enabled', 'label' => 'Enabled'],
                ['key' => 'allow_partial', 'label' => 'Partial payment'],
            ],
            'rows' => [[
                'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
                'allow_partial' => ($settings['allow_partial'] ?? false) === true ? 'Allowed' : 'Full balance only',
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $overview
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function overviewTable(array $overview): array
    {
        $rows = [];
        $totals = is_array($overview['totals'] ?? null) ? $overview['totals'] : [];
        foreach ($totals as $total) {
            if (!is_array($total)) {
                continue;
            }
            $rows[] = [
                'currency' => $this->cell($total['currency'] ?? null),
                'wallets' => $this->cell($total['wallets'] ?? null),
                'liability' => $this->cell($total['liability_minor'] ?? null),
            ];
        }
        return [
            'columns' => [
                ['key' => 'currency', 'label' => 'Currency'],
                ['key' => 'wallets', 'label' => 'Wallets'],
                ['key' => 'liability', 'label' => 'Outstanding balance (minor)'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function walletsTable(array $result): array
    {
        $rows = [];
        $wallets = is_array($result['wallets'] ?? null) ? $result['wallets'] : [];
        foreach ($wallets as $wallet) {
            if (!is_array($wallet)) {
                continue;
            }
            $rows[] = [
                'customer' => $this->cell($wallet['customer_id'] ?? null),
                'currency' => $this->cell($wallet['currency'] ?? null),
                'balance' => $this->cell($wallet['balance_minor'] ?? null),
                'updated' => $this->cell($wallet['updated_at'] ?? null),
            ];
        }
        return [
            'columns' => [
                ['key' => 'customer', 'label' => 'Customer'],
                ['key' => 'currency', 'label' => 'Currency'],
                ['key' => 'balance', 'label' => 'Balance (minor)'],
                ['key' => 'updated', 'label' => 'Updated'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function entriesTable(array $result): array
    {
        $rows = [];
        $entries = is_array($result['entries'] ?? null) ? $result['entries'] : [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rows[] = [
                'created' => $this->cell($entry['created_at'] ?? null),
                'kind' => $this->cell($entry['kind'] ?? null),
                'delta' => $this->cell($entry['delta_minor'] ?? null),
                'balance_after' => $this->cell($entry['balance_after_minor'] ?? null),
                'reason' => $this->cell($entry['reason'] ?? null),
            ];
        }
        return [
            'columns' => [
                ['key' => 'created', 'label' => 'Created'],
                ['key' => 'kind', 'label' => 'Kind'],
                ['key' => 'delta', 'label' => 'Delta (minor)'],
                ['key' => 'balance_after', 'label' => 'Balance after (minor)'],
                ['key' => 'reason', 'label' => 'Reason'],
            ],
            'rows' => $rows,
        ];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
