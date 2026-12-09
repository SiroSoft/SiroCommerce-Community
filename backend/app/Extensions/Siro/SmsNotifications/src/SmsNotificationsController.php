<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SmsNotifications;

use App\Models\Customer;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class SmsNotificationsController extends Controller
{
    // NOTE: no `max:` length rules here — the core validator compares
    // numeric strings numerically, so E.164 phones, +84 country codes
    // and numeric OTP codes would fail max:N. Length/format caps are
    // enforced in SmsNotificationsService instead.

    public function __construct(private readonly SmsNotificationsService $service = new SmsNotificationsService())
    {
    }

    // -- admin ------------------------------------------------------------------

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'SMS notification settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'provider' => 'nullable|string',
            'sender_id' => 'nullable|string',
            'store_name' => 'nullable|string',
            'default_country_code' => 'nullable|string',
            'twilio_account_sid' => 'nullable|string',
            'twilio_auth_token' => 'nullable|string',
            'vonage_api_key' => 'nullable|string',
            'vonage_api_secret' => 'nullable|string',
            'webhook_secret' => 'nullable|string',
            'events' => 'nullable',
            'templates' => 'nullable',
            'otp_enabled' => 'nullable',
            'rate_limit_per_hour' => 'nullable',
            'daily_cap' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $data), 'SMS notification settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'SMS notification status');
    }

    public function messages(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $result = $this->service->messages(
            $scope,
            $this->intQuery($request, 'limit', 50),
            $this->intQuery($request, 'offset', 0),
            $this->stringQuery($request, 'status'),
            $this->stringQuery($request, 'event_type')
        );
        return $this->success($result + ['table' => $this->messagesTable($result['messages'])], 'SMS delivery log');
    }

    public function consents(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $result = $this->service->consents(
            $scope,
            $this->intQuery($request, 'limit', 50),
            $this->intQuery($request, 'offset', 0),
            $this->stringQuery($request, 'status')
        );
        return $this->success($result, 'SMS consents');
    }

    public function testSend(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'phone' => 'required|string',
            'locale' => 'nullable|string',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->sendTest(
                $scope,
                Arr::str($data, 'phone'),
                Arr::str($data, 'locale', $scope->locale)
            );
            return $this->success($result, 'SMS test message sent');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\DomainException $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function retry(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->retryMessage($scope, Arr::requiredParam($request, 'id')),
                'SMS message retried'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\DomainException $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function processRetries(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['limit' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $limit = is_numeric($data['limit'] ?? null) ? (int) $data['limit'] : 50;
        return $this->success($this->service->processDueRetries($scope, $limit), 'SMS retries processed');
    }

    public function adminOptOut(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['phone' => 'required|string']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->optOut($scope, Arr::str($data, 'phone'), 'admin'), 'SMS opt-out recorded');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    // -- storefront / public ---------------------------------------------------------

    public function publicConfig(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->publicConfig($scope), 'SMS notification config');
    }

    public function consent(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'phone' => 'required|string',
            'locale' => 'nullable|string',
            'consent' => 'nullable',
            'source' => 'nullable|string',
            'cart_id' => 'nullable|string',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            // Customer linkage is derived server-side from the signed-in
            // user (optional-auth); a customer_id in the body is never trusted.
            $customerId = $this->signedInCustomerId($request);
            $cartId = Arr::str($data, 'cart_id');
            $result = $this->service->optIn(
                $scope,
                Arr::str($data, 'phone'),
                Arr::str($data, 'locale', $scope->locale),
                ($data['consent'] ?? false) === true,
                Arr::str($data, 'source', 'checkout'),
                $cartId !== '' ? $cartId : null,
                $customerId
            );
            return $this->success($result, 'SMS consent recorded');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function optOut(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['phone' => 'required|string']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->optOut($scope, Arr::str($data, 'phone')), 'SMS opt-out recorded');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function myConsent(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $customerId = $this->signedInCustomerId($request);
        $consent = $customerId !== null ? $this->service->consentForCustomer($scope, $customerId) : null;
        return $this->success(
            ['consent' => $consent, 'config' => $this->service->publicConfig($scope)],
            'SMS consent status'
        );
    }

    public function otpSend(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'phone' => 'required|string',
            'locale' => 'nullable|string',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->sendOtp($scope, Arr::str($data, 'phone'), Arr::str($data, 'locale', $scope->locale));
            return $this->success($result, 'SMS verification code sent');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\DomainException $exception) {
            return $this->error($exception->getMessage(), 429);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function otpVerify(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'phone' => 'required|string',
            'code' => 'required|string',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $result = $this->service->verifyOtp($scope, Arr::str($data, 'phone'), Arr::str($data, 'code'));
        return $this->success($result, $result['valid'] ? 'SMS code verified' : 'SMS code rejected');
    }

    public function webhook(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $rawBody = Request::getRawBodyCache() ?? (string) json_encode($request->body(), JSON_UNESCAPED_SLASHES);
        try {
            return $this->success(
                $this->service->handleWebhook($scope, $rawBody, $request->headers()),
                'SMS webhook handled'
            );
        } catch (\DomainException $exception) {
            return $this->error($exception->getMessage(), 401);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    // -- helpers ------------------------------------------------------------------------

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function signedInCustomerId(Request $request): ?string
    {
        $user = $request->user();
        $email = is_array($user) && is_string($user['email'] ?? null) ? $user['email'] : '';
        if ($email === '') {
            return null;
        }
        try {
            $customers = Customer::query()->where('email', $email)->get();
        } catch (\Throwable) {
            return null;
        }
        $customer = $customers[0] ?? null;
        if ($customer === null) {
            return null;
        }
        $id = Arr::str(Arr::row($customer), 'id');
        return $id !== '' ? $id : null;
    }

    private function intQuery(Request $request, string $key, int $default): int
    {
        $value = $request->query($key);
        return is_numeric($value) ? (int) $value : $default;
    }

    private function stringQuery(Request $request, string $key): string
    {
        $value = $request->query($key);
        return is_string($value) ? substr(trim($value), 0, 32) : '';
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'sender_id', 'label' => 'Sender ID'],
            ['key' => 'otp_enabled', 'label' => 'OTP'],
            ['key' => 'rate_limit_per_hour', 'label' => 'Rate limit / hour'],
            ['key' => 'daily_cap', 'label' => 'Daily cap'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'provider' => $this->cell($settings['provider'] ?? null),
            'sender_id' => $this->cell($settings['sender_id'] ?? null),
            'otp_enabled' => ($settings['otp_enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'rate_limit_per_hour' => $this->cell($settings['rate_limit_per_hour'] ?? null),
            'daily_cap' => $this->cell($settings['daily_cap'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $messages = is_array($status['messages'] ?? null) ? $status['messages'] : [];
        $consents = is_array($status['consents'] ?? null) ? $status['consents'] : [];
        $columns = [
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'sent', 'label' => 'Sent'],
            ['key' => 'delivered', 'label' => 'Delivered'],
            ['key' => 'failed', 'label' => 'Failed'],
            ['key' => 'opted_in', 'label' => 'Opted in'],
            ['key' => 'opted_out', 'label' => 'Opted out'],
        ];
        $row = [
            'provider' => $this->cell($status['provider'] ?? null),
            'configured' => ($status['configured'] ?? false) === true ? 'Yes' : 'No',
            'sent' => $this->cell($messages['sent'] ?? null),
            'delivered' => $this->cell($messages['delivered'] ?? null),
            'failed' => $this->cell($messages['failed'] ?? null),
            'opted_in' => $this->cell($consents['opted_in'] ?? null),
            'opted_out' => $this->cell($consents['opted_out'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function messagesTable(array $messages): array
    {
        $columns = [
            ['key' => 'created_at', 'label' => 'Created'],
            ['key' => 'event_type', 'label' => 'Event'],
            ['key' => 'phone', 'label' => 'Phone'],
            ['key' => 'locale', 'label' => 'Locale'],
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'body', 'label' => 'Message'],
        ];
        $rows = [];
        foreach ($messages as $message) {
            $rows[] = [
                'created_at' => $this->cell($message['created_at'] ?? null),
                'event_type' => $this->cell($message['event_type'] ?? null),
                'phone' => $this->cell($message['phone'] ?? null),
                'locale' => $this->cell($message['locale'] ?? null),
                'provider' => $this->cell($message['provider'] ?? null),
                'status' => $this->cell($message['status'] ?? null),
                'body' => $this->cell($message['body'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
