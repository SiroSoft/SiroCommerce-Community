<?php

declare(strict_types=1);

namespace App\Extensions\Siro\RazorpayPayments;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/razorpay-payments/. */
final class RazorpayController extends Controller
{
    public function __construct(private readonly RazorpayService $service = new RazorpayService())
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
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Razorpay settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'mode' => 'nullable|string|max:16',
            'key_id' => 'nullable|string|max:512',
            'key_secret' => 'nullable|string|max:512',
            'webhook_secret' => 'nullable|string|max:512',
            'currencies' => 'nullable|array',
            'min_amount_minor' => 'nullable',
            'max_amount_minor' => 'nullable',
            'auto_capture' => 'nullable',
            'show_on_checkout' => 'nullable',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            $settings = $this->service->save($scope, $data);
            return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Razorpay settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function orders(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $orders = $this->service->orders($scope);
        return $this->success(['orders' => $orders, 'table' => $this->ordersTable($orders)], 'Razorpay orders');
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'Razorpay payments');
    }

    public function eligibility(Request $request): Response
    {
        $data = $request->validate([
            'amount_minor' => 'required',
            'currency' => 'required|string|max:3',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            $amount = $data['amount_minor'] ?? null;
            if (is_string($amount) && preg_match('/^\d+$/', trim($amount)) === 1) {
                $amount = (int) trim($amount);
            }
            if (!is_int($amount)) {
                throw new \InvalidArgumentException('amount_minor must be a positive integer');
            }
            return $this->success(
                $this->service->eligibility($scope, $amount, Arr::requiredStr($data, 'currency')),
                'Razorpay eligibility'
            );
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createOrder(Request $request): Response
    {
        $data = $request->validate([
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->createOrder(
                $scope,
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email')
            ), 'Razorpay order created');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function verify(Request $request): Response
    {
        $data = $request->validate([
            'razorpay_order_id' => 'required|string|max:128',
            'razorpay_payment_id' => 'required|string|max:128',
            'razorpay_signature' => 'required|string|max:256',
        ]);
        try {
            return $this->success($this->service->verifyCheckout(
                Arr::requiredStr($data, 'razorpay_order_id'),
                Arr::requiredStr($data, 'razorpay_payment_id'),
                Arr::requiredStr($data, 'razorpay_signature')
            ), 'Razorpay payment verified');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();
            $status = str_contains($message, 'signature') ? 401
                : (str_contains($message, 'not found') ? 404 : 409);
            return $this->error($message, $status);
        }
    }

    public function webhook(Request $request): Response
    {
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        try {
            return $this->success(
                $this->service->handleWebhook($rawBody, $request->headers()),
                'Razorpay webhook processed'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            $status = str_contains($exception->getMessage(), 'signature') ? 401 : 404;
            return $this->error($exception->getMessage(), $status);
        }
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
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'key_id', 'label' => 'Key ID'],
            ['key' => 'key_secret', 'label' => 'Key secret'],
            ['key' => 'webhook_secret', 'label' => 'Webhook secret'],
            ['key' => 'currencies', 'label' => 'Currencies'],
            ['key' => 'auto_capture', 'label' => 'Auto capture'],
        ];
        $rows = [[
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'mode' => $this->cell($settings['mode'] ?? null),
            'configured' => ($settings['configured'] ?? false) === true ? 'Yes' : 'No',
            'key_id' => $this->cell($settings['key_id'] ?? null),
            'key_secret' => $this->cell($settings['key_secret'] ?? null),
            'webhook_secret' => $this->cell($settings['webhook_secret'] ?? null),
            'currencies' => implode(', ', $this->stringList($settings['currencies'] ?? [])),
            'auto_capture' => ($settings['auto_capture'] ?? false) === true ? 'Yes' : 'No',
        ]];
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $orders
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function ordersTable(array $orders): array
    {
        $columns = [
            ['key' => 'order_id', 'label' => 'Order'],
            ['key' => 'razorpay_order_id', 'label' => 'Razorpay order'],
            ['key' => 'razorpay_payment_id', 'label' => 'Razorpay payment'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'amount_minor', 'label' => 'Amount (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'created_at', 'label' => 'Created'],
        ];
        $rows = [];
        foreach ($orders as $order) {
            $rows[] = [
                'order_id' => $this->cell($order['order_id'] ?? null),
                'razorpay_order_id' => $this->cell($order['razorpay_order_id'] ?? null),
                'razorpay_payment_id' => $this->cell($order['razorpay_payment_id'] ?? null),
                'state' => $this->cell($order['state'] ?? null),
                'amount_minor' => $this->cell($order['amount_minor'] ?? null),
                'currency' => $this->cell($order['currency'] ?? null),
                'mode' => $this->cell($order['mode'] ?? null),
                'created_at' => $this->cell($order['created_at'] ?? null),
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
