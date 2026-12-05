<?php

declare(strict_types=1);

namespace App\Modules\Launch\Application;

use App\Modules\Launch\Domain\LaunchSeedRefused;
use App\Modules\StorefrontConfig\Domain\StorefrontConfigDefaults;
use PDO;

/**
 * Idempotent launch demo data.
 *
 * Records are matched by deterministic demo slugs/SKUs, so a rerun creates
 * nothing. Existing operator data is never updated or deleted. The seed
 * refuses to run when the catalog already looks like a real store.
 */
final class DemoSeedService
{
    public const MAX_ACTIVE_PRODUCTS = 50;

    /**
     * Every CMS slug the storefront can link to as /pages/<slug>.
     *
     * Sources in code: CMS_DEFAULT_SLUGS in apps/storefront/src/lib/cms.ts
     * (about, contact, faq, privacy, terms, shipping, returns), the footer
     * hardcodes /pages/privacy + /pages/cookie-policy, footer/policy tests
     * link /pages/support, navigation tests link /pages/journal, vertical
     * presets link /size-guide, /delivery and /warranty (no static route
     * exists for those three, so a CMS page is their only home), and the
     * admin pages builder uses about-us as its example slug.
     *
     * @var list<string>
     */
    public const PAGE_SLUGS = ['about', 'shipping', 'returns', 'contact', 'support', 'faq', 'privacy', 'terms', 'cookie-policy', 'journal', 'size-guide', 'delivery', 'warranty', 'about-us'];

    /**
     * Scopes a CMS page must exist in to resolve through
     * CmsStoreAdapter::published(), which filters on exact store/channel/
     * currency. [store_id, channel_id, currency] tuples the repo itself
     * defines: the launch-demo scope (default/default/VND), the production
     * + local B2C scope (default/web/USD, see deploy/Dockerfile.frontend
     * and apps/storefront/.env.local), and the second B2C catalog scope
     * (default/web/VND, see B2cCatalogSeeder::SCOPES).
     *
     * @var list<array{string, string, string}>
     */
    public const PAGE_SCOPES = [['default', 'default', 'VND'], ['default', 'web', 'USD'], ['default', 'web', 'VND']];

    /** @var array<string, array<string, true>> */
    private array $columns = [];

    /**
     * Seed only the CMS pages (no demo categories/products/menu), so a live
     * store can gain page content without importing demo catalog rows.
     * Idempotent: reruns create nothing.
     *
     * @return array{created: array<string, int>, skipped: array<string, int>}
     */
    public function seedPagesOnly(): array
    {
        $pdo = $this->pdo();
        $created = $this->emptyCounts();
        $skipped = $this->emptyCounts();
        // Transaction-aware: the CMS locale migration calls this inside the
        // migrator's own transaction on some drivers.
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $this->seedPages($pdo, $created, $skipped);
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $error) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    /** @return array{created: array<string, int>, skipped: array<string, int>} */
    public function seed(): array
    {
        $pdo = $this->pdo();
        $active = $this->scalar($pdo, "SELECT COUNT(*) FROM products WHERE status = 'active'");
        if (is_numeric($active) && (int) $active > self::MAX_ACTIVE_PRODUCTS) {
            throw LaunchSeedRefused::activeCatalogTooLarge((int) $active, self::MAX_ACTIVE_PRODUCTS);
        }

        $created = $this->emptyCounts();
        $skipped = $this->emptyCounts();

        $pdo->beginTransaction();
        try {
            $this->seedScope($pdo, $created, $skipped);
            $this->seedTheme($pdo, $created, $skipped);
            $categoryIds = $this->seedCategories($pdo, $created, $skipped);
            $this->seedProducts($pdo, $categoryIds, $created, $skipped);
            $this->seedPages($pdo, $created, $skipped);
            $this->seedPrimaryMenu($pdo, $created, $skipped);
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /** @return array<string, int> */
    private function emptyCounts(): array
    {
        return [
            'stores' => 0,
            'channels' => 0,
            'theme' => 0,
            'categories' => 0,
            'products' => 0,
            'variants' => 0,
            'inventory' => 0,
            'prices' => 0,
            'pages' => 0,
            'menus' => 0,
            'menu_items' => 0,
        ];
    }

    /**
     * The seeded catalog lives in store "default" / channels "default"+"web";
     * without matching store/channel records the admin scope list is empty
     * and scope-validated surfaces (reporting) reject the demo scope.
     *
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     */
    private function seedScope(PDO $pdo, array &$created, array &$skipped): void
    {
        $now = date('Y-m-d H:i:s');
        $store = $this->insertIfMissing($pdo, 'stores', ['id' => 'default'], [
            'code' => 'default', 'name' => 'Default Store', 'status' => 'active',
            'is_default' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $store ? $created['stores']++ : $skipped['stores']++;
        foreach ([['default', 'Default Channel', 1], ['web', 'Web Storefront', 0]] as [$id, $name, $isDefault]) {
            $inserted = $this->insertIfMissing($pdo, 'channels', ['id' => $id], [
                'store_id' => 'default', 'code' => $id, 'name' => $name, 'status' => 'active',
                'is_default' => $isDefault, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $inserted ? $created['channels']++ : $skipped['channels']++;
        }
    }

    /**
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     */
    private function seedTheme(PDO $pdo, array &$created, array &$skipped): void
    {
        $now = date('Y-m-d H:i:s');
        $config = StorefrontConfigDefaults::config('default', 'default', 'en', 'VND');
        $theme = $config['theme'];
        $tokenSchema = [
            'colors' => ['hex' => true],
            'typography' => ['display' => ['editorial'], 'body' => ['system']],
            'shape' => ['radius' => ['soft'], 'card' => ['bordered']],
        ];
        $themeCreated = $this->insertIfMissing($pdo, 'storefront_themes', ['key' => 'editorial', 'version' => '1.0.0'], [
            'name' => 'Editorial',
            'schema_version' => 1,
            'status' => 'active',
            'token_schema_json' => json_encode($tokenSchema, JSON_THROW_ON_ERROR),
            'allowed_section_types_json' => json_encode(StorefrontConfigDefaults::allowedSections(), JSON_THROW_ON_ERROR),
            'defaults_json' => json_encode($theme, JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->bump($themeCreated, $created, $skipped, 'theme');

        $presentation = ['product_card_variant' => 'editorial', 'product_detail_variant' => 'editorial', 'purchase_variant' => 'standard'];
        $presetCreated = $this->insertIfMissing($pdo, 'storefront_vertical_presets', ['key' => 'general', 'version' => '1.0.0'], [
            'name' => 'General',
            'status' => 'active',
            'theme_defaults_json' => '{}',
            'presentation_defaults_json' => json_encode($presentation, JSON_THROW_ON_ERROR),
            'homepage_defaults_json' => json_encode(['preferred_sections' => [], 'sections' => StorefrontConfigDefaults::defaultSections()], JSON_THROW_ON_ERROR),
            'validation_schema_json' => json_encode(['purchase_defaults' => ['quote_mode' => 'required']], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->bump($presetCreated, $created, $skipped, 'theme');

        $configCreated = $this->insertIfMissing($pdo, 'storefront_configs', [
            'store_id' => 'default',
            'channel_id' => 'default',
            'locale' => 'en',
            'currency' => 'VND',
        ], [
            'theme_key' => 'editorial',
            'vertical_key' => 'general',
            'status' => 'published',
            'version' => 1,
            'config_json' => json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'published_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->bump($configCreated, $created, $skipped, 'theme');
    }

    /**
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     * @return array<string, string>
     */
    private function seedCategories(PDO $pdo, array &$created, array &$skipped): array
    {
        $definitions = [
            'demo-apparel' => 'Demo Apparel',
            'demo-home-living' => 'Demo Home & Living',
            'demo-personal-care' => 'Demo Personal Care',
        ];
        $ids = [];
        $sort = 1;
        foreach ($definitions as $slug => $name) {
            $id = $this->id('lcat', $slug);
            $inserted = $this->insertIfMissing($pdo, 'categories', ['slug' => $slug], [
                'id' => $id,
                'parent_id' => null,
                'name' => $name,
                'slug' => $slug,
                'sort' => $sort++,
            ]);
            $this->bump($inserted, $created, $skipped, 'categories');
            $existing = $this->lookupId($pdo, 'categories', 'slug', $slug, 'id');
            $ids[$slug] = $existing ?? $id;
        }
        return $ids;
    }

    /**
     * @param array<string, string> $categoryIds
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     */
    private function seedProducts(PDO $pdo, array $categoryIds, array &$created, array &$skipped): void
    {
        $now = date('Y-m-d H:i:s');
        $products = [
            ['slug' => 'demo-linen-shirt', 'name' => 'Demo Linen Shirt', 'sku' => 'DEMO-LINEN-SHIRT', 'category' => 'demo-apparel', 'price' => 890000, 'description' => 'A relaxed linen layer for warm-weather days.'],
            ['slug' => 'demo-wool-scarf', 'name' => 'Demo Wool Scarf', 'sku' => 'DEMO-WOOL-SCARF', 'category' => 'demo-apparel', 'price' => 650000, 'description' => 'A soft woven scarf for cooler evenings.'],
            ['slug' => 'demo-ceramic-mug', 'name' => 'Demo Ceramic Mug', 'sku' => 'DEMO-CERAMIC-MUG', 'category' => 'demo-home-living', 'price' => 290000, 'description' => 'Hand-finished stoneware mug for everyday coffee.'],
            ['slug' => 'demo-linen-throw', 'name' => 'Demo Linen Throw', 'sku' => 'DEMO-LINEN-THROW', 'category' => 'demo-home-living', 'price' => 1250000, 'description' => 'Breathable linen throw with a soft washed finish.'],
            ['slug' => 'demo-face-serum', 'name' => 'Demo Face Serum', 'sku' => 'DEMO-FACE-SERUM', 'category' => 'demo-personal-care', 'price' => 540000, 'description' => 'A lightweight daily serum with a simple ingredient list.'],
            ['slug' => 'demo-hand-balm', 'name' => 'Demo Hand Balm', 'sku' => 'DEMO-HAND-BALM', 'category' => 'demo-personal-care', 'price' => 220000, 'description' => 'Nourishing hand balm in a pocket-friendly tin.'],
        ];

        foreach ($products as $position => $product) {
            $productId = $this->id('lprod', $product['slug']);
            $inserted = $this->insertIfMissing($pdo, 'products', ['slug' => $product['slug']], [
                'id' => $productId,
                'name' => $product['name'],
                'slug' => $product['slug'],
                'category_id' => $categoryIds[$product['category']] ?? null,
                'status' => 'active',
                'description' => $product['description'],
                'tags_json' => json_encode(['demo', 'launch'], JSON_THROW_ON_ERROR),
                'allow_backorder' => 0,
                'type' => 'simple',
                'store_id' => 'default',
                'channel_id' => 'default',
                'locale' => 'en',
                'currency' => 'VND',
                'publish_state' => 'published',
                'approval_status' => 'approved',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->bump($inserted, $created, $skipped, 'products');
            $existingProductId = $this->lookupId($pdo, 'products', 'slug', $product['slug'], 'id') ?? $productId;

            $variantId = $this->id('lvar', $product['sku']);
            $variantInserted = $this->insertIfMissing($pdo, 'product_variants', ['sku' => $product['sku']], [
                'id' => $variantId,
                'product_id' => $existingProductId,
                'sku' => $product['sku'],
                'price_minor' => $product['price'],
                'compare_price_minor' => null,
                'tax_class' => 'standard',
                'weight_g' => 300,
                'currency' => 'VND',
                'status' => 'active',
            ]);
            $this->bump($variantInserted, $created, $skipped, 'variants');
            if ($variantInserted) {
                $created['prices']++;
            } else {
                $skipped['prices']++;
            }
            $existingVariantId = $this->lookupId($pdo, 'product_variants', 'sku', $product['sku'], 'id') ?? $variantId;

            $inventoryInserted = $this->insertIfMissing($pdo, 'inventory_items', ['variant_id' => $existingVariantId, 'source_id' => 'default'], [
                'id' => $this->id('linv', $product['sku']),
                'variant_id' => $existingVariantId,
                'source_id' => 'default',
                'on_hand' => 25 + $position,
                'reserved' => 0,
                'low_threshold' => 5,
            ]);
            $this->bump($inventoryInserted, $created, $skipped, 'inventory');
        }
    }

    /**
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     */
    private function seedPages(PDO $pdo, array &$created, array &$skipped): void
    {
        $now = date('Y-m-d H:i:s');
        $pages = [
            'about' => ['About SiroCommerce', '<p>SiroCommerce is a demo storefront for everyday essentials: apparel, home and living, personal care, and food and beverage, chosen for quality materials and honest pricing.</p><p>Every product page lists materials, care instructions, and sizing, so you can buy once and buy well.</p>'],
            'shipping' => ['Shipping policy', '<p>Orders dispatch within two business days. Tracking is emailed as soon as the parcel leaves.</p><p>Most in-stock orders arrive within 2-5 business days. Delivery times depend on your address and the shipping method selected at checkout.</p>'],
            'returns' => ['Returns policy', '<p>Eligible items can be returned within 30 days of delivery in original condition.</p><p>Start a return from your account order history. Refunds go back to the original payment method once the return is received and checked.</p>'],
            'contact' => ['Contact us', '<p>Questions about an order? Reply to your confirmation email or use the contact form.</p><p>We answer on business days, usually within one working day. Include your order number so we can help faster.</p>'],
            'support' => ['Support', '<p>Need help with an order, a return, or a product? Start with the shipping and returns pages, or contact us and include your order number.</p><p>Support answers on business days, usually within one working day.</p>'],
            'faq' => ['Frequently asked questions', '<h2>How long does delivery take?</h2><p>Most in-stock orders arrive within 2-5 business days.</p><h2>Can I return an item?</h2><p>Eligible items can be returned within 30 days of delivery in original condition.</p><h2>How do I contact support?</h2><p>Use the contact page or the support link in the footer, and include your order number.</p>'],
            'privacy' => ['Privacy policy', '<p>We store only what is needed to fulfil orders and support your account. Consent choices are recorded as pseudonymous session hashes, never as raw IP addresses or personal data.</p><p>We never sell your personal data. You can ask for an export or deletion of your account data from your account settings.</p>'],
            'terms' => ['Terms of service', '<p>By ordering from SiroCommerce you agree to these terms. Prices and availability can change before checkout; the price confirmed at checkout is the price you pay.</p><p>Products are sold as described on their product pages. If an item arrives damaged or faulty, contact support within 30 days for a replacement or refund.</p>'],
            'cookie-policy' => ['Cookie policy', '<p>Necessary storage keeps the cart and session working. Analytics and marketing storage stay off until you explicitly opt in. Change your choice at any time from the footer.</p>'],
            'journal' => ['Journal', '<p>Notes from the SiroCommerce team: how products are made, how to care for them, and what is new in the store.</p><p>New entries appear here first, before they reach the homepage.</p>'],
            'size-guide' => ['Size guide', '<p>Measure yourself and compare with the tables on each product page. If you are between sizes, we recommend sizing up for relaxed fits and sizing down for close fits.</p><p>Still unsure? Contact support with the product name and your measurements and we will advise.</p>'],
            'delivery' => ['Delivery information', '<p>Orders dispatch within two business days. Tracking is emailed as soon as the parcel leaves.</p><p>Most in-stock orders arrive within 2-5 business days. Delivery times depend on your address and the shipping method selected at checkout.</p>'],
            'warranty' => ['Warranty', '<p>Products are covered against manufacturing defects for 12 months from delivery.</p><p>If an item fails under normal use, contact support with your order number and photos of the fault for a repair, replacement, or refund.</p>'],
            'about-us' => ['About us', '<p>SiroCommerce is a demo storefront for everyday essentials: apparel, home and living, personal care, and food and beverage, chosen for quality materials and honest pricing.</p><p>We believe good products should be easy to find, easy to understand, and easy to return.</p>'],
        ];
        $pagesVi = [
            'about' => ['Về SiroCommerce', '<p>SiroCommerce là cửa hàng demo cho những món thiết yếu hằng ngày: thời trang, nhà cửa và đời sống, chăm sóc cá nhân, thực phẩm và đồ uống, được chọn vì chất liệu tốt và giá cả trung thực.</p><p>Mỗi trang sản phẩm đều ghi rõ chất liệu, hướng dẫn bảo quản và kích thước, để bạn mua một lần và mua đúng.</p>'],
            'shipping' => ['Chính sách vận chuyển', '<p>Đơn hàng được gửi đi trong hai ngày làm việc. Mã theo dõi được gửi qua email ngay khi kiện hàng rời kho.</p><p>Hầu hết đơn có sẵn hàng đến nơi trong 2-5 ngày làm việc. Thời gian giao tùy thuộc địa chỉ của bạn và phương thức vận chuyển chọn khi thanh toán.</p>'],
            'returns' => ['Chính sách đổi trả', '<p>Sản phẩm đủ điều kiện có thể đổi trả trong 30 ngày kể từ khi giao, với tình trạng nguyên vẹn.</p><p>Bắt đầu đổi trả từ lịch sử đơn hàng trong tài khoản. Tiền hoàn về phương thức thanh toán gốc sau khi hàng trả được nhận và kiểm tra.</p>'],
            'contact' => ['Liên hệ', '<p>Có câu hỏi về đơn hàng? Hãy trả lời email xác nhận hoặc dùng biểu mẫu liên hệ.</p><p>Chúng tôi trả lời vào ngày làm việc, thường trong một ngày. Hãy kèm số đơn hàng để được hỗ trợ nhanh hơn.</p>'],
            'support' => ['Hỗ trợ', '<p>Cần hỗ trợ về đơn hàng, đổi trả hay sản phẩm? Hãy bắt đầu với trang vận chuyển và đổi trả, hoặc liên hệ kèm số đơn hàng.</p><p>Hỗ trợ trả lời vào ngày làm việc, thường trong một ngày.</p>'],
            'faq' => ['Câu hỏi thường gặp', '<h2>Giao hàng mất bao lâu?</h2><p>Hầu hết đơn có sẵn hàng đến nơi trong 2-5 ngày làm việc.</p><h2>Tôi có thể đổi trả sản phẩm không?</h2><p>Sản phẩm đủ điều kiện có thể đổi trả trong 30 ngày kể từ khi giao, với tình trạng nguyên vẹn.</p><h2>Làm sao liên hệ hỗ trợ?</h2><p>Dùng trang liên hệ hoặc liên kết hỗ trợ ở chân trang, và kèm số đơn hàng.</p>'],
            'privacy' => ['Chính sách riêng tư', '<p>Chúng tôi chỉ lưu những gì cần để hoàn thành đơn hàng và hỗ trợ tài khoản của bạn. Lựa chọn đồng ý được ghi dưới dạng mã băm phiên ẩn danh, không bao giờ là địa chỉ IP thô hay dữ liệu cá nhân.</p><p>Chúng tôi không bao giờ bán dữ liệu cá nhân của bạn. Bạn có thể yêu cầu xuất hoặc xóa dữ liệu tài khoản từ cài đặt tài khoản.</p>'],
            'terms' => ['Điều khoản dịch vụ', '<p>Khi đặt hàng từ SiroCommerce, bạn đồng ý với các điều khoản này. Giá và tình trạng hàng có thể thay đổi trước khi thanh toán; giá xác nhận khi thanh toán là giá bạn trả.</p><p>Sản phẩm được bán đúng mô tả trên trang sản phẩm. Nếu sản phẩm đến nơi bị hư hỏng hoặc lỗi, hãy liên hệ hỗ trợ trong 30 ngày để đổi hoặc hoàn tiền.</p>'],
            'cookie-policy' => ['Chính sách cookie', '<p>Lưu trữ cần thiết giữ giỏ hàng và phiên hoạt động. Lưu trữ phân tích và tiếp thị tắt cho đến khi bạn chủ động đồng ý. Thay đổi lựa chọn bất cứ lúc nào từ chân trang.</p>'],
            'journal' => ['Nhật ký', '<p>Ghi chép từ đội SiroCommerce: sản phẩm được làm thế nào, cách bảo quản, và những gì mới trong cửa hàng.</p><p>Bài mới xuất hiện tại đây trước, trước khi lên trang chủ.</p>'],
            'size-guide' => ['Hướng dẫn chọn cỡ', '<p>Đo số đo của bạn và so với bảng trên từng trang sản phẩm. Nếu ở giữa hai cỡ, chúng tôi khuyên chọn lớn hơn cho phom thoải mái và nhỏ hơn cho phom ôm.</p><p>Vẫn chưa chắc? Liên hệ hỗ trợ kèm tên sản phẩm và số đo, chúng tôi sẽ tư vấn.</p>'],
            'delivery' => ['Thông tin giao hàng', '<p>Đơn hàng được gửi đi trong hai ngày làm việc. Mã theo dõi được gửi qua email ngay khi kiện hàng rời kho.</p><p>Hầu hết đơn có sẵn hàng đến nơi trong 2-5 ngày làm việc. Thời gian giao tùy thuộc địa chỉ của bạn và phương thức vận chuyển chọn khi thanh toán.</p>'],
            'warranty' => ['Bảo hành', '<p>Sản phẩm được bảo hành lỗi sản xuất trong 12 tháng kể từ ngày giao.</p><p>Nếu sản phẩm lỗi khi sử dụng bình thường, hãy liên hệ hỗ trợ kèm số đơn hàng và ảnh lỗi để sửa chữa, đổi mới hoặc hoàn tiền.</p>'],
            'about-us' => ['Về chúng tôi', '<p>SiroCommerce là cửa hàng demo cho những món thiết yếu hằng ngày: thời trang, nhà cửa và đời sống, chăm sóc cá nhân, thực phẩm và đồ uống, được chọn vì chất liệu tốt và giá cả trung thực.</p><p>Chúng tôi tin sản phẩm tốt phải dễ tìm, dễ hiểu và dễ đổi trả.</p>'],
        ];
        foreach (['en' => $pages, 'vi' => $pagesVi] as $locale => $localizedPages) {
        foreach ($localizedPages as $slug => [$title, $body]) {
            foreach (self::PAGE_SCOPES as [$storeId, $channelId, $currency]) {
                // Lookup is scope-aware: the cms_pages identity is
                // (store_id, channel_id, slug, locale, currency), so the
                // same slug legitimately exists once per scope.
                $inserted = $this->insertIfMissing($pdo, 'cms_pages', ['slug' => $slug, 'locale' => $locale, 'store_id' => $storeId, 'channel_id' => $channelId, 'currency' => $currency], [
                    'id' => $this->id('lpage', $storeId . '/' . $channelId . '/' . $currency . '/' . $locale . '/' . $slug),
                    'slug' => $slug,
                    'title' => $title,
                    'body' => $body,
                    'status' => 'published',
                    'locale' => $locale,
                    'published_at' => $now,
                    'version' => 1,
                    'store_id' => $storeId,
                    'channel_id' => $channelId,
                    'currency' => $currency,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->bump($inserted, $created, $skipped, 'pages');
            }
        }
        }
    }

    /**
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     */
    private function seedPrimaryMenu(PDO $pdo, array &$created, array &$skipped): void
    {
        $items = [
            ['label' => 'Home', 'target' => '/', 'sort' => 1],
            ['label' => 'Products', 'target' => '/products', 'sort' => 2],
            ['label' => 'Shipping', 'target' => '/pages/shipping', 'sort' => 3],
            ['label' => 'Contact', 'target' => '/pages/contact', 'sort' => 4],
        ];

        $menuId = $this->id('lmenu', 'primary');
        $inserted = $this->insertIfMissing($pdo, 'cms_menus', ['key' => 'primary'], [
            'id' => $menuId,
            'key' => 'primary',
            'locale' => 'en',
            'status' => 'published',
            'version' => 1,
        ]);
        $this->bump($inserted, $created, $skipped, 'menus');
        if (!$inserted) {
            $skipped['menu_items'] += count($items);
            return;
        }

        foreach ($items as $item) {
            $createdItem = $this->insertIfMissing($pdo, 'cms_menu_items', ['menu_id' => $menuId, 'label' => $item['label']], [
                'id' => $this->id('lmenu', 'primary-' . $item['label']),
                'menu_id' => $menuId,
                'label' => $item['label'],
                'target' => $item['target'],
                'target_type' => 'path',
                'parent_id' => null,
                'sort' => $item['sort'],
                'status' => 'published',
            ]);
            $this->bump($createdItem, $created, $skipped, 'menu_items');
        }
    }

    /**
     * @param array<string, scalar|null> $lookup
     * @param array<string, scalar|null> $data
     */
    private function insertIfMissing(PDO $pdo, string $table, array $lookup, array $data): bool
    {
        $where = implode(' AND ', array_map(static fn (string $key): string => '`' . $key . '` = ?', array_keys($lookup)));
        $statement = $pdo->prepare('SELECT 1 FROM `' . $table . '` WHERE ' . $where . ' LIMIT 1');
        $statement->execute(array_values($lookup));
        if ($statement->fetchColumn() !== false) {
            return false;
        }

        $columns = $this->columns($pdo, $table);
        $row = array_merge($lookup, $data);
        $filtered = array_filter($row, static fn (string $key): bool => isset($columns[$key]), ARRAY_FILTER_USE_KEY);
        if ($filtered === []) {
            return false;
        }
        $names = array_keys($filtered);
        $quoted = array_map(static fn (string $name): string => '`' . $name . '`', $names);
        $insert = $pdo->prepare('INSERT INTO `' . $table . '` (' . implode(',', $quoted) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')');
        $insert->execute(array_values($filtered));
        return true;
    }

    /** @return array<string, true> */
    private function columns(PDO $pdo, string $table): array
    {
        if (isset($this->columns[$table])) {
            return $this->columns[$table];
        }
        $rawDriver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $driver = is_string($rawDriver) ? strtolower($rawDriver) : '';
        $statement = $driver === 'mysql'
            ? $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '`')
            : $pdo->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")');
        $columns = [];
        if ($statement === false) {
            return $this->columns[$table] = [];
        }
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = $row['Field'] ?? $row['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $columns[$name] = true;
            }
        }
        return $this->columns[$table] = $columns;
    }

    private function scalar(PDO $pdo, string $sql): mixed
    {
        try {
            $statement = $pdo->query($sql);
            if ($statement === false) {
                return 0;
            }
            $value = $statement->fetchColumn();
            return $value === false ? 0 : $value;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function lookupId(PDO $pdo, string $table, string $column, string $value, string $idColumn): ?string
    {
        try {
            $statement = $pdo->prepare('SELECT `' . $idColumn . '` FROM `' . $table . '` WHERE `' . $column . '` = ? LIMIT 1');
            $statement->execute([$value]);
            $id = $statement->fetchColumn();
            return is_string($id) && $id !== '' ? $id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, int> $created
     * @param array<string, int> $skipped
     * @param-out array<string, int> $created
     * @param-out array<string, int> $skipped
     */
    private function bump(bool $inserted, array &$created, array &$skipped, string $key): void
    {
        if ($inserted) {
            $created[$key]++;
        } else {
            $skipped[$key]++;
        }
    }

    private function id(string $prefix, string $seed): string
    {
        return substr($prefix . '_' . hash('sha256', $seed), 0, 26);
    }

    private function pdo(): PDO
    {
        return \Siro\Core\Database::connection();
    }
}
