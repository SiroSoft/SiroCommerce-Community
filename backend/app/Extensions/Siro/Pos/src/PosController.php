<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Pos;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/pos/. */
final class PosController extends Controller
{
    public function __construct(private readonly PosService $service = new PosService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->settings($scope), 'POS settings');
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
            'max_discount_percent' => 'nullable|integer',
            'receipt_header' => 'nullable|string',
            'receipt_footer' => 'nullable|string',
        ]);
        // validate() drops absent keys but keeps explicit nulls; a null
        // means "not provided" for the partial settings update, except
        // receipt text where null clears the line.
        $body = $request->body();
        foreach (['receipt_header', 'receipt_footer'] as $field) {
            if (array_key_exists($field, $body) && $body[$field] === null) {
                $data[$field] = '';
            }
        }
        $data = array_filter($data, static fn (mixed $value): bool => $value !== null);
        try {
            return $this->success($this->service->saveSettings($scope, $data), 'POS settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function products(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->searchProducts($scope, $this->queryValue($request, 'q'), $this->queryInt($request, 'limit', 24)),
                'POS products'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function customers(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->searchCustomers($this->queryValue($request, 'q'), $this->queryInt($request, 'limit', 10)),
                'POS customers'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createSale(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        [$operatorId, $operatorLabel] = $this->operator($request);
        $idempotencyKey = $request->header('Idempotency-Key', '');
        try {
            $receipt = $this->service->createSale(
                $scope,
                $request->body(),
                $operatorId,
                $operatorLabel,
                is_string($idempotencyKey) ? $idempotencyKey : ''
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\PDOException $exception) {
            // Never leak SQLSTATE/schema detail to the till.
            error_log('[pos] sale failed: ' . $exception->getMessage());
            return $this->error('POS sale could not be completed', 409);
        } catch (\RuntimeException $exception) {
            // Disabled till / out of stock / core port failures are
            // conflicts with current state, not malformed input.
            return $this->error($exception->getMessage(), 409);
        }
        return $this->created($receipt, 'POS sale completed');
    }

    public function transactions(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->transactions($scope, $this->queryValue($request, 'date'), $this->queryValue($request, 'operator_id')),
                'POS transactions'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function transaction(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $id = $request->param('id');
        $receipt = $this->service->receipt($scope, is_string($id) ? $id : '');
        if ($receipt === null) {
            return $this->error('POS transaction not found', 404);
        }
        return $this->success($receipt, 'POS receipt');
    }

    public function summary(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->summary($scope, $this->queryValue($request, 'date')),
                'POS shift summary'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function barcodes(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->barcodes($scope), 'POS barcodes');
    }

    public function saveBarcode(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $data = $request->validate([
            'variant_id' => 'required|string',
            'barcode' => 'required|string',
        ]);
        try {
            return $this->success(
                $this->service->saveBarcode($scope, Arr::str($data, 'variant_id'), Arr::str($data, 'barcode')),
                'Barcode saved'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function deleteBarcode(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $data = $request->validate([
            'id' => 'required|string',
        ]);
        try {
            return $this->success($this->service->deleteBarcode($scope, Arr::str($data, 'id')), 'Barcode deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    // -------------------------------------------------------------- helpers

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function queryValue(Request $request, string $key): string
    {
        $value = $request->query($key);
        return is_string($value) ? $value : '';
    }

    private function queryInt(Request $request, string $key, int $default): int
    {
        $value = $request->query($key);
        return is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : $default;
    }

    /** @return array{0: string, 1: string} Operator id + display label. */
    private function operator(Request $request): array
    {
        $user = $request->user();
        if (!is_array($user)) {
            return ['admin', ''];
        }
        /** @var array<string, mixed> $userRow */
        $userRow = $user;
        $id = Arr::str($userRow, 'id');
        if ($id === '') {
            $id = Arr::str($userRow, 'email');
        }
        if ($id === '') {
            $id = 'admin';
        }
        $label = trim(Arr::str($userRow, 'name'));
        if ($label === '') {
            $label = Arr::str($userRow, 'email');
        }
        return [$id, $label];
    }
}
