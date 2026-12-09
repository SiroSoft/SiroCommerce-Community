<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CatalogPdf;

use App\Modules\Shared\Domain\Currency;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Product Catalog PDF (siro/catalog-pdf).
 *
 * Generates a real, printable A4 catalog PDF from live catalog data for
 * one store/channel scope: the admin picks a category (or all), a
 * locale and a currency, and toggles price / SKU / short description /
 * image. Products are the scoped rows core itself serves
 * (store_id + channel_id + locale + currency, status=active, not
 * archived); prices come from product_variants in that currency.
 *
 * Rendering is dependency-free (see PdfDocument/TrueTypeFont): the repo
 * has no PDF library and the production image has no GD/intl/external
 * renderer, so the plugin embeds a TrueType font and writes PDF 1.4
 * itself. Nothing is fabricated: a price that cannot be expressed in
 * the requested currency (variant currency differs and core has no
 * pricing_currency_rates row) is omitted and counted, and an image that
 * cannot be embedded becomes a labelled placeholder and is counted.
 */
final class CatalogPdfService
{
    public const HARD_MAX_PRODUCTS = 2000;
    public const DEFAULT_MAX_PRODUCTS = 500;
    private const MAX_IMAGE_BYTES = 5_242_880; // 5 MiB
    private const MARGIN = 42.0;
    private const CONTENT_TOP = 118.0;
    private const CONTENT_BOTTOM = 792.0;

    /** Chrome copy per catalog locale (cover / TOC / footer / labels). */
    private const COPY = [
        'en' => [
            'catalog' => 'Product Catalog', 'contents' => 'Contents', 'all_categories' => 'All categories',
            'uncategorized' => 'Uncategorized', 'products' => 'products', 'page' => 'Page',
            'generated' => 'Generated', 'sku' => 'SKU', 'from' => 'From',
            'no_image' => 'No image', 'price_unavailable' => 'Price on request',
            'truncated' => 'Showing the first %d of %d products (catalog limit).',
        ],
        'vi' => [
            'catalog' => 'Danh mục sản phẩm', 'contents' => 'Mục lục', 'all_categories' => 'Tất cả danh mục',
            'uncategorized' => 'Chưa phân loại', 'products' => 'sản phẩm', 'page' => 'Trang',
            'generated' => 'Ngày tạo', 'sku' => 'SKU', 'from' => 'Từ',
            'no_image' => 'Chưa có ảnh', 'price_unavailable' => 'Liên hệ báo giá',
            'truncated' => 'Hiển thị %d trong tổng số %d sản phẩm (giới hạn danh mục).',
        ],
        'de' => [
            'catalog' => 'Produktkatalog', 'contents' => 'Inhalt', 'all_categories' => 'Alle Kategorien',
            'uncategorized' => 'Ohne Kategorie', 'products' => 'Produkte', 'page' => 'Seite',
            'generated' => 'Erstellt am', 'sku' => 'SKU', 'from' => 'Ab',
            'no_image' => 'Kein Bild', 'price_unavailable' => 'Preis auf Anfrage',
            'truncated' => 'Es werden die ersten %d von %d Produkten gezeigt (Kataloglimit).',
        ],
        'ja' => [
            'catalog' => '製品カタログ', 'contents' => '目次', 'all_categories' => 'すべてのカテゴリ',
            'uncategorized' => '未分類', 'products' => '製品', 'page' => 'ページ',
            'generated' => '生成日', 'sku' => 'SKU', 'from' => '〜',
            'no_image' => '画像なし', 'price_unavailable' => '価格はお問い合わせください',
            'truncated' => '最初の %d 製品を表示しています（全 %d 製品、カタログ上限）。',
        ],
        'zh' => [
            'catalog' => '产品目录', 'contents' => '目录', 'all_categories' => '全部类别',
            'uncategorized' => '未分类', 'products' => '件产品', 'page' => '页',
            'generated' => '生成日期', 'sku' => 'SKU', 'from' => '起',
            'no_image' => '暂无图片', 'price_unavailable' => '价格面议',
            'truncated' => '显示前 %d 件产品（共 %d 件，目录上限）。',
        ],
    ];

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, title, subtitle, max_products, '
        . 'include_price, include_sku, include_description, include_image, font_regular_path, font_bold_path, '
        . 'created_at, updated_at';

    private const GENERATION_COLUMNS = 'id, store_id, channel_id, category_id, category_name, locale, currency, '
        . 'options_json, product_count, page_count, byte_size, images_embedded, images_failed, '
        . 'prices_unavailable, missing_glyphs, truncated, filename, created_at';

    // -- settings -------------------------------------------------------------

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, true),
            'title' => $this->stringField($data, 'title', $current, '', 160),
            'subtitle' => $this->stringField($data, 'subtitle', $current, '', 255),
            'max_products' => $this->maxProductsField($data, $current),
            'include_price' => $this->boolField($data, 'include_price', $current, true),
            'include_sku' => $this->boolField($data, 'include_sku', $current, true),
            'include_description' => $this->boolField($data, 'include_description', $current, true),
            'include_image' => $this->boolField($data, 'include_image', $current, true),
            'font_regular_path' => $this->fontPathField($data, 'font_regular_path', $current),
            'font_bold_path' => $this->fontPathField($data, 'font_bold_path', $current),
        ];
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_catalog_pdf_settings SET enabled = ?, title = ?, subtitle = ?, max_products = ?, '
                . 'include_price = ?, include_sku = ?, include_description = ?, include_image = ?, '
                . 'font_regular_path = ?, font_bold_path = ?, updated_at = ? WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Catalog PDF settings could not be saved');
            }
            $stmt->execute([
                $values['enabled'] ? 1 : 0, $values['title'], $values['subtitle'], $values['max_products'],
                $values['include_price'] ? 1 : 0, $values['include_sku'] ? 1 : 0,
                $values['include_description'] ? 1 : 0, $values['include_image'] ? 1 : 0,
                $values['font_regular_path'], $values['font_bold_path'], $now, $scope->storeId, $scope->channelId,
            ]);
        } else {
            try {
                Database::table('ext_catalog_pdf_settings')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'title' => $values['title'],
                    'subtitle' => $values['subtitle'],
                    'max_products' => $values['max_products'],
                    'include_price' => $values['include_price'] ? 1 : 0,
                    'include_sku' => $values['include_sku'] ? 1 : 0,
                    'include_description' => $values['include_description'] ? 1 : 0,
                    'include_image' => $values['include_image'] ? 1 : 0,
                    'font_regular_path' => $values['font_regular_path'],
                    'font_bold_path' => $values['font_bold_path'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Catalog PDF settings could not be saved', 0, $exception);
                }
                return $this->saveSettings($scope, $data);
            }
        }
        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Catalog PDF settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_catalog_pdf_generations WHERE store_id = ? AND channel_id = ?'
        );
        $generations = 0;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            $generations = (int) $stmt->fetchColumn();
        }
        $last = $this->generations($scope, 1);
        return [
            'enabled' => $settings['enabled'],
            'max_products' => $settings['max_products'],
            'hard_max_products' => self::HARD_MAX_PRODUCTS,
            'generations' => $generations,
            'last_generation_at' => $last[0]['created_at'] ?? null,
            'last_product_count' => $last[0]['product_count'] ?? null,
            'last_page_count' => $last[0]['page_count'] ?? null,
        ];
    }

    // -- options ----------------------------------------------------------------

    /**
     * Categories with live product counts for one locale/currency, so the
     * admin form only offers choices that actually have products.
     *
     * @return array<string, mixed>
     */
    public function options(CommerceScope $scope, string $locale, string $currency): array
    {
        $locale = $this->localeField($locale);
        $currency = $this->currencyField($currency);
        $stmt = Database::connection()->prepare(
            'SELECT c.id, c.parent_id, c.name, c.slug '
            . 'FROM categories c WHERE c.archived_at IS NULL '
            . 'ORDER BY c.sort ASC, c.name ASC'
        );
        $categories = [];
        $parents = [];
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute();
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = $this->cleanRow($row);
                $id = Arr::str($row, 'id');
                $parentId = Arr::str($row, 'parent_id');
                $parents[$id] = $parentId !== '' ? $parentId : null;
                $categories[] = [
                    'id' => $id,
                    'parent_id' => $parentId !== '' ? $parentId : null,
                    'name' => Arr::str($row, 'name'),
                    'slug' => Arr::str($row, 'slug'),
                    'product_count' => 0,
                ];
            }
        }
        // Counts use the exact generate() semantics: a category counts
        // scoped products whose primary category or category_products
        // membership is the category itself or one of its (visible)
        // descendants, each product once per ancestor. A direct-only
        // count understated parent categories and disagreed with the
        // generated catalog.
        $counts = array_fill_keys(array_keys($parents), 0);
        $productCategories = [];
        [$where, $params] = $this->productWhere($scope, $locale, $currency, null);
        $stmt = Database::connection()->prepare(
            'SELECT p.id, p.category_id FROM products p WHERE ' . $where
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = $this->cleanRow($row);
                $categoryId = Arr::str($row, 'category_id');
                $productCategories[Arr::str($row, 'id')] = array_key_exists($categoryId, $parents) ? [$categoryId => true] : [];
            }
        }
        $stmt = Database::connection()->prepare(
            'SELECT cp.product_id, cp.category_id FROM category_products cp '
            . 'JOIN products p ON p.id = cp.product_id WHERE ' . $where
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = $this->cleanRow($row);
                $categoryId = Arr::str($row, 'category_id');
                if (array_key_exists($categoryId, $parents) && isset($productCategories[Arr::str($row, 'product_id')])) {
                    $productCategories[Arr::str($row, 'product_id')][$categoryId] = true;
                }
            }
        }
        foreach ($productCategories as $categoryIds) {
            $ancestors = [];
            foreach (array_keys($categoryIds) as $categoryId) {
                $current = $categoryId;
                while ($current !== null && array_key_exists($current, $parents) && !isset($ancestors[$current])) {
                    $ancestors[$current] = true;
                    $current = $parents[$current];
                }
            }
            foreach (array_keys($ancestors) as $ancestor) {
                $counts[$ancestor]++;
            }
        }
        foreach ($categories as $index => $category) {
            $categories[$index]['product_count'] = $counts[$category['id']] ?? 0;
        }
        $total = $this->countProducts($scope, $locale, $currency, null);
        return [
            'locale' => $locale,
            'currency' => $currency,
            'locales' => CommerceScope::ALLOWED_LOCALES,
            'currencies' => CommerceScope::ALLOWED_CURRENCIES,
            'total_products' => $total,
            'categories' => $categories,
            'settings' => $this->settings($scope),
        ];
    }

    // -- generations --------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function generations(CommerceScope $scope, int $limit = 50): array
    {
        $limit = max(1, min(50, $limit));
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::GENERATION_COLUMNS . ' FROM ext_catalog_pdf_generations '
            . 'WHERE store_id = ? AND channel_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = $this->presentGeneration($this->cleanRow($row));
            }
        }
        return $rows;
    }

    // -- generate -------------------------------------------------------------------

    /**
     * Build the catalog PDF and record the generation.
     *
     * @param array<string, mixed> $data category_id?, locale?, currency?, title?,
     *                                   include_price/sku/description/image?, max_products?
     * @return array{bytes: string, filename: string, generation: array<string, mixed>}
     */
    public function generate(CommerceScope $scope, array $data): array
    {
        $settings = $this->settings($scope);
        if ($settings['enabled'] !== true) {
            throw new \RuntimeException('Catalog PDF is disabled for this store/channel');
        }
        $locale = $this->localeField(is_string($data['locale'] ?? null) ? $data['locale'] : $scope->locale);
        $currency = $this->currencyField(is_string($data['currency'] ?? null) ? $data['currency'] : $scope->currency);
        $categoryId = is_string($data['category_id'] ?? null) && trim($data['category_id']) !== ''
            ? trim($data['category_id'])
            : null;
        $include = [
            'price' => $this->optionBool($data, 'include_price', $settings['include_price'] === true),
            'sku' => $this->optionBool($data, 'include_sku', $settings['include_sku'] === true),
            'description' => $this->optionBool($data, 'include_description', $settings['include_description'] === true),
            'image' => $this->optionBool($data, 'include_image', $settings['include_image'] === true),
        ];
        $settingsMax = is_int($settings['max_products'] ?? null) ? $settings['max_products'] : self::DEFAULT_MAX_PRODUCTS;
        $maxProducts = $settingsMax;
        if (isset($data['max_products'])) {
            if (!is_int($data['max_products']) && !(is_string($data['max_products']) && ctype_digit($data['max_products']))) {
                throw new \InvalidArgumentException('max_products must be an integer');
            }
            $maxProducts = min($settingsMax, (int) $data['max_products']);
        }
        if ($maxProducts < 1) {
            throw new \InvalidArgumentException('max_products must be at least 1');
        }
        $copy = self::COPY[$locale];
        $title = is_string($data['title'] ?? null) && trim($data['title']) !== ''
            ? mb_substr(trim($data['title']), 0, 160)
            : (is_string($settings['title'] ?? null) && $settings['title'] !== '' ? $settings['title'] : $copy['catalog']);
        $subtitle = is_string($settings['subtitle'] ?? null) ? $settings['subtitle'] : '';

        $categoryName = null;
        $categoryIds = null;
        if ($categoryId !== null) {
            $categoryName = $this->categoryName($categoryId);
            if ($categoryName === null) {
                throw new \InvalidArgumentException('category_id does not exist');
            }
            $categoryIds = $this->categoryDescendants($categoryId);
        }

        $total = $this->countProducts($scope, $locale, $currency, $categoryIds);
        if ($total === 0) {
            throw new \InvalidArgumentException(
                'No active products match this store/channel/locale/currency'
                . ($categoryId !== null ? ' and category' : '')
            );
        }
        $products = $this->fetchProducts($scope, $locale, $currency, $categoryIds, $maxProducts);
        $truncated = $total > count($products);
        $this->attachVariantsAndImages($products, $currency);

        $regularPath = is_string($settings['font_regular_path'] ?? null) && $settings['font_regular_path'] !== ''
            ? $settings['font_regular_path']
            : __DIR__ . '/../assets/DejaVuSans.ttf';
        $boldPath = is_string($settings['font_bold_path'] ?? null) && $settings['font_bold_path'] !== ''
            ? $settings['font_bold_path']
            : __DIR__ . '/../assets/DejaVuSans-Bold.ttf';
        $doc = new PdfDocument();
        $doc->addFont('regular', TrueTypeFont::load($regularPath));
        $doc->addFont('bold', TrueTypeFont::load(is_file($boldPath) ? $boldPath : $regularPath));

        // Group by primary category, preserving the query order.
        /** @var array<string, array{name: string, products: list<array<string, mixed>>}> $groups */
        $groups = [];
        foreach ($products as $product) {
            $key = is_string($product['visible_category_id'] ?? null) && $product['visible_category_id'] !== ''
                ? $product['visible_category_id']
                : '__none__';
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'name' => is_string($product['category_name'] ?? null) && $product['category_name'] !== ''
                        ? $product['category_name']
                        : $copy['uncategorized'],
                    'products' => [],
                ];
            }
            $groups[$key]['products'][] = $product;
        }

        // Reserve cover + TOC pages, lay out content, then fill TOC/footers
        // once real page numbers are known.
        $tocRowsPerPage = 36;
        $tocPages = max(1, (int) ceil(count($groups) / $tocRowsPerPage));
        $coverPage = $doc->newPage();
        $tocPageIndexes = [];
        for ($i = 0; $i < $tocPages; $i++) {
            $tocPageIndexes[] = $doc->newPage();
        }

        $imagesEmbedded = 0;
        $imagesFailed = 0;
        $pricesUnavailable = 0;
        /** @var list<array{name: string, page: int, count: int}> $toc */
        $toc = [];
        foreach ($groups as $group) {
            $page = $doc->newPage();
            $doc->addOutline($group['name'], $page);
            $toc[] = ['name' => $group['name'], 'page' => $page, 'count' => count($group['products'])];
            $this->drawCategoryHeader($doc, $page, $group['name'], count($group['products']), $copy);
            $y = self::CONTENT_TOP;
            $column = 0;
            $cardHeight = $this->cardHeight($include);
            foreach ($group['products'] as $product) {
                if ($y + $cardHeight > self::CONTENT_BOTTOM) {
                    $page = $doc->newPage();
                    $this->drawCategoryHeader($doc, $page, $group['name'], count($group['products']), $copy);
                    $y = self::CONTENT_TOP;
                    $column = 0;
                }
                $x = self::MARGIN + $column * 259.0;
                $result = $this->drawProductCard($doc, $page, $x, $y, $product, $include, $locale, $currency, $copy);
                $imagesEmbedded += $result['image_embedded'] ? 1 : 0;
                $imagesFailed += $result['image_failed'] ? 1 : 0;
                $pricesUnavailable += $result['price_unavailable'] ? 1 : 0;
                $column++;
                if ($column >= 2) {
                    $column = 0;
                    $y += $cardHeight + 14.0;
                }
            }
        }

        $this->drawCover($doc, $coverPage, $title, $subtitle, $categoryName ?? $copy['all_categories'], $locale, $currency, count($products), $truncated ? sprintf($copy['truncated'], count($products), $total) : '', $copy);
        foreach ($tocPageIndexes as $index => $tocPage) {
            $slice = array_slice($toc, $index * $tocRowsPerPage, $tocRowsPerPage);
            $this->drawToc($doc, $tocPage, $slice, $copy);
        }
        $pageCount = $doc->pageCount();
        for ($page = 0; $page < $pageCount; $page++) {
            $this->drawFooter($doc, $page, $title, $page + 1, $pageCount, $copy);
        }

        $bytes = $doc->build($title);
        $filename = 'catalog-' . $locale . '-' . strtolower($currency) . '-' . date('Ymd-His') . '.pdf';
        $generation = $this->recordGeneration($scope, [
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'locale' => $locale,
            'currency' => $currency,
            'options' => $include + ['title' => $title, 'max_products' => $maxProducts],
            'product_count' => count($products),
            'page_count' => $pageCount,
            'byte_size' => strlen($bytes),
            'images_embedded' => $imagesEmbedded,
            'images_failed' => $imagesFailed,
            'prices_unavailable' => $pricesUnavailable,
            'missing_glyphs' => $doc->missingGlyphs(),
            'truncated' => $truncated,
            'filename' => $filename,
        ]);
        return ['bytes' => $bytes, 'filename' => $filename, 'generation' => $generation];
    }

    // -- catalog data ---------------------------------------------------------------

    /** @param list<string>|null $categoryIds */
    private function countProducts(CommerceScope $scope, string $locale, string $currency, ?array $categoryIds): int
    {
        [$where, $params] = $this->productWhere($scope, $locale, $currency, $categoryIds);
        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM products p WHERE ' . $where);
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param list<string>|null $categoryIds
     * @return array{string, list<string>}
     */
    private function productWhere(CommerceScope $scope, string $locale, string $currency, ?array $categoryIds): array
    {
        $where = 'p.store_id = ? AND p.channel_id = ? AND p.locale = ? AND p.currency = ? '
            . "AND p.status = 'active' AND p.archived_at IS NULL";
        $params = [$scope->storeId, $scope->channelId, $locale, $currency];
        if ($categoryIds !== null && $categoryIds !== []) {
            $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
            $where .= ' AND (p.category_id IN (' . $placeholders . ') OR p.id IN '
                . '(SELECT product_id FROM category_products WHERE category_id IN (' . $placeholders . ')))';
            $params = array_merge($params, $categoryIds, $categoryIds);
        }
        return [$where, $params];
    }

    /**
     * @param list<string>|null $categoryIds
     * @return list<array<string, mixed>>
     */
    private function fetchProducts(CommerceScope $scope, string $locale, string $currency, ?array $categoryIds, int $limit): array
    {
        [$where, $params] = $this->productWhere($scope, $locale, $currency, $categoryIds);
        $stmt = Database::connection()->prepare(
            'SELECT p.id, p.name, p.slug, p.description, p.category_id, c.id AS visible_category_id, '
            . 'c.name AS category_name, b.name AS brand_name '
            . 'FROM products p LEFT JOIN categories c ON c.id = p.category_id AND c.archived_at IS NULL '
            . 'LEFT JOIN brands b ON b.id = p.brand_id WHERE ' . $where . ' '
            . 'ORDER BY c.id IS NULL ASC, c.sort ASC, c.name ASC, p.name ASC LIMIT ' . $limit
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute($params);
        $products = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $products[] = $this->cleanRow($row);
            }
        }
        return $products;
    }

    /**
     * Attach sku / price range / first image to each product row in place.
     *
     * @param list<array<string, mixed>> $products
     */
    private function attachVariantsAndImages(array &$products, string $currency): void
    {
        $ids = [];
        foreach ($products as $product) {
            $ids[] = Arr::str($product, 'id');
        }
        /** @var array<string, list<array<string, mixed>>> $variants */
        $variants = [];
        /** @var array<string, list<string>> $images */
        $images = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = Database::connection()->prepare(
                'SELECT product_id, sku, price_minor, compare_price_minor, currency, status FROM product_variants '
                . 'WHERE product_id IN (' . $placeholders . ') ORDER BY price_minor ASC'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (is_array($row)) {
                        $row = $this->cleanRow($row);
                        // Inactive/archived variants are not buyable; their
                        // price/SKU must not reach a printed catalog.
                        $status = strtolower(Arr::str($row, 'status'));
                        if ($status === '' || $status === 'active') {
                            $variants[Arr::str($row, 'product_id')][] = $row;
                        }
                    }
                }
            }
            $stmt = Database::connection()->prepare(
                'SELECT product_id, url FROM product_images WHERE product_id IN (' . $placeholders . ') '
                . 'ORDER BY sort ASC'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (is_array($row)) {
                        $row = $this->cleanRow($row);
                        // Keep a few candidates: a broken/remote first
                        // image must not hide a usable second one.
                        if (count($images[Arr::str($row, 'product_id')] ?? []) < 3) {
                            $images[Arr::str($row, 'product_id')][] = Arr::str($row, 'url');
                        }
                    }
                }
            }
        }

        foreach ($products as $index => $product) {
            $id = Arr::str($product, 'id');
            $rows = $variants[$id] ?? [];
            $products[$index]['sku'] = $rows !== [] ? Arr::str($rows[0], 'sku') : '';
            $products[$index]['image_urls'] = $images[$id] ?? [];
            $products[$index]['price'] = $this->resolvePrice($rows, $currency);
        }
    }

    /**
     * Price range in the target currency. Variants already priced in the
     * target currency win; otherwise each variant is converted with a
     * core pricing_currency_rates row when one exists. No rate = no
     * price (null), never an invented number.
     *
     * @param list<array<string, mixed>> $variants
     * @return array{min: int, max: int, compare: int|null, partial: bool}|null
     */
    private function resolvePrice(array $variants, string $currency): ?array
    {
        $converted = [];
        $partial = false;
        foreach ($variants as $variant) {
            $variantCurrency = strtoupper(Arr::str($variant, 'currency'));
            $price = Arr::int($variant, 'price_minor');
            $compare = $variant['compare_price_minor'] ?? null;
            $compare = is_int($compare) ? $compare : (is_string($compare) && is_numeric($compare) ? (int) $compare : null);
            if ($price < 0) {
                $partial = true;
                continue;
            }
            if ($compare !== null && $compare < 0) {
                $compare = null;
            }
            if ($variantCurrency === $currency || $variantCurrency === '') {
                $converted[] = ['price' => $price, 'compare' => $compare];
                continue;
            }
            $rate = $this->currencyRate($variantCurrency, $currency);
            if ($rate === null) {
                // The printed range would silently omit this variant.
                $partial = true;
                continue;
            }
            $converted[] = [
                'price' => $this->convertMinor($price, $variantCurrency, $currency, $rate),
                'compare' => $compare !== null ? $this->convertMinor($compare, $variantCurrency, $currency, $rate) : null,
            ];
        }
        if ($converted === []) {
            return null;
        }
        $prices = array_column($converted, 'price');
        $min = min($prices);
        $compare = null;
        foreach ($converted as $row) {
            if ($row['price'] === $min && $row['compare'] !== null && $row['compare'] > $min) {
                $compare = $row['compare'];
                break;
            }
        }
        return ['min' => $min, 'max' => max($prices), 'compare' => $compare, 'partial' => $partial];
    }

    /** @return array{int, int}|null [numerator, denominator] for base->quote */
    private function currencyRate(string $base, string $quote): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT rate_numerator, rate_denominator FROM pricing_currency_rates '
            . "WHERE base_currency = ? AND quote_currency = ? AND state = 'active' "
            . 'AND (effective_at IS NULL OR effective_at <= ?) LIMIT 1'
        );
        if ($stmt instanceof \PDOStatement) {
            $now = date('Y-m-d H:i:s');
            $stmt->execute([$base, $quote, $now]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $row = $this->cleanRow($row);
                $num = Arr::int($row, 'rate_numerator');
                $den = Arr::int($row, 'rate_denominator');
                if ($num > 0 && $den > 0) {
                    return [$num, $den];
                }
            }
            $stmt->execute([$quote, $base, $now]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $row = $this->cleanRow($row);
                $num = Arr::int($row, 'rate_numerator');
                $den = Arr::int($row, 'rate_denominator');
                if ($num > 0 && $den > 0) {
                    return [$den, $num]; // inverse rate
                }
            }
        }
        return null;
    }

    /** @param array{int, int} $rate */
    private function convertMinor(int $minor, string $from, string $to, array $rate): int
    {
        $exponentShift = self::minorUnit($to) - self::minorUnit($from);
        $value = $minor * $rate[0] / $rate[1];
        $value *= 10 ** $exponentShift;
        return max(0, (int) round($value));
    }

    private static function minorUnit(string $currency): int
    {
        try {
            return Currency::minorUnit($currency);
        } catch (\InvalidArgumentException) {
            // CommerceScope allows CNY, which core Currency does not list.
            return in_array($currency, ['VND', 'JPY', 'KRW'], true) ? 0 : 2;
        }
    }

    /**
     * Locale-aware money formatting without ext-intl (absent in prod).
     * Only the five platform locales/currencies are supported.
     */
    public static function formatMoney(int $minor, string $currency, string $locale): string
    {
        $exponent = self::minorUnit($currency);
        $negative = $minor < 0;
        $minor = abs($minor);
        $major = $exponent === 0 ? $minor : intdiv($minor, 10 ** $exponent);
        $fraction = $exponent === 0 ? 0 : $minor % (10 ** $exponent);
        $groupSep = in_array($locale, ['vi', 'de'], true) ? '.' : ',';
        $decimalSep = in_array($locale, ['vi', 'de'], true) ? ',' : '.';
        $grouped = number_format($major, 0, '', $groupSep);
        $amount = $exponent === 0
            ? $grouped
            : $grouped . $decimalSep . str_pad((string) $fraction, $exponent, '0', STR_PAD_LEFT);
        $symbol = match ($currency) {
            'USD' => '$',
            'EUR' => '€',
            'VND' => '₫',
            'JPY', 'CNY' => '¥',
            default => $currency,
        };
        $formatted = in_array($locale, ['vi', 'de'], true)
            ? $amount . ' ' . $symbol
            : $symbol . $amount;
        return ($negative ? '-' : '') . $formatted;
    }

    private function categoryName(string $categoryId): ?string
    {
        $stmt = Database::connection()->prepare(
            'SELECT name FROM categories WHERE id = ? AND archived_at IS NULL LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$categoryId]);
        $name = $stmt->fetchColumn();
        return is_string($name) && $name !== '' ? $name : null;
    }

    /** @return list<string> the category plus all descendants */
    private function categoryDescendants(string $categoryId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, parent_id FROM categories WHERE archived_at IS NULL'
        );
        $children = [];
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute();
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $row = $this->cleanRow($row);
                    $parent = Arr::str($row, 'parent_id');
                    if ($parent !== '') {
                        $children[$parent][] = Arr::str($row, 'id');
                    }
                }
            }
        }
        $ids = [$categoryId];
        $queue = [$categoryId];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($children[$current] ?? [] as $child) {
                if (!in_array($child, $ids, true)) {
                    $ids[] = $child;
                    $queue[] = $child;
                }
            }
        }
        return $ids;
    }

    // -- layout -----------------------------------------------------------------------

    /** @param array{price: bool, sku: bool, description: bool, image: bool} $include */
    private function cardHeight(array $include): float
    {
        $height = 34.0; // name (2 lines) + padding
        if ($include['image']) {
            $height += 118.0;
        }
        if ($include['sku']) {
            $height += 14.0;
        }
        if ($include['price']) {
            $height += 18.0;
        }
        if ($include['description']) {
            $height += 40.0;
        }
        return $height;
    }

    /** @param array<string, string> $copy */
    private function drawCategoryHeader(PdfDocument $doc, int $page, string $name, int $count, array $copy): void
    {
        $doc->rect($page, 0, 0, PdfDocument::PAGE_WIDTH, 78, '14532d');
        $lines = $doc->wrap('bold', 19, $name, PdfDocument::PAGE_WIDTH - self::MARGIN * 2 - 90, 1);
        $doc->text($page, self::MARGIN, 46, 'bold', 19, $lines[0] ?? $name, 'ffffff');
        $label = $count . ' ' . $copy['products'];
        $width = $doc->textWidth('regular', 10.5, $label);
        $doc->text($page, PdfDocument::PAGE_WIDTH - self::MARGIN - $width, 46, 'regular', 10.5, $label, 'd9e8dd');
        $doc->rect($page, self::MARGIN, 92, 46, 3, 'd97706');
    }

    /**
     * @param array<string, mixed> $product
     * @param array{price: bool, sku: bool, description: bool, image: bool} $include
     * @param array<string, string> $copy
     * @return array{image_embedded: bool, image_failed: bool, price_unavailable: bool}
     */
    private function drawProductCard(
        PdfDocument $doc,
        int $page,
        float $x,
        float $y,
        array $product,
        array $include,
        string $locale,
        string $currency,
        array $copy,
    ): array {
        $width = 245.0;
        $height = $this->cardHeight($include);
        $doc->rect($page, $x, $y, $width, $height, 'ffffff', 'e2e2e2');
        $innerX = $x + 12;
        $innerWidth = $width - 24;
        $cursor = $y + 12;
        $imageEmbedded = false;
        $imageFailed = false;
        $priceUnavailable = false;

        if ($include['image']) {
            $urls = is_array($product['image_urls'] ?? null) ? $product['image_urls'] : [];
            foreach ($urls as $url) {
                if (!is_string($url) || $url === '') {
                    continue;
                }
                $bytes = $this->loadImageBytes($url);
                if ($bytes !== null && $doc->image($page, $innerX, $cursor, $innerWidth, 106, $bytes)) {
                    $imageEmbedded = true;
                    break;
                }
            }
            if (!$imageEmbedded) {
                $imageFailed = true;
                $doc->rect($page, $innerX, $cursor, $innerWidth, 106, 'f3f4f6', 'e5e7eb');
                $label = $copy['no_image'];
                $labelWidth = $doc->textWidth('regular', 9.5, $label);
                $doc->text($page, $innerX + ($innerWidth - $labelWidth) / 2, $cursor + 56, 'regular', 9.5, $label, '9ca3af');
            }
            $cursor += 118;
        }

        $name = Arr::str($product, 'name');
        $brand = Arr::str($product, 'brand_name');
        $nameLines = $doc->wrap('bold', 11.5, $name, $innerWidth, 2);
        foreach ($nameLines as $line) {
            $cursor += 14;
            $doc->text($page, $innerX, $cursor, 'bold', 11.5, $line, '111827');
        }
        if (count($nameLines) < 2) {
            $cursor += 14;
        }
        if ($brand !== '') {
            // Brand shares the second name line area when the name is short;
            // otherwise it is skipped rather than overflowing the card.
            if (count($nameLines) < 2) {
                $brandLines = $doc->wrap('regular', 8.5, $brand, $innerWidth, 1);
                $doc->text($page, $innerX, $cursor, 'regular', 8.5, $brandLines[0] ?? '', '6b7280');
            }
        }

        if ($include['sku']) {
            $cursor += 14;
            $sku = Arr::str($product, 'sku');
            if ($sku !== '') {
                // No space after the colon: one token hard-splits with an
                // ellipsis instead of wrapping the SKU away entirely.
                $skuLines = $doc->wrap('regular', 8.5, $copy['sku'] . ':' . $sku, $innerWidth - 4, 1);
                $doc->text($page, $innerX, $cursor, 'regular', 8.5, $skuLines[0] ?? '', '6b7280');
            }
        }

        if ($include['price']) {
            $cursor += 18;
            $price = $product['price'] ?? null;
            if (is_array($price) && is_int($price['min'] ?? null)) {
                $min = $price['min'];
                $max = is_int($price['max'] ?? null) ? $price['max'] : $min;
                $label = ($max > $min ? $copy['from'] . ' ' : '')
                    . self::formatMoney($min, $currency, $locale);
                $drawn = $doc->text($page, $innerX, $cursor, 'bold', 13, $label, '14532d');
                $compare = $price['compare'] ?? null;
                if (is_int($compare) && $compare > $min) {
                    $compareLabel = self::formatMoney($compare, $currency, $locale);
                    $compareX = $innerX + $drawn + 8;
                    $compareWidth = $doc->textWidth('regular', 10, $compareLabel);
                    if ($compareX + $compareWidth <= $innerX + $innerWidth) {
                        $doc->text($page, $compareX, $cursor, 'regular', 10, $compareLabel, '9ca3af');
                        $doc->line($page, $compareX, $cursor - 3.5, $compareX + $compareWidth, $cursor - 3.5, '9ca3af', 0.8);
                    }
                }
                if (($price['partial'] ?? false) === true) {
                    $priceUnavailable = true;
                }
            } else {
                $priceUnavailable = true;
                $doc->text($page, $innerX, $cursor, 'regular', 10, $copy['price_unavailable'], '9ca3af');
            }
        }

        if ($include['description']) {
            $description = trim(html_entity_decode(
                strip_tags(Arr::str($product, 'description')),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ));
            $lines = $doc->wrap('regular', 9, $description, $innerWidth, 3);
            foreach ($lines as $line) {
                $cursor += 12;
                $doc->text($page, $innerX, $cursor, 'regular', 9, $line, '4b5563');
            }
        }

        return [
            'image_embedded' => $imageEmbedded,
            'image_failed' => $imageFailed,
            'price_unavailable' => $priceUnavailable,
        ];
    }

    /** @param array<string, string> $copy */
    private function drawCover(
        PdfDocument $doc,
        int $page,
        string $title,
        string $subtitle,
        string $categoryLabel,
        string $locale,
        string $currency,
        int $productCount,
        string $truncatedNote,
        array $copy,
    ): void {
        $doc->rect($page, 0, 0, PdfDocument::PAGE_WIDTH, 330, '14532d');
        $doc->rect($page, self::MARGIN, 108, 54, 4, 'd97706');
        $y = 150.0;
        foreach ($doc->wrap('bold', 34, $title, PdfDocument::PAGE_WIDTH - self::MARGIN * 2, 3) as $line) {
            $y += 40;
            $doc->text($page, self::MARGIN, $y, 'bold', 34, $line, 'ffffff');
        }
        if ($subtitle !== '') {
            $y += 30;
            foreach ($doc->wrap('regular', 14, $subtitle, PdfDocument::PAGE_WIDTH - self::MARGIN * 2, 2) as $line) {
                $doc->text($page, self::MARGIN, $y, 'regular', 14, $line, 'd9e8dd');
                $y += 20;
            }
        }
        $metaY = 392.0;
        $categoryLines = $doc->wrap('regular', 12.5, $categoryLabel, PdfDocument::PAGE_WIDTH - self::MARGIN * 2, 1);
        $meta = [
            $categoryLines[0] ?? $categoryLabel,
            $productCount . ' ' . $copy['products'] . ' · ' . strtoupper($locale) . ' · ' . $currency,
            $copy['generated'] . ': ' . date('Y-m-d'),
        ];
        foreach ($meta as $line) {
            $doc->text($page, self::MARGIN, $metaY, 'regular', 12.5, $line, '374151');
            $metaY += 24;
        }
        if ($truncatedNote !== '') {
            foreach ($doc->wrap('regular', 10.5, $truncatedNote, PdfDocument::PAGE_WIDTH - self::MARGIN * 2, 2) as $line) {
                $doc->text($page, self::MARGIN, $metaY + 6, 'regular', 10.5, $line, 'b45309');
                $metaY += 16;
            }
        }
    }

    /**
     * @param list<array{name: string, page: int, count: int}> $entries
     * @param array<string, string> $copy
     */
    private function drawToc(PdfDocument $doc, int $page, array $entries, array $copy): void
    {
        $doc->text($page, self::MARGIN, 74, 'bold', 22, $copy['contents'], '111827');
        $doc->rect($page, self::MARGIN, 88, 46, 3, 'd97706');
        $y = 128.0;
        foreach ($entries as $entry) {
            $nameLines = $doc->wrap('regular', 12, $entry['name'], 380, 1);
            $name = $nameLines[0] ?? $entry['name'];
            $nameWidth = $doc->text($page, self::MARGIN, $y, 'regular', 12, $name, '1f2937');
            $pageLabel = (string) ($entry['page'] + 1);
            $pageWidth = $doc->textWidth('regular', 12, $pageLabel);
            $right = PdfDocument::PAGE_WIDTH - self::MARGIN;
            $doc->text($page, $right - $pageWidth, $y, 'regular', 12, $pageLabel, '1f2937');
            $countLabel = $entry['count'] . ' ' . $copy['products'];
            $countWidth = $doc->textWidth('regular', 9, $countLabel);
            $countX = $right - $pageWidth - 14 - $countWidth;
            $dotsStart = self::MARGIN + $nameWidth + 8;
            $dotsEnd = $countX - 8;
            if ($dotsEnd > $dotsStart) {
                $dotWidth = max(1.0, $doc->textWidth('regular', 12, '.'));
                $dots = str_repeat('.', (int) (($dotsEnd - $dotsStart) / $dotWidth));
                $doc->text($page, $dotsStart, $y, 'regular', 12, $dots, 'd1d5db');
            }
            $doc->text($page, $countX, $y, 'regular', 9, $countLabel, '9ca3af');
            $y += 21;
        }
    }

    /** @param array<string, string> $copy */
    private function drawFooter(PdfDocument $doc, int $page, string $title, int $number, int $total, array $copy): void
    {
        $doc->line($page, self::MARGIN, 806, PdfDocument::PAGE_WIDTH - self::MARGIN, 806, 'e5e7eb');
        $titleLines = $doc->wrap('regular', 8.5, $title, 340, 1);
        $doc->text($page, self::MARGIN, 822, 'regular', 8.5, $titleLines[0] ?? $title, '9ca3af');
        $label = $copy['page'] . ' ' . $number . ' / ' . $total;
        $width = $doc->textWidth('regular', 8.5, $label);
        $doc->text($page, PdfDocument::PAGE_WIDTH - self::MARGIN - $width, 822, 'regular', 8.5, $label, '6b7280');
    }

    // -- images -------------------------------------------------------------------------

    /**
     * Resolve a product image to bytes without ever fetching a remote URL
     * (SSRF): data URIs, public/ assets, core media uploads
     * (/storage/uploads/... -> storage/app/uploads/...), or
     * CATALOG_PDF_IMAGE_DIR only — never private storage/app subtrees.
     * JPEG/PNG embed; WebP/AVIF/GIF/SVG return bytes PdfDocument will
     * reject, so the card shows the placeholder and counts a failure.
     */
    private function loadImageBytes(string $url): ?string
    {
        if (str_starts_with($url, 'data:')) {
            if (preg_match('#^data:image/(?:jpeg|png);base64,(.+)$#s', $url, $matches) !== 1) {
                return null;
            }
            // Reject oversized payloads before allocating the decoded bytes.
            if (strlen($matches[1]) > intdiv(self::MAX_IMAGE_BYTES * 4, 3) + 4) {
                return null;
            }
            $bytes = base64_decode($matches[1], true);
            return $bytes !== false && strlen($bytes) <= self::MAX_IMAGE_BYTES ? $bytes : null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
            return null; // remote images are never fetched server-side
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }
        $relative = ltrim(urldecode($path), '/');
        if ($relative === '' || str_contains($relative, "\0")) {
            return null;
        }
        $base = defined('BASE_PATH') && is_string(BASE_PATH) ? BASE_PATH : dirname(__DIR__, 5);
        // Candidate [root, relative] pairs. Core media uploads live at
        // storage/app/uploads/<file> behind the /storage/uploads/<file>
        // URL, so that prefix maps into storage/app — but only the
        // uploads/ subtree: storage/app also holds private files
        // (digital downloads, GDPR exports, licenses) that a product
        // image URL must never reach.
        $candidates = [];
        $envDir = trim((string) (Env::get('CATALOG_PDF_IMAGE_DIR', '') ?? ''));
        if ($envDir !== '') {
            $candidates[] = [$envDir, $relative];
        }
        $candidates[] = [$base . '/public', $relative];
        if (str_starts_with($relative, 'storage/uploads/')) {
            $candidates[] = [$base . '/storage/app', substr($relative, strlen('storage/'))];
            $candidates[] = [$base . '/storage/app/public', substr($relative, strlen('storage/'))];
        }
        if (str_starts_with($relative, 'uploads/')) {
            $candidates[] = [$base . '/storage/app', $relative];
        }
        foreach ($candidates as [$root, $candidate]) {
            $realRoot = realpath($root);
            if ($realRoot === false) {
                continue;
            }
            $realFile = realpath($realRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate));
            if ($realFile === false || !is_file($realFile) || !is_readable($realFile)) {
                continue;
            }
            if (!str_starts_with($realFile, rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                continue; // traversal/symlink outside the image root
            }
            $size = filesize($realFile);
            if ($size === false || $size === 0 || $size > self::MAX_IMAGE_BYTES) {
                return null;
            }
            $bytes = file_get_contents($realFile);
            return $bytes === false ? null : $bytes;
        }
        return null;
    }

    // -- persistence helpers ---------------------------------------------------------------

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function recordGeneration(CommerceScope $scope, array $row): array
    {
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('ext_catalog_pdf_generations')->insert([
            'id' => $id,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'category_id' => $row['category_id'],
            'category_name' => $row['category_name'],
            'locale' => $row['locale'],
            'currency' => $row['currency'],
            'options_json' => json_encode($row['options'], JSON_UNESCAPED_UNICODE) ?: '{}',
            'product_count' => $row['product_count'],
            'page_count' => $row['page_count'],
            'byte_size' => $row['byte_size'],
            'images_embedded' => $row['images_embedded'],
            'images_failed' => $row['images_failed'],
            'prices_unavailable' => $row['prices_unavailable'],
            'missing_glyphs' => $row['missing_glyphs'],
            'truncated' => $row['truncated'] ? 1 : 0,
            'filename' => $row['filename'],
            'created_at' => $now,
        ]);
        return [
            'id' => $id,
            'category_id' => $row['category_id'],
            'category_name' => $row['category_name'],
            'locale' => $row['locale'],
            'currency' => $row['currency'],
            'product_count' => $row['product_count'],
            'page_count' => $row['page_count'],
            'byte_size' => $row['byte_size'],
            'images_embedded' => $row['images_embedded'],
            'images_failed' => $row['images_failed'],
            'prices_unavailable' => $row['prices_unavailable'],
            'missing_glyphs' => $row['missing_glyphs'],
            'truncated' => $row['truncated'],
            'filename' => $row['filename'],
            'created_at' => $now,
        ];
    }

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_catalog_pdf_settings '
            . 'WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        return [
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => true,
            'title' => '',
            'subtitle' => '',
            'max_products' => self::DEFAULT_MAX_PRODUCTS,
            'include_price' => true,
            'include_sku' => true,
            'include_description' => true,
            'include_image' => true,
            'font_regular_path' => '',
            'font_bold_path' => '',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        return [
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => Arr::int($row, 'enabled', 1) === 1,
            'title' => Arr::str($row, 'title'),
            'subtitle' => Arr::str($row, 'subtitle'),
            'max_products' => Arr::int($row, 'max_products', self::DEFAULT_MAX_PRODUCTS),
            'include_price' => Arr::int($row, 'include_price', 1) === 1,
            'include_sku' => Arr::int($row, 'include_sku', 1) === 1,
            'include_description' => Arr::int($row, 'include_description', 1) === 1,
            'include_image' => Arr::int($row, 'include_image', 1) === 1,
            'font_regular_path' => Arr::str($row, 'font_regular_path'),
            'font_bold_path' => Arr::str($row, 'font_bold_path'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentGeneration(array $row): array
    {
        $options = json_decode(Arr::str($row, 'options_json'), true);
        return [
            'id' => Arr::str($row, 'id'),
            'category_id' => Arr::str($row, 'category_id') !== '' ? Arr::str($row, 'category_id') : null,
            'category_name' => Arr::str($row, 'category_name') !== '' ? Arr::str($row, 'category_name') : null,
            'locale' => Arr::str($row, 'locale'),
            'currency' => Arr::str($row, 'currency'),
            'options' => is_array($options) ? $options : [],
            'product_count' => Arr::int($row, 'product_count'),
            'page_count' => Arr::int($row, 'page_count'),
            'byte_size' => Arr::int($row, 'byte_size'),
            'images_embedded' => Arr::int($row, 'images_embedded'),
            'images_failed' => Arr::int($row, 'images_failed'),
            'prices_unavailable' => Arr::int($row, 'prices_unavailable'),
            'missing_glyphs' => Arr::int($row, 'missing_glyphs'),
            'truncated' => Arr::int($row, 'truncated') === 1,
            'filename' => Arr::str($row, 'filename'),
            'created_at' => Arr::str($row, 'created_at'),
        ];
    }

    // -- field validation ---------------------------------------------------------------------

    private function localeField(string $locale): string
    {
        $locale = strtolower(trim($locale));
        if (!in_array($locale, CommerceScope::ALLOWED_LOCALES, true)) {
            throw new \InvalidArgumentException('locale must be one of: ' . implode(', ', CommerceScope::ALLOWED_LOCALES));
        }
        return $locale;
    }

    private function currencyField(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if (!in_array($currency, CommerceScope::ALLOWED_CURRENCIES, true)) {
            throw new \InvalidArgumentException('currency must be one of: ' . implode(', ', CommerceScope::ALLOWED_CURRENCIES));
        }
        return $currency;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $key, ?array $current, bool $default): bool
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $current !== null ? Arr::int($current, $key, $default ? 1 : 0) === 1 : $default;
        }
        return $this->optionBool($data, $key, $default);
    }

    /** @param array<string, mixed> $data */
    private function optionBool(array $data, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $default;
        }
        $value = $data[$key];
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }
        throw new \InvalidArgumentException($key . ' must be a boolean (true/false)');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function stringField(array $data, string $key, ?array $current, string $default, int $max): string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return $current !== null ? Arr::str($current, $key) : $default;
        }
        if (!is_string($data[$key])) {
            throw new \InvalidArgumentException($key . ' must be a string');
        }
        $value = trim($data[$key]);
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException($key . ' must be at most ' . $max . ' characters');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function maxProductsField(array $data, ?array $current): int
    {
        if (!array_key_exists('max_products', $data) || $data['max_products'] === null) {
            return $current !== null ? Arr::int($current, 'max_products', self::DEFAULT_MAX_PRODUCTS) : self::DEFAULT_MAX_PRODUCTS;
        }
        $value = $data['max_products'];
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new \InvalidArgumentException('max_products must be an integer');
        }
        $value = (int) $value;
        if ($value < 1 || $value > self::HARD_MAX_PRODUCTS) {
            throw new \InvalidArgumentException('max_products must be between 1 and ' . self::HARD_MAX_PRODUCTS);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function fontPathField(array $data, string $key, ?array $current): string
    {
        $value = $this->stringField($data, $key, $current, '', 512);
        if ($value !== '') {
            // Validate eagerly so a bad font fails at save time, not mid-print.
            TrueTypeFont::load($value);
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private function cleanRow(array $row): array
    {
        // Identity apart from key narrowing: numeric strings must stay
        // strings (ids/SKUs), Arr::int narrows numeric fields on read.
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }
}
