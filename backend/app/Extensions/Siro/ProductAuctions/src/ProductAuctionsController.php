<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ProductAuctions;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class ProductAuctionsController extends Controller
{
    public function __construct(private readonly ProductAuctionsService $service = new ProductAuctionsService())
    {
    }

    public function adminAuctions(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $page = $this->service->adminAuctions(
                $scope,
                $this->queryString($request, 'status'),
                $this->queryInt($request, 'limit', 50),
                $this->queryString($request, 'cursor')
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(
            ['auctions' => $page['auctions'], 'next_cursor' => $page['next_cursor'], 'table' => $this->auctionsTable($page['auctions'])],
            'Auctions'
        );
    }

    public function saveAuction(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'id' => 'nullable|string|max:26',
            'product_id' => 'nullable|string|max:26',
            'variant_id' => 'nullable|string|max:26',
            // No max: rule here: the core validator counts bytes, but
            // the title limit is 191 characters (varchar(191)); the
            // service enforces it with mb_strlen so a 191-character
            // Vietnamese title is not rejected for its byte length.
            'title' => 'nullable|string',
            'start_price_minor' => 'nullable',
            'reserve_price_minor' => 'nullable',
            'bid_increment_minor' => 'nullable',
            'starts_at' => 'nullable|string|max:40',
            'ends_at' => 'nullable|string|max:40',
            'anti_sniping_minutes' => 'nullable',
            'extension_minutes' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->saveAuction($scope, $data, $this->userId($request)),
                'Auction saved'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function publishAuction(Request $request): Response
    {
        return $this->adminAction($request, 'publish');
    }

    public function cancelAuction(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        // Character limit (500) enforced with mb_substr in the service;
        // a byte-counting max: rule would reject long Unicode reasons.
        $data = $request->validate(['reason' => 'nullable|string']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $reason = is_string($data['reason'] ?? null) ? $data['reason'] : '';
            return $this->success(
                $this->service->cancelAuction($scope, $this->routeId($request), $reason),
                'Auction cancelled'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), $this->statusFor($exception));
        }
    }

    public function closeAuction(Request $request): Response
    {
        return $this->adminAction($request, 'close');
    }

    public function deleteAuction(Request $request): Response
    {
        return $this->adminAction($request, 'delete');
    }

    public function rejectProof(Request $request): Response
    {
        return $this->adminAction($request, 'reject-proof');
    }

    public function adminBids(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $bids = $this->service->adminBids($scope, $this->routeId($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 404);
        }
        return $this->success(['bids' => $bids], 'Auction bids');
    }

    public function adminProducts(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->adminProducts(
                $scope,
                $this->queryString($request, 'q') ?? '',
                $this->queryInt($request, 'limit', 24)
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success($result, 'Products');
    }

    public function adminSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Auction settings');
    }

    public function saveSettings(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'default_anti_sniping_minutes' => 'nullable',
            'default_extension_minutes' => 'nullable',
            'payment_window_hours' => 'nullable',
            'expiry_action' => 'nullable|string|max:16',
            'relist_duration_hours' => 'nullable',
            'notify_winner' => 'nullable',
            'notify_outbid' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveSettings($scope, $data), 'Auction settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function adminStatus(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Product auctions status');
    }

    /** Storefront link gating: is the plugin enabled in this scope? */
    public function publicStatus(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success(['enabled' => $this->service->settings($scope)['enabled']], 'Product auctions status');
    }

    public function publicAuctions(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success(
            ['auctions' => $this->service->publicAuctions($scope, $this->queryString($request, 'product_id'), $this->userId($request))],
            'Auctions'
        );
    }

    public function publicAuction(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $auction = $this->service->publicAuction($scope, $this->routeId($request), $this->userId($request));
        if ($auction === null) {
            return $this->error('Auction not found', 404);
        }
        return $this->success($auction, 'Auction');
    }

    public function placeBid(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['amount_minor' => 'required']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $user = $request->user();
        if (!is_array($user) || !is_numeric($user['id'] ?? null)) {
            return $this->error('Unauthorized', 401);
        }
        $key = $request->header('Idempotency-Key', '');
        try {
            $result = $this->service->placeBid(
                $scope,
                $this->routeId($request),
                (int) $user['id'],
                is_string($user['name'] ?? null) ? $user['name'] : '',
                is_string($user['email'] ?? null) ? $user['email'] : '',
                $data['amount_minor'] ?? null,
                is_string($key) ? $key : ''
            );
            return $this->success($result, 'Bid placed', ($result['replayed'] ?? false) === true ? 200 : 201);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), $this->statusFor($exception));
        }
    }

    public function acceptOffer(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $user = $request->user();
        if (!is_array($user) || !is_numeric($user['id'] ?? null)) {
            return $this->error('Unauthorized', 401);
        }
        try {
            return $this->success(
                $this->service->acceptOffer(
                    $scope,
                    $this->routeId($request),
                    (int) $user['id'],
                    is_string($user['email'] ?? null) ? $user['email'] : ''
                ),
                'Offer accepted'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), $this->statusFor($exception));
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function mine(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $userId = $this->userId($request);
        if ($userId === null) {
            return $this->error('Unauthorized', 401);
        }
        return $this->success($this->service->mine($scope, $userId), 'My auctions');
    }

    public function markNotificationsRead(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $userId = $this->userId($request);
        if ($userId === null) {
            return $this->error('Unauthorized', 401);
        }
        return $this->success($this->service->markNotificationsRead($scope, $userId), 'Notifications updated');
    }

    // -------------------------------------------------------------- helpers

    private function adminAction(Request $request, string $action): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $id = $this->routeId($request);
            $result = match ($action) {
                'publish' => $this->service->publishAuction($scope, $id),
                'close' => $this->service->closeAuction($scope, $id),
                'reject-proof' => $this->service->rejectProof($scope, $id),
                default => $this->service->deleteAuction($scope, $id),
            };
            $message = match ($action) {
                'publish' => 'Auction published',
                'close' => 'Auction closed',
                'reject-proof' => 'Payment proof rejected; winner may resubmit',
                default => 'Auction deleted',
            };
            return $this->success($result, $message);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), $this->statusFor($exception));
        }
    }

    private function statusFor(\InvalidArgumentException $exception): int
    {
        return str_contains($exception->getMessage(), 'not found') ? 404 : 422;
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function userId(Request $request): ?int
    {
        $user = $request->user();
        if (!is_array($user) || !is_numeric($user['id'] ?? null)) {
            return null;
        }
        return (int) $user['id'];
    }

    private function routeId(Request $request): string
    {
        $id = $request->param('id', '');
        return is_string($id) ? $id : '';
    }

    private function queryInt(Request $request, string $key, int $default): int
    {
        $value = $request->query($key);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return $default;
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param list<array<string, mixed>> $auctions
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function auctionsTable(array $auctions): array
    {
        $columns = [
            ['key' => 'title', 'label' => 'Title'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'current_bid_minor', 'label' => 'Current bid (minor)'],
            ['key' => 'bid_count', 'label' => 'Bids'],
            ['key' => 'ends_at', 'label' => 'Ends'],
            ['key' => 'settlement_status', 'label' => 'Settlement'],
        ];
        $rows = [];
        foreach ($auctions as $auction) {
            $rows[] = [
                'title' => $this->cell($auction['title'] ?? null),
                'status' => $this->cell($auction['status'] ?? null),
                'current_bid_minor' => $this->cell($auction['current_bid_minor'] ?? null),
                'bid_count' => $this->cell($auction['bid_count'] ?? null),
                'ends_at' => $this->cell($auction['ends_at'] ?? null),
                'settlement_status' => $this->cell($auction['settlement_status'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'payment_window_hours', 'label' => 'Payment window (hours)'],
            ['key' => 'expiry_action', 'label' => 'Unpaid win action'],
            ['key' => 'mail_configured', 'label' => 'Mail configured'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Yes' : 'No',
            'payment_window_hours' => $this->cell($settings['payment_window_hours'] ?? null),
            'expiry_action' => $this->cell($settings['expiry_action'] ?? null),
            'mail_configured' => ($settings['mail_configured'] ?? false) === true ? 'Yes' : 'No',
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
            ['key' => 'auctions_live', 'label' => 'Live'],
            ['key' => 'auctions_draft', 'label' => 'Draft'],
            ['key' => 'auctions_ended', 'label' => 'Ended'],
            ['key' => 'auctions_cancelled', 'label' => 'Cancelled'],
            ['key' => 'bids', 'label' => 'Bids'],
            ['key' => 'awaiting_payment', 'label' => 'Awaiting payment'],
        ];
        $row = [];
        foreach ($columns as $column) {
            $row[$column['key']] = $this->cell($status[$column['key']] ?? null);
        }
        return ['columns' => $columns, 'rows' => [$row]];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
