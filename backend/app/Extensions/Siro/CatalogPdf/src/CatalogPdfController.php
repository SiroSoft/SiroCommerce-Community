<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CatalogPdf;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Admin HTTP surface for siro/catalog-pdf. Every route requires the
 * catalog-pdf:manage capability (owner/admin hold it via RULE-E7);
 * there is no public/storefront contract — a catalog PDF is a merchant
 * document, generated and downloaded from admin only.
 */
final class CatalogPdfController extends Controller
{
    public function __construct(private readonly CatalogPdfService $service = new CatalogPdfService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings, $scope->locale)], 'Catalog PDF settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'title' => 'nullable|string|max:160',
            'subtitle' => 'nullable|string|max:255',
            'max_products' => 'nullable',
            'include_price' => 'nullable',
            'include_sku' => 'nullable',
            'include_description' => 'nullable',
            'include_image' => 'nullable',
            'font_regular_path' => 'nullable|string|max:512',
            'font_bold_path' => 'nullable|string|max:512',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveSettings($scope, $data), 'Catalog PDF settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function options(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $locale = $request->query('locale');
        $currency = $request->query('currency');
        try {
            return $this->success(
                $this->service->options(
                    $scope,
                    is_string($locale) && $locale !== '' ? $locale : $scope->locale,
                    is_string($currency) && $currency !== '' ? $currency : $scope->currency,
                ),
                'Catalog PDF options'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['stats' => $this->statusStats($status, $scope->locale)], 'Catalog PDF status');
    }

    public function generations(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $generations = $this->service->generations($scope);
        return $this->success(
            ['generations' => $generations, 'table' => $this->generationsTable($generations, $scope->locale)],
            'Catalog PDF generations'
        );
    }

    /**
     * Generate and download the catalog PDF in one admin action. The
     * generation summary travels in X-Catalog-* headers so the admin UI
     * can report pages/products/image failures without a second call.
     */
    public function generate(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'category_id' => 'nullable|string|max:64',
            'locale' => 'nullable|string|max:10',
            'currency' => 'nullable|string|max:3',
            'title' => 'nullable|string|max:160',
            'include_price' => 'nullable',
            'include_sku' => 'nullable',
            'include_description' => 'nullable',
            'include_image' => 'nullable',
            'max_products' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->generate($scope, $data);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
        $generation = $result['generation'];
        $response = Response::raw($result['bytes'], 'application/pdf');
        $response->header('Content-Disposition', 'attachment; filename="' . $result['filename'] . '"');
        $response->header('Content-Length', (string) strlen($result['bytes']));
        $response->header('X-Catalog-Generation-Id', is_string($generation['id'] ?? null) ? $generation['id'] : '');
        $response->header('X-Catalog-Products', self::text($generation, 'product_count'));
        $response->header('X-Catalog-Pages', self::text($generation, 'page_count'));
        $response->header('X-Catalog-Images-Embedded', self::text($generation, 'images_embedded'));
        $response->header('X-Catalog-Images-Failed', self::text($generation, 'images_failed'));
        $response->header('X-Catalog-Prices-Unavailable', self::text($generation, 'prices_unavailable'));
        $response->header('X-Catalog-Missing-Glyphs', self::text($generation, 'missing_glyphs'));
        $response->header('X-Catalog-Truncated', ($generation['truncated'] ?? false) === true ? '1' : '0');
        return $response;
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_int($value) || is_string($value) ? (string) $value : '';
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
     * Panel table/stats labels in the admin scope locale, so the generic
     * extension panels do not leak English into a localized admin.
     *
     * @return array<string, string>
     */
    private static function labels(string $locale): array
    {
        $labels = [
            'en' => [
                'setting' => 'Setting', 'value' => 'Value', 'enabled' => 'Enabled', 'title' => 'Title',
                'max_products' => 'Max products', 'include_price' => 'Include price', 'include_sku' => 'Include SKU',
                'include_description' => 'Include description', 'include_image' => 'Include image',
                'font_regular' => 'Custom font (regular)', 'font_bold' => 'Custom font (bold)',
                'yes' => 'Yes', 'no' => 'No', 'catalog_default' => '(catalog default)',
                'bundled_regular' => '(bundled DejaVu Sans)', 'bundled_bold' => '(bundled DejaVu Sans Bold)',
                'generations' => 'Generations', 'last_generated' => 'Last generated',
                'last_products' => 'Last products', 'last_pages' => 'Last pages',
                'generated' => 'Generated', 'category' => 'Category', 'locale' => 'Locale',
                'currency' => 'Currency', 'products' => 'Products', 'pages' => 'Pages',
                'size_kb' => 'Size (KB)', 'file' => 'File', 'all' => 'All',
            ],
            'vi' => [
                'setting' => 'Cài đặt', 'value' => 'Giá trị', 'enabled' => 'Đang bật', 'title' => 'Tiêu đề',
                'max_products' => 'Số sản phẩm tối đa', 'include_price' => 'Gồm giá', 'include_sku' => 'Gồm SKU',
                'include_description' => 'Gồm mô tả', 'include_image' => 'Gồm ảnh',
                'font_regular' => 'Font tuỳ chỉnh (thường)', 'font_bold' => 'Font tuỳ chỉnh (đậm)',
                'yes' => 'Có', 'no' => 'Không', 'catalog_default' => '(mặc định danh mục)',
                'bundled_regular' => '(DejaVu Sans có sẵn)', 'bundled_bold' => '(DejaVu Sans Bold có sẵn)',
                'generations' => 'Số lần tạo', 'last_generated' => 'Lần tạo gần nhất',
                'last_products' => 'Sản phẩm lần gần nhất', 'last_pages' => 'Trang lần gần nhất',
                'generated' => 'Ngày tạo', 'category' => 'Danh mục', 'locale' => 'Ngôn ngữ',
                'currency' => 'Tiền tệ', 'products' => 'Sản phẩm', 'pages' => 'Trang',
                'size_kb' => 'Kích thước (KB)', 'file' => 'Tệp', 'all' => 'Tất cả',
            ],
            'de' => [
                'setting' => 'Einstellung', 'value' => 'Wert', 'enabled' => 'Aktiviert', 'title' => 'Titel',
                'max_products' => 'Max. Produkte', 'include_price' => 'Preis anzeigen', 'include_sku' => 'SKU anzeigen',
                'include_description' => 'Beschreibung anzeigen', 'include_image' => 'Bild anzeigen',
                'font_regular' => 'Eigene Schrift (normal)', 'font_bold' => 'Eigene Schrift (fett)',
                'yes' => 'Ja', 'no' => 'Nein', 'catalog_default' => '(Katalogstandard)',
                'bundled_regular' => '(mitgelieferte DejaVu Sans)', 'bundled_bold' => '(mitgelieferte DejaVu Sans Bold)',
                'generations' => 'Erstellungen', 'last_generated' => 'Zuletzt erstellt',
                'last_products' => 'Produkte zuletzt', 'last_pages' => 'Seiten zuletzt',
                'generated' => 'Erstellt', 'category' => 'Kategorie', 'locale' => 'Sprache',
                'currency' => 'Währung', 'products' => 'Produkte', 'pages' => 'Seiten',
                'size_kb' => 'Größe (KB)', 'file' => 'Datei', 'all' => 'Alle',
            ],
            'ja' => [
                'setting' => '設定', 'value' => '値', 'enabled' => '有効', 'title' => 'タイトル',
                'max_products' => '最大製品数', 'include_price' => '価格を含める', 'include_sku' => 'SKUを含める',
                'include_description' => '説明を含める', 'include_image' => '画像を含める',
                'font_regular' => 'カスタムフォント（通常）', 'font_bold' => 'カスタムフォント（太字）',
                'yes' => 'はい', 'no' => 'いいえ', 'catalog_default' => '（カタログ既定）',
                'bundled_regular' => '（同梱 DejaVu Sans）', 'bundled_bold' => '（同梱 DejaVu Sans Bold）',
                'generations' => '生成回数', 'last_generated' => '最終生成',
                'last_products' => '前回の製品数', 'last_pages' => '前回のページ数',
                'generated' => '生成日', 'category' => 'カテゴリ', 'locale' => '言語',
                'currency' => '通貨', 'products' => '製品', 'pages' => 'ページ',
                'size_kb' => 'サイズ (KB)', 'file' => 'ファイル', 'all' => 'すべて',
            ],
            'zh' => [
                'setting' => '设置', 'value' => '值', 'enabled' => '已启用', 'title' => '标题',
                'max_products' => '最大产品数', 'include_price' => '包含价格', 'include_sku' => '包含SKU',
                'include_description' => '包含描述', 'include_image' => '包含图片',
                'font_regular' => '自定义字体（常规）', 'font_bold' => '自定义字体（粗体）',
                'yes' => '是', 'no' => '否', 'catalog_default' => '（目录默认）',
                'bundled_regular' => '（内置 DejaVu Sans）', 'bundled_bold' => '（内置 DejaVu Sans Bold）',
                'generations' => '生成次数', 'last_generated' => '上次生成',
                'last_products' => '上次产品数', 'last_pages' => '上次页数',
                'generated' => '生成日期', 'category' => '类别', 'locale' => '语言',
                'currency' => '货币', 'products' => '产品', 'pages' => '页数',
                'size_kb' => '大小 (KB)', 'file' => '文件', 'all' => '全部',
            ],
        ];
        return $labels[$locale] ?? $labels['en'];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings, string $locale): array
    {
        $label = self::labels($locale);
        $bool = static fn (mixed $value): string => $value === true ? $label['yes'] : $label['no'];
        return [
            'columns' => [
                ['key' => 'key', 'label' => $label['setting']],
                ['key' => 'value', 'label' => $label['value']],
            ],
            'rows' => [
                ['key' => $label['enabled'], 'value' => $bool($settings['enabled'] ?? false)],
                ['key' => $label['title'], 'value' => is_string($settings['title'] ?? null) && $settings['title'] !== '' ? $settings['title'] : $label['catalog_default']],
                ['key' => $label['max_products'], 'value' => self::text($settings, 'max_products')],
                ['key' => $label['include_price'], 'value' => $bool($settings['include_price'] ?? false)],
                ['key' => $label['include_sku'], 'value' => $bool($settings['include_sku'] ?? false)],
                ['key' => $label['include_description'], 'value' => $bool($settings['include_description'] ?? false)],
                ['key' => $label['include_image'], 'value' => $bool($settings['include_image'] ?? false)],
                ['key' => $label['font_regular'], 'value' => is_string($settings['font_regular_path'] ?? null) && $settings['font_regular_path'] !== '' ? $settings['font_regular_path'] : $label['bundled_regular']],
                ['key' => $label['font_bold'], 'value' => is_string($settings['font_bold_path'] ?? null) && $settings['font_bold_path'] !== '' ? $settings['font_bold_path'] : $label['bundled_bold']],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $status
     * @return list<array{label: string, value: string}>
     */
    private function statusStats(array $status, string $locale): array
    {
        $label = self::labels($locale);
        return [
            ['label' => $label['enabled'], 'value' => ($status['enabled'] ?? false) === true ? $label['yes'] : $label['no']],
            ['label' => $label['generations'], 'value' => self::text($status, 'generations')],
            ['label' => $label['max_products'], 'value' => self::text($status, 'max_products')],
            ['label' => $label['last_generated'], 'value' => is_string($status['last_generation_at'] ?? null) ? $status['last_generation_at'] : '—'],
            ['label' => $label['last_products'], 'value' => ($status['last_product_count'] ?? null) !== null ? self::text($status, 'last_product_count') : '—'],
            ['label' => $label['last_pages'], 'value' => ($status['last_page_count'] ?? null) !== null ? self::text($status, 'last_page_count') : '—'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $generations
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function generationsTable(array $generations, string $locale): array
    {
        $label = self::labels($locale);
        $rows = [];
        foreach ($generations as $generation) {
            $rows[] = [
                'created_at' => is_string($generation['created_at'] ?? null) ? $generation['created_at'] : '',
                'category' => is_string($generation['category_name'] ?? null) ? $generation['category_name'] : $label['all'],
                'locale' => is_string($generation['locale'] ?? null) ? $generation['locale'] : '',
                'currency' => is_string($generation['currency'] ?? null) ? $generation['currency'] : '',
                'products' => self::text($generation, 'product_count'),
                'pages' => self::text($generation, 'page_count'),
                'size_kb' => is_int($generation['byte_size'] ?? null) ? (string) round($generation['byte_size'] / 1024) : '',
                'filename' => is_string($generation['filename'] ?? null) ? $generation['filename'] : '',
            ];
        }
        return [
            'columns' => [
                ['key' => 'created_at', 'label' => $label['generated']],
                ['key' => 'category', 'label' => $label['category']],
                ['key' => 'locale', 'label' => $label['locale']],
                ['key' => 'currency', 'label' => $label['currency']],
                ['key' => 'products', 'label' => $label['products']],
                ['key' => 'pages', 'label' => $label['pages']],
                ['key' => 'size_kb', 'label' => $label['size_kb']],
                ['key' => 'filename', 'label' => $label['file']],
            ],
            'rows' => $rows,
        ];
    }
}
