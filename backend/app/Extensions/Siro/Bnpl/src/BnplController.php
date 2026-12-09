<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Bnpl;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/bnpl/. */
final class BnplController extends Controller
{
    public function __construct(private readonly BnplService $service = new BnplService())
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
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'BNPL settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'provider' => 'required|string|max:32',
            'enabled' => 'nullable',
            'mode' => 'nullable|string|max:16',
            'merchant_id' => 'nullable|string|max:512',
            'api_key' => 'nullable|string|max:512',
            'webhook_secret' => 'nullable|string|max:512',
            'min_amount_minor' => 'nullable',
            'max_amount_minor' => 'nullable',
            'installments' => 'nullable',
            'countries' => 'nullable|array',
            'currencies' => 'nullable|array',
            'show_on_pdp' => 'nullable',
            'show_on_checkout' => 'nullable',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            return $this->success($this->service->save($scope, $data), 'BNPL settings saved');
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
        return $this->success(['sessions' => $sessions, 'table' => $this->sessionsTable($sessions)], 'BNPL sessions');
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'BNPL providers');
    }

    public function eligibility(Request $request): Response
    {
        $data = $request->validate([
            'amount_minor' => 'required',
            'currency' => 'required|string|max:3',
            'country' => 'nullable|string|max:2',
            'provider' => 'nullable|string|max:32',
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
            $provider = Arr::nullableStr($data, 'provider');
            return $this->success($this->service->eligibility(
                $scope,
                $amount,
                Arr::requiredStr($data, 'currency'),
                Arr::str($data, 'country'),
                $provider === null || $provider === '' ? null : strtolower($provider)
            ), 'BNPL eligibility');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createSession(Request $request): Response
    {
        $data = $request->validate([
            'provider' => 'required|string|max:32',
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
            'country' => 'nullable|string|max:2',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->createSession(
                $scope,
                strtolower(Arr::requiredStr($data, 'provider')),
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email'),
                Arr::str($data, 'country')
            ), 'BNPL session created');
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
        $providerParam = $request->param('provider', '');
        $provider = strtolower(trim(is_string($providerParam) ? $providerParam : ''));
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        try {
            return $this->success(
                $this->service->handleWebhook($provider, $rawBody, $request->headers()),
                'BNPL webhook processed'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            $status = str_contains($exception->getMessage(), 'signature') ? 401 : 404;
            return $this->error($exception->getMessage(), $status);
        }
    }

    /**
     * @param array{providers: list<array<string, mixed>>} $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'merchant_id', 'label' => 'Merchant ID'],
            ['key' => 'api_key', 'label' => 'API key'],
            ['key' => 'min_amount_minor', 'label' => 'Min amount (minor)'],
            ['key' => 'max_amount_minor', 'label' => 'Max amount (minor)'],
            ['key' => 'installments', 'label' => 'Installments'],
            ['key' => 'countries', 'label' => 'Countries'],
            ['key' => 'currencies', 'label' => 'Currencies'],
        ];
        $rows = [];
        foreach ($settings['providers'] as $provider) {
            $rows[] = [
                'provider' => $this->cell($provider['label'] ?? null),
                'enabled' => ($provider['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
                'mode' => $this->cell($provider['mode'] ?? null),
                'configured' => ($provider['configured'] ?? false) === true ? 'Yes' : 'No',
                'merchant_id' => $this->cell($provider['merchant_id'] ?? null),
                'api_key' => $this->cell($provider['api_key'] ?? null),
                'min_amount_minor' => $this->cell($provider['min_amount_minor'] ?? null),
                'max_amount_minor' => $this->cell($provider['max_amount_minor'] ?? null),
                'installments' => $this->cell($provider['installments'] ?? null),
                'countries' => implode(', ', $this->stringList($provider['countries'] ?? [])),
                'currencies' => implode(', ', $this->stringList($provider['currencies'] ?? [])),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $sessions
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function sessionsTable(array $sessions): array
    {
        $columns = [
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'order_id', 'label' => 'Order'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'amount_minor', 'label' => 'Amount (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'provider_ref', 'label' => 'Provider ref'],
            ['key' => 'created_at', 'label' => 'Created'],
        ];
        $rows = [];
        foreach ($sessions as $session) {
            $rows[] = [
                'provider' => $this->cell($session['provider'] ?? null),
                'order_id' => $this->cell($session['order_id'] ?? null),
                'state' => $this->cell($session['state'] ?? null),
                'amount_minor' => $this->cell($session['amount_minor'] ?? null),
                'currency' => $this->cell($session['currency'] ?? null),
                'mode' => $this->cell($session['mode'] ?? null),
                'provider_ref' => $this->cell($session['provider_ref'] ?? null),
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
