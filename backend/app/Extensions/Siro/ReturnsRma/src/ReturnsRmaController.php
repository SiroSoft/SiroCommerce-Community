<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ReturnsRma;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/returns-rma/. */
final class ReturnsRmaController extends Controller
{
    public function __construct(private readonly ReturnsRmaService $service = new ReturnsRmaService())
    {
    }

    // -------------------------------------------------------------- shopper

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'Returns');
    }

    public function create(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $data = $request->validate([
            'order_number' => 'required|string|max:32',
            'email' => 'required|string|max:254',
            'reason' => 'required|string|max:32',
            'note' => 'nullable|string|max:2000',
        ]);
        $body = $request->body();
        try {
            $created = $this->service->createRequest(
                $scope,
                Arr::str($data, 'order_number'),
                Arr::str($data, 'email'),
                Arr::str($data, 'reason'),
                $body['items'] ?? null,
                Arr::str($data, 'note')
            );
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->created($created, 'Return request submitted');
    }

    public function status(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $data = $request->validate([
            'rma_code' => 'required|string|max:32',
            'email' => 'required|string|max:254',
        ]);
        $found = $this->service->statusFor($scope, Arr::str($data, 'rma_code'), Arr::str($data, 'email'));
        if ($found === null) {
            return $this->error('Return request not found', 404);
        }
        return $this->success($found, 'Return request');
    }

    // ---------------------------------------------------------------- admin

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'Returns overview');
    }

    public function requests(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->requestsTable($scope), 'Return requests');
    }

    public function requestDetail(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') {
            return $this->error('Request id is required', 422);
        }
        $row = $this->service->requestDetail($scope, $id);
        if ($row === null) {
            return $this->error('Return request not found', 404);
        }
        return $this->success($row, 'Return request');
    }

    public function transition(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $id = $this->routeId($request);
        if ($id === '') {
            return $this->error('Request id is required', 422);
        }
        $data = $request->validate([
            'action' => 'required|string|max:32',
            'note' => 'nullable|string|max:2000',
        ]);
        try {
            $row = $this->service->transition(
                $scope,
                $id,
                Arr::str($data, 'action'),
                $this->adminActor($request),
                Arr::str($data, 'note')
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) {
            return $this->error('Return request not found', 404);
        }
        return $this->success($row, 'Return request updated');
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->settings($scope), 'Returns settings');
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
            'return_window_days' => 'nullable|integer',
            'instructions' => 'nullable|string|max:2000',
        ]);
        // validate() drops absent keys but keeps explicit nulls; a null
        // means "not provided" for the partial settings update.
        $data = array_filter($data, static fn (mixed $value): bool => $value !== null);
        try {
            $settings = $this->service->saveSettings($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        return $this->success($settings, 'Returns settings saved');
    }

    // -------------------------------------------------------------- helpers

    private function routeId(Request $request): string
    {
        $rawId = $request->param('id');
        return is_string($rawId) ? $rawId : '';
    }

    private function adminActor(Request $request): string
    {
        $user = $request->user();
        $id = 'admin';
        if (is_array($user)) {
            /** @var array<string, mixed> $userRow */
            $userRow = $user;
            $id = Arr::str($userRow, 'id');
            if ($id === '') {
                $id = Arr::str($userRow, 'email');
            }
            if ($id === '') {
                $id = 'admin';
            }
        }
        return 'admin:' . $id;
    }
}
