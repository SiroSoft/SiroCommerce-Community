<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShippoShipping;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate scope -> service.
 * Served under /api/ext/siro/shippo-shipping/.
 *
 * Admin panels are the generic manifest table panels: GET admin/settings
 * and GET admin/shipments return a localized `table` alongside the data.
 * Test quote / label / refund / tracking are admin POST endpoints (the
 * generic panel is read-only, so actions live on the API surface and in
 * the dedicated admin page). The tracking webhook takes its scope from
 * the URL path because Shippo cannot send scope headers.
 */
final class ShippoController extends Controller
{
    /** @var array<string, array<string, string>> admin table labels per locale */
    private const LABELS = [
        'en' => ['enabled' => 'Enabled', 'disabled' => 'Disabled', 'mode' => 'Mode', 'token' => 'API token', 'set' => 'Set', 'not_set' => 'Not set', 'origin' => 'Origin', 'carriers' => 'Carriers', 'all_carriers' => 'All carriers', 'tracking' => 'Tracking number', 'carrier' => 'Carrier', 'service' => 'Service', 'destination' => 'Destination', 'status' => 'Status', 'tracking_status' => 'Tracking status', 'amount' => 'Amount', 'order_ref' => 'Order ref'],
        'vi' => ['enabled' => 'Đã bật', 'disabled' => 'Đã tắt', 'mode' => 'Chế độ', 'token' => 'API token', 'set' => 'Đã nhập', 'not_set' => 'Chưa nhập', 'origin' => 'Nơi gửi', 'carriers' => 'Hãng vận chuyển', 'all_carriers' => 'Tất cả hãng', 'tracking' => 'Mã vận đơn', 'carrier' => 'Hãng', 'service' => 'Dịch vụ', 'destination' => 'Nơi nhận', 'status' => 'Trạng thái', 'tracking_status' => 'Trạng thái vận chuyển', 'amount' => 'Số tiền', 'order_ref' => 'Mã đơn'],
        'de' => ['enabled' => 'Aktiviert', 'disabled' => 'Deaktiviert', 'mode' => 'Modus', 'token' => 'API-Token', 'set' => 'Gesetzt', 'not_set' => 'Nicht gesetzt', 'origin' => 'Ursprung', 'carriers' => 'Versanddienstleister', 'all_carriers' => 'Alle Dienstleister', 'tracking' => 'Sendungsnummer', 'carrier' => 'Dienstleister', 'service' => 'Leistung', 'destination' => 'Ziel', 'status' => 'Status', 'tracking_status' => 'Sendungsstatus', 'amount' => 'Betrag', 'order_ref' => 'Bestellreferenz'],
        'ja' => ['enabled' => '有効', 'disabled' => '無効', 'mode' => 'モード', 'token' => 'APIトークン', 'set' => '設定済み', 'not_set' => '未設定', 'origin' => '発送元', 'carriers' => '配送業者', 'all_carriers' => '全業者', 'tracking' => '追跡番号', 'carrier' => '業者', 'service' => 'サービス', 'destination' => '配送先', 'status' => 'ステータス', 'tracking_status' => '配送ステータス', 'amount' => '金額', 'order_ref' => '注文参照'],
        'zh' => ['enabled' => '已启用', 'disabled' => '已停用', 'mode' => '模式', 'token' => 'API 令牌', 'set' => '已设置', 'not_set' => '未设置', 'origin' => '始发地', 'carriers' => '承运商', 'all_carriers' => '全部承运商', 'tracking' => '运单号', 'carrier' => '承运商', 'service' => '服务', 'destination' => '目的地', 'status' => '状态', 'tracking_status' => '运输状态', 'amount' => '金额', 'order_ref' => '订单参考'],
    ];

    public function __construct(private readonly ShippoService $service = new ShippoService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($scope, $settings)], 'Shippo settings');
    }

    public function updateSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $this->body($request)), 'Shippo settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function testQuote(Request $request): Response
    {
        return $this->quote($request, true);
    }

    public function publicQuote(Request $request): Response
    {
        return $this->quote($request, false);
    }

    public function purchaseLabel(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->purchaseLabel($scope, $this->body($request)), 'Label purchased');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function refundLabel(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->refundLabel($scope, $this->body($request)), 'Label refund requested');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function track(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->track($scope, $this->body($request)), 'Tracking');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function shipments(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $shipments = $this->service->shipments($scope);
        return $this->success(
            ['shipments' => $shipments, 'table' => $this->shipmentsTable($scope, $shipments)],
            'Shippo shipments',
        );
    }

    public function publicSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->publicData($scope), 'Shippo shipping');
    }

    /**
     * Shippo tracking webhook. Scope comes from the URL path; the shared
     * secret from `?secret=` (Shippo cannot send custom headers) or the
     * X-Shippo-Webhook-Secret header.
     */
    public function webhook(Request $request): Response
    {
        $storeId = $request->param('store_id', '');
        $channelId = $request->param('channel_id', '');
        if (!is_string($storeId) || !is_string($channelId) || $storeId === '' || $channelId === '') {
            return $this->error('webhook scope is required', 400);
        }
        $scope = new CommerceScope($storeId, $channelId, 'en', 'USD');
        $secret = $request->query('secret');
        if (!is_string($secret) || $secret === '') {
            $header = $request->header('x-shippo-webhook-secret', '');
            $secret = is_string($header) ? $header : '';
        }
        try {
            return $this->success(
                $this->service->handleWebhook($scope, $this->body($request), $secret),
                'Shippo webhook processed',
            );
        } catch (\PDOException) {
            // PDOException extends RuntimeException, so it must be caught
            // before the secret-mismatch branch below.
            return $this->error('webhook could not be processed', 500);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 401);
        } catch (\Throwable) {
            // Non-duplicate DB failure: 500 so Shippo retries instead of
            // the event being acked and lost. No internals in the body.
            return $this->error('webhook could not be processed', 500);
        }
    }

    private function quote(Request $request, bool $adminTest): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->quote($scope, $this->body($request), $adminTest), 'Shipping quote');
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

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        return $request->body();
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(CommerceScope $scope, array $settings): array
    {
        $labels = self::LABELS[$scope->locale] ?? self::LABELS['en'];
        $columns = [
            ['key' => 'enabled', 'label' => $labels['enabled']],
            ['key' => 'mode', 'label' => $labels['mode']],
            ['key' => 'token', 'label' => $labels['token']],
            ['key' => 'origin', 'label' => $labels['origin']],
            ['key' => 'carriers', 'label' => $labels['carriers']],
        ];
        $carriers = $settings['carriers'] ?? [];
        $rows = [[
            'enabled' => ($settings['enabled'] ?? false) === true ? $labels['enabled'] : $labels['disabled'],
            'mode' => $this->cell($settings['mode'] ?? null),
            'token' => ($settings['api_token_set'] ?? false) === true ? $labels['set'] : $labels['not_set'],
            'origin' => $this->cell($settings['origin_country'] ?? null),
            'carriers' => is_array($carriers) && $carriers !== []
                ? implode(', ', array_filter($carriers, 'is_string'))
                : $labels['all_carriers'],
        ]];
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $shipments
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function shipmentsTable(CommerceScope $scope, array $shipments): array
    {
        $labels = self::LABELS[$scope->locale] ?? self::LABELS['en'];
        $columns = [
            ['key' => 'tracking', 'label' => $labels['tracking']],
            ['key' => 'carrier', 'label' => $labels['carrier']],
            ['key' => 'service', 'label' => $labels['service']],
            ['key' => 'destination', 'label' => $labels['destination']],
            ['key' => 'status', 'label' => $labels['status']],
            ['key' => 'tracking_status', 'label' => $labels['tracking_status']],
            ['key' => 'amount', 'label' => $labels['amount']],
            ['key' => 'order_ref', 'label' => $labels['order_ref']],
        ];
        $rows = [];
        foreach ($shipments as $shipment) {
            $amount = is_int($shipment['amount_minor'] ?? null) ? $shipment['amount_minor'] : 0;
            $rows[] = [
                'tracking' => $this->cell($shipment['tracking_number'] ?? null),
                'carrier' => $this->cell($shipment['carrier_label'] ?? ($shipment['carrier'] ?? null)),
                'service' => $this->cell($shipment['service_label'] ?? ($shipment['service'] ?? null)),
                'destination' => $this->cell($shipment['destination_country'] ?? null),
                'status' => $this->cell($shipment['status'] ?? null),
                'tracking_status' => $this->cell($shipment['tracking_status'] ?? null),
                'amount' => $amount . ' ' . $this->cell($shipment['currency'] ?? null),
                'order_ref' => $this->cell($shipment['order_ref'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
