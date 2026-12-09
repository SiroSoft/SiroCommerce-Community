<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TaxAutomation;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Thin HTTP layer: validate scope -> service.
 * Served under /api/ext/siro/tax-automation/.
 *
 * Admin panels are the generic manifest table panels (settings, rates, OSS
 * position) with labels localized by scope locale; calculation is an API
 * action (admin test/record + public checkout-facing calculate).
 */
final class TaxAutomationController extends Controller
{
    /** @var array<string, array<string, string>> admin table labels per locale */
    private const LABELS = [
        'en' => ['enabled' => 'Enabled', 'disabled' => 'Disabled', 'provider' => 'Provider', 'mode' => 'Mode', 'origin' => 'Origin country', 'credentials' => 'Credentials', 'set' => 'Set', 'not_set' => 'Not set', 'oss' => 'OSS', 'threshold' => 'OSS threshold', 'country' => 'Country', 'tax_class' => 'Tax class', 'rate' => 'Rate (basis points)', 'label' => 'Label', 'destination' => 'Destination', 'amount' => 'Amount', 'sales' => 'Sales', 'ytd' => 'Year to date', 'remaining' => 'Remaining', 'exceeded' => 'Exceeded', 'yes' => 'Yes', 'no' => 'No'],
        'vi' => ['enabled' => 'Đã bật', 'disabled' => 'Đã tắt', 'provider' => 'Nhà cung cấp', 'mode' => 'Chế độ', 'origin' => 'Quốc gia gửi', 'credentials' => 'Thông tin xác thực', 'set' => 'Đã nhập', 'not_set' => 'Chưa nhập', 'oss' => 'OSS', 'threshold' => 'Ngưỡng OSS', 'country' => 'Quốc gia', 'tax_class' => 'Nhóm thuế', 'rate' => 'Thuế suất (điểm cơ bản)', 'label' => 'Nhãn', 'destination' => 'Nơi nhận', 'amount' => 'Số tiền', 'sales' => 'Số giao dịch', 'ytd' => 'Từ đầu năm', 'remaining' => 'Còn lại', 'exceeded' => 'Đã vượt ngưỡng', 'yes' => 'Có', 'no' => 'Không'],
        'de' => ['enabled' => 'Aktiviert', 'disabled' => 'Deaktiviert', 'provider' => 'Anbieter', 'mode' => 'Modus', 'origin' => 'Ursprungsland', 'credentials' => 'Zugangsdaten', 'set' => 'Gesetzt', 'not_set' => 'Nicht gesetzt', 'oss' => 'OSS', 'threshold' => 'OSS-Schwelle', 'country' => 'Land', 'tax_class' => 'Steuerklasse', 'rate' => 'Satz (Basispunkte)', 'label' => 'Bezeichnung', 'destination' => 'Ziel', 'amount' => 'Betrag', 'sales' => 'Verkäufe', 'ytd' => 'Seit Jahresbeginn', 'remaining' => 'Verbleibend', 'exceeded' => 'Überschritten', 'yes' => 'Ja', 'no' => 'Nein'],
        'ja' => ['enabled' => '有効', 'disabled' => '無効', 'provider' => 'プロバイダー', 'mode' => 'モード', 'origin' => '発送元国', 'credentials' => '認証情報', 'set' => '設定済み', 'not_set' => '未設定', 'oss' => 'OSS', 'threshold' => 'OSSしきい値', 'country' => '国', 'tax_class' => '税区分', 'rate' => '税率（ベーシスポイント）', 'label' => 'ラベル', 'destination' => '配送先', 'amount' => '金額', 'sales' => '販売数', 'ytd' => '年初来', 'remaining' => '残り', 'exceeded' => '超過', 'yes' => 'はい', 'no' => 'いいえ'],
        'zh' => ['enabled' => '已启用', 'disabled' => '已停用', 'provider' => '服务商', 'mode' => '模式', 'origin' => '始发国家', 'credentials' => '凭据', 'set' => '已设置', 'not_set' => '未设置', 'oss' => 'OSS', 'threshold' => 'OSS阈值', 'country' => '国家', 'tax_class' => '税类', 'rate' => '税率（基点）', 'label' => '标签', 'destination' => '目的地', 'amount' => '金额', 'sales' => '销售笔数', 'ytd' => '年初至今', 'remaining' => '剩余', 'exceeded' => '已超限', 'yes' => '是', 'no' => '否'],
    ];

    public function __construct(private readonly TaxAutomationService $service = new TaxAutomationService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($scope, $settings)], 'Tax automation settings');
    }

    public function updateSettings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $this->body($request)), 'Tax automation settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function rates(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $rates = $this->service->rates($scope);
        return $this->success(['rates' => $rates, 'table' => $this->ratesTable($scope, $rates)], 'Tax rates');
    }

    public function saveRate(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveRate($scope, $this->body($request)), 'Tax rate saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deleteRate(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $id = $request->param('id');
        if (!is_string($id) || $id === '' || !$this->service->deleteRate($scope, $id)) {
            return $this->error('Tax rate not found', 404);
        }
        return $this->success(['deleted' => true], 'Tax rate deleted');
    }

    public function calculate(Request $request): Response
    {
        return $this->calculateInternal($request, true);
    }

    public function publicCalculate(Request $request): Response
    {
        return $this->calculateInternal($request, false);
    }

    public function oss(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->ossStatus($scope);
        return $this->success($status + ['table' => $this->ossTable($scope, $status)], 'OSS threshold status');
    }

    private function calculateInternal(Request $request, bool $admin): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->calculate($scope, $this->body($request), $admin), 'Tax calculation');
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
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(CommerceScope $scope, array $settings): array
    {
        $labels = self::LABELS[$scope->locale] ?? self::LABELS['en'];
        $threshold = is_int($settings['oss_threshold_minor'] ?? null) ? $settings['oss_threshold_minor'] : 0;
        return [
            'columns' => [
                ['key' => 'enabled', 'label' => $labels['enabled']],
                ['key' => 'provider', 'label' => $labels['provider']],
                ['key' => 'mode', 'label' => $labels['mode']],
                ['key' => 'origin', 'label' => $labels['origin']],
                ['key' => 'credentials', 'label' => $labels['credentials']],
                ['key' => 'oss', 'label' => $labels['oss']],
                ['key' => 'threshold', 'label' => $labels['threshold']],
            ],
            'rows' => [[
                'enabled' => ($settings['enabled'] ?? false) === true ? $labels['enabled'] : $labels['disabled'],
                'provider' => $this->cell($settings['provider'] ?? null),
                'mode' => $this->cell($settings['mode'] ?? null),
                'origin' => $this->cell($settings['origin_country'] ?? null),
                'credentials' => ($settings['api_key_set'] ?? false) === true ? $labels['set'] : $labels['not_set'],
                'oss' => ($settings['oss_enabled'] ?? false) === true ? $labels['enabled'] : $labels['disabled'],
                'threshold' => $threshold . ' ' . $this->cell($settings['oss_currency'] ?? null),
            ]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rates
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function ratesTable(CommerceScope $scope, array $rates): array
    {
        $labels = self::LABELS[$scope->locale] ?? self::LABELS['en'];
        $rows = [];
        foreach ($rates as $rate) {
            $rows[] = [
                'country' => $this->cell($rate['country'] ?? null),
                'tax_class' => $this->cell($rate['tax_class'] ?? null),
                'rate' => (is_int($rate['rate_basis_points'] ?? null) ? (string) $rate['rate_basis_points'] : '—'),
                'label' => $this->cell($rate['label'] ?? null),
            ];
        }
        return [
            'columns' => [
                ['key' => 'country', 'label' => $labels['country']],
                ['key' => 'tax_class', 'label' => $labels['tax_class']],
                ['key' => 'rate', 'label' => $labels['rate']],
                ['key' => 'label', 'label' => $labels['label']],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function ossTable(CommerceScope $scope, array $status): array
    {
        $labels = self::LABELS[$scope->locale] ?? self::LABELS['en'];
        $currency = $this->cell($status['currency'] ?? null);
        $rows = [[
            'destination' => '—',
            'amount' => (is_int($status['ytd_minor'] ?? null) ? (string) $status['ytd_minor'] : '0') . ' ' . $currency,
            'sales' => $labels['ytd'],
            'remaining' => (is_int($status['remaining_minor'] ?? null) ? (string) $status['remaining_minor'] : '0') . ' ' . $currency,
            'exceeded' => ($status['exceeded'] ?? false) === true ? $labels['yes'] : $labels['no'],
        ]];
        $byDestination = is_array($status['by_destination'] ?? null) ? $status['by_destination'] : [];
        foreach ($byDestination as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rows[] = [
                'destination' => $this->cell($entry['destination_country'] ?? null),
                'amount' => (is_int($entry['amount_minor'] ?? null) ? (string) $entry['amount_minor'] : '0') . ' ' . $currency,
                'sales' => is_int($entry['sales'] ?? null) ? (string) $entry['sales'] : '0',
                'remaining' => '—',
                'exceeded' => '—',
            ];
        }
        return [
            'columns' => [
                ['key' => 'destination', 'label' => $labels['destination']],
                ['key' => 'amount', 'label' => $labels['amount']],
                ['key' => 'sales', 'label' => $labels['sales']],
                ['key' => 'remaining', 'label' => $labels['remaining']],
                ['key' => 'exceeded', 'label' => $labels['exceeded']],
            ],
            'rows' => $rows,
        ];
    }

    private function cell(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
