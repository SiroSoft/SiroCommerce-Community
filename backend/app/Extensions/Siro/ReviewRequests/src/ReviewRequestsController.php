<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ReviewRequests;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/review-requests/. */
final class ReviewRequestsController extends Controller
{
    public function __construct(private readonly ReviewRequestsService $service = new ReviewRequestsService())
    {
    }

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'Review requests overview');
    }

    public function requests(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->requestsTable($scope), 'Review requests');
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->settings($scope), 'Review request settings');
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
            'delay_days' => 'nullable|integer',
            // No type rule for `enabled`: the validator has no boolean
            // strategy (FSB precedent uses bare `required`); the service
            // casts to bool.
            'enabled' => 'nullable',
        ]);
        try {
            $settings = $this->service->saveSettings($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[review-requests] settings save failed: ' . $exception->getMessage());
            return $this->error('Settings could not be saved', 422);
        }
        return $this->success($settings, 'Review request settings saved');
    }

    public function resend(Request $request): Response
    {
        $rawId = $request->param('id');
        $id = is_string($rawId) ? $rawId : '';
        if ($id === '') return $this->error('Request id is required', 422);
        $row = $this->service->resend($id);
        if ($row === null) return $this->error('Review request not found', 404);
        return $this->success($row, 'Review request queued for resend');
    }
}
