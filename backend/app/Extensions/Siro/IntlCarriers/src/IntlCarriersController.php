<?php

declare(strict_types=1);

namespace App\Extensions\Siro\IntlCarriers;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate scope -> service.
 * Served under /api/ext/siro/intl-carriers/.
 *
 * Admin panels are the generic manifest table panels: GET admin/settings
 * and GET admin/shipments return a localized `table` alongside the data.
 * Test quote / tracking / label purchase are admin POST endpoints (the
 * generic panel is read-only, so actions live on the API surface).
 */
final class IntlCarriersController extends Controller
{
    /** @var array<string, array<string, string>> admin table labels per locale */
    private const LABELS = [
        'en' => ['carrier' => 'Carrier', 'enabled' => 'Enabled', 'disabled' => 'Disabled', 'mode' => 'Mode', 'origin' => 'Origin', 'credentials' => 'Credentials', 'set' => 'Set', 'not_set' => 'Not set', 'services' => 'Services', 'all_services' => 'All services', 'tracking' => 'Tracking number', 'service' => 'Service', 'destination' => 'Destination', 'status' => 'Status', 'amount' => 'Amount', 'order_ref' => 'Order ref'],
        'vi' => ['carrier' => 'Hãng vận chuyển', 'enabled' => 'Đã bật', 'disabled' => 'Đã tắt', 'mode' => 'Chế độ', 'origin' => 'Nơi gửi', 'credentials' => 'Thông tin xác thực', 'set' => 'Đã nhập', 'not_set' => 'Chưa nhập', 'services' => 'Dịch vụ', 'all_services' => 'Tất cả dịch vụ', 'tracking' => 'Mã vận đơn', 'service' => 'Dịch vụ', 'destination' => 'Nơi nhận', 'status' => 'Trạng thái', 'amount' => 'Số tiền', 'order_ref' => 'Mã đơn'],
        'de' => ['carrier' => 'Versanddienstleister', 'enabled' => 'Aktiviert', 'disabled' => 'Deaktiviert', 'mode' => 'Modus', 'origin' => 'Ursprung', 'credentials' => 'Zugangsdaten', 'set' => 'Gesetzt', 'not_set' => 'Nicht gesetzt', 'services' => 'Leistungen', 'all_services' => 'Alle Leistungen', 'tracking' => 'Sendungsnummer', 'service' => 'Leistung', 'destination' => 'Ziel', 'status' => 'Status', 'amount' => 'Betrag', 'order_ref' => 'Bestellreferenz'],
        'ja' => ['carrier' => '配送業者', 'enabled' => '有効', 'disabled' => '無効', 'mode' => 'モード', 'origin' => '発送元', 'credentials' => '認証情報', 'set' => '設定済み', 'not_set' => '未設定', 'services' => 'サービス', 'all_services' => '全サービス', 'tracking' => '追跡番号', 'service' => 'サービス', 'destination' => '配送先', 'status' => 'ステータス', 'amount' => '金額', 'order_ref' => '注文参照'],
        'zh' => ['carrier' => '承运商', 'enabled' => '已启用', 'disabled' => '已停用', 'mode' => '模式', 'origin' => '始发地', 'credentials' => '凭据', 'set' => '已设置', 'not_set' => '未设置', 'services' => '服务', 'all_services' => '全部服务', 'tracking' => '运单号', 'service' => '服务', 'destination' => '目的地', 'status' => '状态', 'amount' => '金额', 'order_ref' => '订单参考'],
    ];

    public function __construct(private readonly IntlCarriersService $service = new IntlCarriersService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($scope, $settings['carriers'])], 'International carrier settings');
    }

    public function updateSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $this->body($request)), 'International carrier settings saved');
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
        }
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

    public function cancelLabel(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->cancelLabel($scope, $this->body($request)), 'Label cancelled');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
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
            'Carrier shipments',
        );
    }

    public function publicSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->publicData($scope), 'International carriers');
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
     * @param list<array<string, mixed>> $carriers
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(CommerceScope $scope, array $carriers): array
    {
        $labels = self::LABELS[$scope->locale] ?? self::LABELS['en'];
        $columns = [
            ['key' => 'carrier', 'label' => $labels['carrier']],
            ['key' => 'enabled', 'label' => $labels['enabled']],
            ['key' => 'mode', 'label' => $labels['mode']],
            ['key' => 'origin', 'label' => $labels['origin']],
            ['key' => 'credentials', 'label' => $labels['credentials']],
            ['key' => 'services', 'label' => $labels['services']],
        ];
        $rows = [];
        foreach ($carriers as $carrier) {
            $services = $carrier['services'] ?? [];
            $rows[] = [
                'carrier' => $this->cell($carrier['label'] ?? null),
                'enabled' => ($carrier['enabled'] ?? false) === true ? $labels['enabled'] : $labels['disabled'],
                'mode' => $this->cell($carrier['mode'] ?? null),
                'origin' => $this->cell($carrier['origin_country'] ?? null),
                'credentials' => ($carrier['api_key_set'] ?? false) === true ? $labels['set'] : $labels['not_set'],
                'services' => is_array($services) && $services !== []
                    ? implode(', ', array_filter($services, 'is_string'))
                    : $labels['all_services'],
            ];
        }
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
            ['key' => 'amount', 'label' => $labels['amount']],
            ['key' => 'order_ref', 'label' => $labels['order_ref']],
        ];
        $rows = [];
        foreach ($shipments as $shipment) {
            $amount = is_int($shipment['amount_minor'] ?? null) ? $shipment['amount_minor'] : 0;
            $rows[] = [
                'tracking' => $this->cell($shipment['tracking_number'] ?? null),
                'carrier' => $this->cell($shipment['carrier'] ?? null),
                'service' => $this->cell($shipment['service'] ?? null),
                'destination' => $this->cell($shipment['destination_country'] ?? null),
                'status' => $this->cell($shipment['status'] ?? null),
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
