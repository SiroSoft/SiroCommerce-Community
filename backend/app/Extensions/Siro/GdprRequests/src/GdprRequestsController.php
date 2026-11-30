<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GdprRequests;

use App\Models\Customer;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/gdpr-requests/. */
final class GdprRequestsController extends Controller
{
    public function __construct(private readonly GdprRequestsService $service = new GdprRequestsService())
    {
    }

    // ------------------------------------------------------------ shopper

    public function submit(Request $request): Response
    {
        $customer = $this->signedInCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $data = $request->validate([
            'type' => 'required|string',
            'note' => 'nullable|string',
            'field' => 'nullable|string',
            'value' => 'nullable|string',
            'address_id' => 'nullable|string',
        ]);
        try {
            $created = $this->service->submitSignedIn($scope, Arr::requiredStr($customer, 'id'), Arr::str($data, 'type'), $data);
        } catch (DuplicateRequestException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->created($created, 'Data request submitted');
    }

    public function list(Request $request): Response
    {
        $customer = $this->signedInCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->listForCustomer($scope, Arr::requiredStr($customer, 'id')), 'Data requests');
    }

    public function cancel(Request $request): Response
    {
        $customer = $this->signedInCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        try {
            $row = $this->service->cancelSignedIn($id, Arr::requiredStr($customer, 'id'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Data request cancelled');
    }

    public function confirm(Request $request): Response
    {
        $customer = $this->signedInCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        try {
            $row = $this->service->confirmSignedIn($id, Arr::requiredStr($customer, 'id'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Receipt confirmed');
    }

    public function downloadMine(Request $request): Response
    {
        $customer = $this->signedInCustomer($request);
        if ($customer === null) return $this->error('Not found', 404);
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        $resolved = $this->service->resolveShopperDownload($id, Arr::requiredStr($customer, 'id'));
        return $this->downloadResponse($resolved);
    }

    // -------------------------------------------------------------- guest

    public function submitGuest(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $data = $request->validate([
            'order_number' => 'required|string',
            'email' => 'required|string',
            'type' => 'required|string',
        ]);
        try {
            $created = $this->service->submitGuest($scope, Arr::str($data, 'order_number'), Arr::str($data, 'email'), Arr::str($data, 'type'));
        } catch (DuplicateRequestException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->created($created, 'Data request submitted — check your email to verify it');
    }

    public function verifyGuest(Request $request): Response
    {
        $requestId = $request->queryString('request_id');
        $token = $request->queryString('token');
        if ($requestId === '' || $token === '') return $this->error('Verification link is invalid or expired', 410);
        $row = $this->service->verifyGuest($requestId, $token);
        if ($row === null) return $this->error('Verification link is invalid or expired', 410);
        return $this->success($row, 'Identity verified — your request is now under review');
    }

    public function resendVerify(Request $request): Response
    {
        $data = $request->validate([
            'request_id' => 'required|string',
            'email' => 'required|string',
        ]);
        $result = $this->service->resendVerify(Arr::str($data, 'request_id'), Arr::str($data, 'email'));
        if ($result['ok'] !== true) {
            return $this->error($result['error'] ?? 'Verification email could not be resent', $result['http'] ?? 422);
        }
        return $this->success(['resent' => true], 'Verification email resent');
    }

    public function cancelGuest(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        $data = $request->validate(['email' => 'required|string']);
        try {
            $row = $this->service->cancelGuest($id, Arr::str($data, 'email'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Data request cancelled');
    }

    public function downloadGuest(Request $request): Response
    {
        $requestId = $request->queryString('request_id');
        $token = $request->queryString('token');
        if ($requestId === '' || $token === '') return $this->error('Download not found', 404);
        $resolved = $this->service->resolveGuestDownload($requestId, $token);
        return $this->downloadResponse($resolved);
    }

    // --------------------------------------------------------------- admin

    public function overview(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->overview($scope), 'GDPR requests overview');
    }

    public function requests(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->requestsTable($scope), 'GDPR requests');
    }

    public function requestDetail(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        $row = $this->service->requestDetail($id, $this->adminActor($request));
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'GDPR request');
    }

    public function direct(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->directCore($scope), 'Direct privacy executions (core)');
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->settings($scope), 'GDPR request settings');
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
            'sla_days' => 'nullable|integer',
            'verify_expiry_days' => 'nullable|integer',
            'export_download_days' => 'nullable|integer',
            'request_retention_months' => 'nullable|integer',
            'enabled' => 'nullable',
        ]);
        try {
            $settings = $this->service->saveSettings($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\Throwable $exception) {
            error_log('[gdpr-requests] settings save failed: ' . $exception->getMessage());
            return $this->error('Settings could not be saved', 422);
        }
        return $this->success($settings, 'GDPR request settings saved');
    }

    public function approve(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        try {
            $row = $this->service->approve($id, $this->adminActor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Request approved');
    }

    public function reject(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        $data = $request->validate(['reason' => 'required|string']);
        try {
            $row = $this->service->reject($id, $this->adminActor($request), Arr::str($data, 'reason'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Request rejected');
    }

    public function block(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        $data = $request->validate(['note' => 'required|string']);
        try {
            $row = $this->service->block($id, $this->adminActor($request), Arr::str($data, 'note'));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Request blocked');
    }

    public function dryRun(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        try {
            $preview = $this->service->dryRun($id, $this->adminActor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($preview === null) return $this->error('Request not found', 404);
        return $this->success($preview, 'Erasure dry-run preview');
    }

    public function fulfil(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        $body = $request->body();
        $confirmed = ($body['dry_run_confirmed'] ?? false) === true;
        try {
            $row = $this->service->fulfil($id, $this->adminActor($request), $confirmed);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Request fulfilled');
    }

    public function close(Request $request): Response
    {
        $id = $this->routeId($request);
        if ($id === '') return $this->error('Request id is required', 422);
        try {
            $row = $this->service->close($id, $this->adminActor($request));
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        if ($row === null) return $this->error('Request not found', 404);
        return $this->success($row, 'Request closed');
    }

    // -------------------------------------------------------------- helpers

    /** @return array<string, mixed>|null */
    private function signedInCustomer(Request $request): ?array
    {
        $user = $request->user();
        $email = is_array($user) && is_string($user['email'] ?? null) ? $user['email'] : '';
        if ($email === '') return null;
        $customers = Customer::query()->where('email', $email)->get();
        $customer = $customers[0] ?? null;
        return $customer === null ? null : Arr::row($customer);
    }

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
            if ($id === '') $id = Arr::str($userRow, 'email');
            if ($id === '') $id = 'admin';
        }
        return 'admin:' . $id;
    }

    /**
     * @param array{ok: bool, http?: int, error?: string, path?: string, filename?: string} $resolved
     */
    private function downloadResponse(array $resolved): Response
    {
        if ($resolved['ok'] !== true) {
            return $this->error($resolved['error'] ?? 'Download not found', $resolved['http'] ?? 404);
        }
        $path = $resolved['path'] ?? '';
        $filename = $resolved['filename'] ?? 'sirocommerce-personal-data.json';
        return Response::download($path, $filename, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
