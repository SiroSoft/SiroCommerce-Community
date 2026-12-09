<?php

declare(strict_types=1);

namespace App\Extensions\Siro\WalletCheckout;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/wallet-checkout/. */
final class WalletCheckoutController extends Controller
{
    public function __construct(private readonly WalletCheckoutService $service = new WalletCheckoutService())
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
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Wallet checkout settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'apple_pay_enabled' => 'nullable',
            'google_pay_enabled' => 'nullable',
            'mode' => 'nullable|string|max:16',
            'publishable_key' => 'nullable|string|max:128',
            'secret_key' => 'nullable|string|max:512',
            'webhook_secret' => 'nullable|string|max:512',
            'merchant_name' => 'nullable|string|max:128',
            'merchant_country' => 'nullable|string|max:2',
            'min_amount_minor' => 'nullable',
            'max_amount_minor' => 'nullable',
            'countries' => 'nullable|array',
            'currencies' => 'nullable|array',
            'apple_pay_domain' => 'nullable|string|max:255',
            'domain_association_content' => 'nullable|string|max:8192',
            'show_on_checkout' => 'nullable',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Wallet checkout settings saved');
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
        return $this->success(['sessions' => $sessions, 'table' => $this->sessionsTable($sessions)], 'Wallet sessions');
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'Wallet checkout');
    }

    public function eligibility(Request $request): Response
    {
        $data = $request->validate([
            'amount_minor' => 'required',
            'currency' => 'required|string|max:3',
            'country' => 'nullable|string|max:2',
            'wallet' => 'nullable|string|max:32',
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
            $wallet = Arr::nullableStr($data, 'wallet');
            return $this->success($this->service->eligibility(
                $scope,
                $amount,
                Arr::requiredStr($data, 'currency'),
                Arr::str($data, 'country'),
                $wallet === null || $wallet === '' ? null : strtolower($wallet)
            ), 'Wallet eligibility');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function createSession(Request $request): Response
    {
        $data = $request->validate([
            'wallet' => 'required|string|max:32',
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
            'country' => 'nullable|string|max:2',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->createSession(
                $scope,
                strtolower(Arr::requiredStr($data, 'wallet')),
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email'),
                Arr::str($data, 'country')
            ), 'Wallet session created');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function confirmSession(Request $request): Response
    {
        $data = $request->validate([
            'order_number' => 'required|string|max:64',
            'email' => 'required|string|max:255',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
            return $this->success($this->service->confirmSession(
                $scope,
                Arr::requiredStr($data, 'order_number'),
                Arr::requiredStr($data, 'email')
            ), 'Wallet session confirmed');
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function domainAssociation(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        $content = $this->service->domainAssociation($scope);
        if ($content === null) {
            return Response::raw('', 'text/plain; charset=utf-8', 404);
        }
        return Response::raw($content, 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function webhook(Request $request): Response
    {
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        try {
            return $this->success(
                $this->service->handleWebhook($rawBody, $request->headers()),
                'Stripe webhook processed'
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
            ['key' => 'apple_pay_enabled', 'label' => 'Apple Pay'],
            ['key' => 'google_pay_enabled', 'label' => 'Google Pay'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'publishable_key', 'label' => 'Publishable key'],
            ['key' => 'secret_key', 'label' => 'Secret key'],
            ['key' => 'merchant_name', 'label' => 'Merchant'],
            ['key' => 'merchant_country', 'label' => 'Merchant country'],
            ['key' => 'apple_pay_domain', 'label' => 'Apple Pay domain'],
            ['key' => 'domain_verified', 'label' => 'Domain verified'],
            ['key' => 'currencies', 'label' => 'Currencies'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'apple_pay_enabled' => ($settings['apple_pay_enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'google_pay_enabled' => ($settings['google_pay_enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'mode' => $this->cell($settings['mode'] ?? null),
            'configured' => ($settings['configured'] ?? false) === true ? 'Yes' : 'No',
            'publishable_key' => $this->cell($settings['publishable_key'] ?? null),
            'secret_key' => $this->cell($settings['secret_key'] ?? null),
            'merchant_name' => $this->cell($settings['merchant_name'] ?? null),
            'merchant_country' => $this->cell($settings['merchant_country'] ?? null),
            'apple_pay_domain' => $this->cell($settings['apple_pay_domain'] ?? null),
            'domain_verified' => ($settings['domain_verified'] ?? false) === true ? 'Yes' : 'No',
            'currencies' => implode(', ', $this->stringList($settings['currencies'] ?? [])),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param list<array<string, mixed>> $sessions
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function sessionsTable(array $sessions): array
    {
        $columns = [
            ['key' => 'wallet', 'label' => 'Wallet'],
            ['key' => 'order_id', 'label' => 'Order'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'amount_minor', 'label' => 'Amount (minor)'],
            ['key' => 'currency', 'label' => 'Currency'],
            ['key' => 'mode', 'label' => 'Mode'],
            ['key' => 'provider_ref', 'label' => 'PaymentIntent'],
            ['key' => 'created_at', 'label' => 'Created'],
        ];
        $rows = [];
        foreach ($sessions as $session) {
            $rows[] = [
                'wallet' => $this->cell($session['wallet'] ?? null),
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
