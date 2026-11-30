<?php

declare(strict_types=1);

namespace App\Extensions\Siro\WishlistSharing;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate -> service. Served under
 * /api/ext/siro/wishlist-sharing/.
 *
 * Owner identity is the session user id — the same identity core's
 * `WishlistController::customerId()` uses — never a request-supplied id,
 * so an owner cannot manage another owner's share by guessing an id.
 * The public read never serialises a customer id and never reveals
 * whether a token existed, was revoked, is private, or expired: every
 * failure is the identical `{error: "not_found"}` 404 (no oracle).
 */
final class WishlistSharingController extends Controller
{
    public function __construct(private readonly WishlistSharingService $service = new WishlistSharingService())
    {
    }

    // --------------------------------------------------------------- owner

    public function mine(Request $request): Response
    {
        $customerId = $this->customerId($request);
        if ($customerId === null) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success([
            'share' => $this->service->myShare($scope, $customerId),
            'settings' => $this->service->settings($scope),
            'link' => null,
        ], 'Wishlist share');
    }

    public function updateMine(Request $request): Response
    {
        $customerId = $this->customerId($request);
        if ($customerId === null) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $data = $request->validate([
            'visibility' => 'nullable|string|in:private,link_only',
            'message' => 'nullable|string',
            'expiry_days' => 'nullable|integer',
        ]);
        try {
            $result = $this->service->updateMine($scope, $customerId, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success([
            'share' => $result['share'],
            'settings' => $this->service->settings($scope),
            'link' => $result['link'],
        ], 'Wishlist share saved');
    }

    public function regenerate(Request $request): Response
    {
        $customerId = $this->customerId($request);
        if ($customerId === null) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $result = $this->service->regenerate($scope, $customerId);
        return $this->success([
            'share' => $result['share'],
            'settings' => $this->service->settings($scope),
            'link' => $result['link'],
        ], 'New share link issued');
    }

    public function revoke(Request $request): Response
    {
        $customerId = $this->customerId($request);
        if ($customerId === null) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success([
            'share' => $this->service->revoke($scope, $customerId),
            'settings' => $this->service->settings($scope),
            'link' => null,
        ], 'Share link revoked');
    }

    // -------------------------------------------------------------- public

    public function shared(Request $request): Response
    {
        $token = $this->routeToken($request);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $resolved = $this->service->resolveShared($scope, $token);
        if ($resolved === null) {
            return $this->error('not_found', 404);
        }
        return $this->success($resolved, 'Shared wishlist');
    }

    public function converted(Request $request): Response
    {
        $token = $this->routeToken($request);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $data = $request->validate([
            'added' => 'required|integer|min:0',
            'skipped' => 'required|integer|min:0',
        ]);
        try {
            // validate() guarantees integer values, but its return type is
            // array<string, mixed>: narrow before casting (PHPStan max).
            $added = $data['added'];
            $skipped = $data['skipped'];
            if (!is_int($added) || !is_int($skipped)) {
                return $this->error('invalid counts', 422);
            }
            $result = $this->service->recordConverted($scope, $token, $added, $skipped);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($result === null) {
            return $this->error('not_found', 404);
        }
        return $this->success($result, 'Conversion recorded');
    }

    // --------------------------------------------------------------- admin

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'Wishlist sharing overview');
    }

    public function shares(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->sharesTable($scope), 'Shared wishlists');
    }

    public function revokeShare(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') {
            return $this->error('Share id is required', 422);
        }
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $row = $this->service->adminRevoke($scope, $id);
        if ($row === null) {
            return $this->error('Share not found', 404);
        }
        return $this->success($row, 'Share link revoked');
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->settings($scope) + ['table' => $this->table($this->service->settings($scope))], 'Wishlist sharing settings');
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
            'default_expiry_days' => 'nullable|integer',
            'message_max_length' => 'nullable|integer',
        ]);
        try {
            $saved = $this->service->saveSettings($scope, $data);
            error_log('[wishlist-sharing] settings updated scope=' . $scope->storeId . '/' . $scope->channelId . ' enabled=' . ($saved['enabled'] === true ? '1' : '0'));
            return $this->success($saved, 'Wishlist sharing settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    // -------------------------------------------------------------- helpers

    /**
     * The session customer id for wishlist purposes: core's
     * `WishlistController` keys `wishlists.customer_id` by the numeric
     * auth user id, so the share row uses the same identity.
     */
    private function customerId(Request $request): ?string
    {
        $user = $request->user();
        if (!is_array($user) || !is_numeric($user['id'] ?? null)) {
            return null;
        }
        return (string) (int) $user['id'];
    }

    private function routeToken(Request $request): string
    {
        $token = $request->param('token');
        return is_string($token) ? $token : '';
    }

    private function routeId(Request $request): string
    {
        $rawId = $request->param('id');
        return is_string($rawId) ? $rawId : '';
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function table(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'default_expiry_days', 'label' => 'Default expiry (days)'],
            ['key' => 'message_max_length', 'label' => 'Message max length'],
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
