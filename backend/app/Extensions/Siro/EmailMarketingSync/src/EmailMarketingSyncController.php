<?php

declare(strict_types=1);

namespace App\Extensions\Siro\EmailMarketingSync;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class EmailMarketingSyncController extends Controller
{
    public function __construct(private readonly EmailMarketingSyncService $service = new EmailMarketingSyncService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Email marketing settings');
    }

    public function update(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'enabled' => 'nullable',
            'provider' => 'nullable|string|max:16',
            'klaviyo_api_key' => 'nullable|string|max:512',
            'klaviyo_list_id' => 'nullable|string|max:64',
            'mailchimp_api_key' => 'nullable|string|max:512',
            'mailchimp_audience_id' => 'nullable|string|max:64',
            'mailchimp_server_prefix' => 'nullable|string|max:16',
            'double_opt_in' => 'nullable',
            'webhook_secret' => 'nullable|string|max:512',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Email marketing settings saved');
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
        return $this->success($status + ['table' => $this->statusTable($status)], 'Email marketing status');
    }

    public function syncSubscribers(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['limit' => 'nullable']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $limit = is_numeric($data['limit'] ?? null) ? (int) $data['limit'] : 100;
            return $this->success($this->service->syncFromEmailCapture($scope, $limit), 'Email marketing subscribers synced');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function subscribe(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'email' => 'required|string|max:254',
            'source' => 'nullable|string|max:32',
            'marketing_consent' => 'nullable',
            'customer_id' => 'nullable|string|max:64',
            'session_id' => 'nullable|string|max:128',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->subscribe(
                $scope,
                is_string($data['email'] ?? null) ? $data['email'] : '',
                is_string($data['source'] ?? null) ? $data['source'] : 'storefront',
                ($data['marketing_consent'] ?? false) === true,
                is_string($data['customer_id'] ?? null) ? $data['customer_id'] : null,
                is_string($data['session_id'] ?? null) ? $data['session_id'] : null
            );
            return $this->success($result, 'Email marketing subscription synced');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function trackEvent(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate([
            'email' => 'required|string|max:254',
            'event_type' => 'required|string|max:32',
            'properties' => 'nullable',
            'value_minor' => 'nullable',
            'currency' => 'nullable|string|max:3',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {

            /** @var array<string, mixed> $properties */

            $properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];
            $result = $this->service->trackEvent(
                $scope,
                is_string($data['email'] ?? null) ? $data['email'] : '',
                is_string($data['event_type'] ?? null) ? $data['event_type'] : '',
                $properties,
                is_numeric($data['value_minor'] ?? null) ? (int) $data['value_minor'] : null,
                is_string($data['currency'] ?? null) ? $data['currency'] : ''
            );
            return $this->success($result, 'Email marketing event synced');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function unsubscribe(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['email' => 'required|string|max:254']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $email = is_string($data['email'] ?? null) ? $data['email'] : '';
            return $this->success($this->service->unsubscribe($scope, $email), 'Email marketing subscriber unsubscribed');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function unsubscribeWebhook(Request $request): Response
    {

        /** @var array<string, mixed> $data */

        $data = $request->validate(['email' => 'required|string|max:254']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $email = is_string($data['email'] ?? null) ? $data['email'] : '';
            $secret = $request->header('X-Webhook-Secret') ?? '';
            return $this->success(
                $this->service->unsubscribeWebhook($scope, $email, $secret),
                'Email marketing unsubscribe recorded'
            );
        } catch (\DomainException $exception) {
            return $this->error($exception->getMessage(), 401);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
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
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'klaviyo_api_key', 'label' => 'Klaviyo key'],
            ['key' => 'klaviyo_list_id', 'label' => 'Klaviyo list'],
            ['key' => 'mailchimp_api_key', 'label' => 'Mailchimp key'],
            ['key' => 'mailchimp_audience_id', 'label' => 'Mailchimp audience'],
            ['key' => 'mailchimp_server_prefix', 'label' => 'Mailchimp server'],
            ['key' => 'double_opt_in', 'label' => 'Double opt-in'],
            ['key' => 'webhook_secret', 'label' => 'Webhook secret'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'provider' => $this->cell($settings['provider'] ?? null),
            'klaviyo_api_key' => $this->cell($settings['klaviyo_api_key'] ?? null),
            'klaviyo_list_id' => $this->cell($settings['klaviyo_list_id'] ?? null),
            'mailchimp_api_key' => $this->cell($settings['mailchimp_api_key'] ?? null),
            'mailchimp_audience_id' => $this->cell($settings['mailchimp_audience_id'] ?? null),
            'mailchimp_server_prefix' => $this->cell($settings['mailchimp_server_prefix'] ?? null),
            'double_opt_in' => ($settings['double_opt_in'] ?? true) === true ? 'Required' : 'Off',
            'webhook_secret' => $this->cell($settings['webhook_secret'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $subscribers = is_array($status['subscribers'] ?? null) ? $status['subscribers'] : [];
        $columns = [
            ['key' => 'provider', 'label' => 'Provider'],
            ['key' => 'configured', 'label' => 'Configured'],
            ['key' => 'pending', 'label' => 'Pending'],
            ['key' => 'subscribed', 'label' => 'Subscribed'],
            ['key' => 'unsubscribed', 'label' => 'Unsubscribed'],
            ['key' => 'failed', 'label' => 'Failed'],
            ['key' => 'events_synced', 'label' => 'Events synced'],
        ];
        $row = [
            'provider' => $this->cell($status['provider'] ?? null),
            'configured' => ($status['configured'] ?? false) === true ? 'Yes' : 'No',
            'pending' => $this->cell($subscribers['pending'] ?? null),
            'subscribed' => $this->cell($subscribers['subscribed'] ?? null),
            'unsubscribed' => $this->cell($subscribers['unsubscribed'] ?? null),
            'failed' => $this->cell($subscribers['failed'] ?? null),
            'events_synced' => $this->cell($status['events_synced'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
