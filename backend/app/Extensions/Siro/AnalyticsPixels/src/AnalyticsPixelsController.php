<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AnalyticsPixels;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Thin HTTP layer: validate -> service. Served under /api/ext/siro/analytics-pixels/. */
final class AnalyticsPixelsController extends Controller
{
    public function __construct(private readonly AnalyticsPixelsService $service = new AnalyticsPixelsService())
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
        return $this->success($settings + ['table' => $this->table($settings)], 'Analytics pixel settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'ga4_measurement_id' => 'nullable|string|max:32',
            'meta_pixel_id' => 'nullable',
            'tiktok_pixel_id' => 'nullable|string|max:64',
            'pinterest_tag_id' => 'nullable',
            'consent_required' => 'nullable',
        ]);
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Analytics pixel settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function publicSettings(Request $request): Response
    {
        try {
            $scope = CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
        return $this->success($this->service->publicData($scope), 'Analytics pixels');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function table(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'ga4_measurement_id', 'label' => 'GA4 measurement ID'],
            ['key' => 'meta_pixel_id', 'label' => 'Meta pixel ID'],
            ['key' => 'tiktok_pixel_id', 'label' => 'TikTok pixel ID'],
            ['key' => 'pinterest_tag_id', 'label' => 'Pinterest tag ID'],
            ['key' => 'consent_required', 'label' => 'Consent required'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'ga4_measurement_id' => $this->cell($settings['ga4_measurement_id'] ?? null),
            'meta_pixel_id' => $this->cell($settings['meta_pixel_id'] ?? null),
            'tiktok_pixel_id' => $this->cell($settings['tiktok_pixel_id'] ?? null),
            'pinterest_tag_id' => $this->cell($settings['pinterest_tag_id'] ?? null),
            'consent_required' => ($settings['consent_required'] ?? true) === true ? 'Required' : 'Not required',
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    private function cell(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
