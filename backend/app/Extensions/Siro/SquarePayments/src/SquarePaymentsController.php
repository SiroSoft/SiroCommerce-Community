<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SquarePayments;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/square-payments/. */
final class SquarePaymentsController extends Controller
{
    public function __construct(private readonly SquarePaymentsService $service = new SquarePaymentsService())
    {
    }

    public function settings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Square settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'mode' => 'nullable|string|max:16',
            'capture_mode' => 'nullable|string|max:16',
            'access_token' => 'nullable|string|max:512',
            'application_id' => 'nullable|string|max:512',
            'location_id' => 'nullable|string|max:512',
            'webhook_signature_key' => 'nullable|string|max:512',
            'webhook_notification_url' => 'nullable|string|max:512',
            'min_amount_minor' => 'nullable',
            'max_amount_minor' => 'nullable',
            'countries' => 'nullable|array',
            'currencies' => 'nullable|array',
            'show_on_checkout' => 'nullable',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Square settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function payments(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $payments = $this->service->payments($scope);
        return $this->success(['payments' => $payments, 'table' => $this->paymentsTable($payments)], 'Square payments');
    }

    public function capture(Request $request): Response
    {
        return $this->adminAction($request, 'capture');
    }

    public function refund(Request $request): Response
    {
        return $this->adminAction($request, 'refund');
    }

    public function void(Request $request): Response
    {
        return $this->adminAction($request, 'void');
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'Square payments');
    }

    public function eligibility(Request $request): Response
    {
        $data = $request->validate([
            'amount_minor' => 'required',
            'currency' => 'required|string|max:3',
            'country' => 'nullable|string|max:2',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->eligibility(
                $scope,
                $this->amountValue($data['amount_minor'] ?? null),
                Arr::requiredStr($data, 'currency'),
                Arr::str($data, 'country')
            ), 'Square eligibility');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createPayment(Request $request): Response
    {
        $data = $request->validate([
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
            'source_id' => 'required|string|max:255',
            'country' => 'nullable|string|max:2',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->createGuestPayment(
                $scope,
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email'),
                Arr::requiredStr($data, 'source_id'),
                Arr::str($data, 'country')
            ), 'Square payment created');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function webhook(Request $request): Response
    {
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        try {
            return $this->success(
                $this->service->handleWebhook($rawBody, $request->headers()),
                'Square webhook processed'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            $status = str_contains($exception->getMessage(), 'signature') ? 401 : 404;
            return $this->error($exception->getMessage(), $status);
        }
    }

    private function adminAction(Request $request, string $action): Response
    {
        $data = $request->validate([
            'amount_minor' => 'nullable',
        ]);
        $idParam = $request->param('id', '');
        $id = is_string($idParam) ? trim($idParam) : '';
        try {
            $scope = CommerceScope::fromRequest($request);
            $amount = 0;
            if (array_key_exists('amount_minor', $data) && $data['amount_minor'] !== null) {
                $amount = $this->amountValue($data['amount_minor']);
            }
            return $this->success(
                $this->service->adminAction($scope, $id, $action, $amount),
                'Square payment ' . $action . ' processed'
            );
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    private function amountValue(mixed $value): int
    {
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value)) {
            throw new \InvalidArgumentException('amount_minor must be a positive integer');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'capture_mode', 'label' => 'Capture mode'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'access_token', 'label' => 'Access token'],
            ['key' => 'application_id', 'label' => 'Application ID'],
            ['key' => 'location_id', 'label' => 'Location ID'],
            ['key' => 'countries', 'label' => 'Countries'],
            ['key' => 'currencies', 'label' => 'Currencies'],
        ];
        $rows = [[
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'mode' => $this->cell($settings['mode'] ?? null),
            'capture_mode' => $this->cell($settings['capture_mode'] ?? null),
            'configured' => ($settings['configured'] ?? false) === true ? 'Yes' : 'No',
            'access_token' => $this->cell($settings['access_token'] ?? null),
            'application_id' => $this->cell($settings['application_id'] ?? null),
            'location_id' => $this->cell($settings['location_id'] ?? null),
            'countries' => implode(', ', $this->stringList($settings['countries'] ?? [])),
            'currencies' => implode(', ', $this->stringList($settings['currencies'] ?? [])),
        ]];
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $payments
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function paymentsTable(array $payments): array
    {
        $columns = [
            ['key' => 'order_id', 'label' => 'Order'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'amount_minor', 'label' => 'Amount (minor)'],
            ['key' => 'captured_amount_minor', 'label' => 'Captured (minor)'],
            ['key' => 'refunded_amount_minor', 'label' => 'Refunded (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'provider_ref', 'label' => 'Square payment ID'],
            ['key' => 'created_at', 'label' => 'Created'],
        ];
        $rows = [];
        foreach ($payments as $payment) {
            $rows[] = [
                'order_id' => $this->cell($payment['order_id'] ?? null),
                'state' => $this->cell($payment['state'] ?? null),
                'amount_minor' => $this->cell($payment['amount_minor'] ?? null),
                'captured_amount_minor' => $this->cell($payment['captured_amount_minor'] ?? null),
                'refunded_amount_minor' => $this->cell($payment['refunded_amount_minor'] ?? null),
                'currency' => $this->cell($payment['currency'] ?? null),
                'mode' => $this->cell($payment['mode'] ?? null),
                'provider_ref' => $this->cell($payment['provider_ref'] ?? null),
                'created_at' => $this->cell($payment['created_at'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }
        return is_int($value) ? (string) $value : '—';
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }
        return $list;
    }
}
