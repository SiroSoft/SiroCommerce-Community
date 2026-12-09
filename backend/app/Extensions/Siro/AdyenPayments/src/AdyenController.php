<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AdyenPayments;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/adyen-payments/. */
final class AdyenController extends Controller
{
    public function __construct(private readonly AdyenService $service = new AdyenService())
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
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Adyen settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'mode' => 'nullable|string|max:16',
            'api_key' => 'nullable|string|max:512',
            'merchant_account' => 'nullable|string|max:512',
            'hmac_key' => 'nullable|string|max:512',
            'client_key' => 'nullable|string|max:512',
            'live_prefix' => 'nullable|string|max:128',
            'return_url' => 'nullable|string|max:512',
            'currencies' => 'nullable|array',
            'countries' => 'nullable|array',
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
            return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Adyen settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function sessions(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $sessions = $this->service->sessions($scope);
        return $this->success(['sessions' => $sessions, 'table' => $this->sessionsTable($sessions)], 'Adyen sessions');
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'Adyen payments');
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
            $amount = $data['amount_minor'] ?? null;
            if (is_string($amount) && preg_match('/^\d+$/', trim($amount)) === 1) {
                $amount = (int) trim($amount);
            }
            if (!is_int($amount)) {
                throw new \InvalidArgumentException('amount_minor must be a positive integer');
            }
            return $this->success(
                $this->service->eligibility(
                    $scope,
                    $amount,
                    Arr::requiredStr($data, 'currency'),
                    Arr::str($data, 'country')
                ),
                'Adyen eligibility'
            );
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createSession(Request $request): Response
    {
        $data = $request->validate([
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
            'country' => 'nullable|string|max:2',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->createSession(
                $scope,
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email'),
                Arr::str($data, 'country')
            ), 'Adyen session created');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function sessionStatus(Request $request): Response
    {
        $data = $request->validate([
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->sessionStatus(
                $scope,
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email')
            ), 'Adyen session status');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function webhook(Request $request): Response
    {
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        try {
            $this->service->handleWebhook($rawBody, $request->headers());
            // Adyen expects exactly this acknowledgement body.
            return Response::raw('[accepted]', 'text/plain', 200);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            $status = str_contains($exception->getMessage(), 'signature') ? 401 : 404;
            return $this->error($exception->getMessage(), $status);
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string, label_key: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled', 'label_key' => 'adyen.enabled'],
            ['key' => 'mode', 'label' => 'Mode', 'label_key' => 'adyen.mode'],
            ['key' => 'configured', 'label' => 'Configured', 'label_key' => 'adyen.configured'],
            ['key' => 'api_key', 'label' => 'API key', 'label_key' => 'adyen.apiKey'],
            ['key' => 'merchant_account', 'label' => 'Merchant account', 'label_key' => 'adyen.merchantAccount'],
            ['key' => 'hmac_key', 'label' => 'HMAC key', 'label_key' => 'adyen.hmacKey'],
            ['key' => 'currencies', 'label' => 'Currencies', 'label_key' => 'adyen.currencies'],
            ['key' => 'auto_capture', 'label' => 'Auto capture', 'label_key' => 'adyen.autoCapture'],
        ];
        $rows = [[
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'mode' => $this->cell($settings['mode'] ?? null),
            'configured' => ($settings['configured'] ?? false) === true ? 'Yes' : 'No',
            'api_key' => $this->cell($settings['api_key'] ?? null),
            'merchant_account' => $this->cell($settings['merchant_account'] ?? null),
            'hmac_key' => $this->cell($settings['hmac_key'] ?? null),
            'currencies' => implode(', ', $this->stringList($settings['currencies'] ?? [])),
            'auto_capture' => ($settings['auto_capture'] ?? false) === true ? 'Yes' : 'No',
        ]];
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $sessions
     * @return array{columns: list<array{key: string, label: string, label_key: string}>, rows: list<array<string, string>>}
     */
    private function sessionsTable(array $sessions): array
    {
        $columns = [
            ['key' => 'reference', 'label' => 'Reference', 'label_key' => 'adyen.reference'],
            ['key' => 'session_id', 'label' => 'Session', 'label_key' => 'adyen.session'],
            ['key' => 'psp_reference', 'label' => 'PSP reference', 'label_key' => 'adyen.pspReference'],
            ['key' => 'state', 'label' => 'State', 'label_key' => 'adyen.state'],
            ['key' => 'amount_minor', 'label' => 'Amount (minor)', 'label_key' => 'adyen.amount'],
            ['key' => 'currency', 'label' => 'Currency', 'label_key' => 'adyen.currency'],
            ['key' => 'mode', 'label' => 'Mode', 'label_key' => 'adyen.mode'],
            ['key' => 'created_at', 'label' => 'Created', 'label_key' => 'adyen.created'],
        ];
        $rows = [];
        foreach ($sessions as $session) {
            $rows[] = [
                'reference' => $this->cell($session['reference'] ?? null),
                'session_id' => $this->cell($session['session_id'] ?? null),
                'psp_reference' => $this->cell($session['psp_reference'] ?? null),
                'state' => $this->cell($session['state'] ?? null),
                'amount_minor' => $this->cell($session['amount_minor'] ?? null),
                'currency' => $this->cell($session['currency'] ?? null),
                'mode' => $this->cell($session['mode'] ?? null),
                'created_at' => $this->cell($session['created_at'] ?? null),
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
