<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Cms\Application\CmsService;
use App\Modules\Launch\Application\DemoSeedService;
use App\Modules\Launch\Domain\LaunchSeedRefused;
use App\Modules\Platform\Infrastructure\CmsStoreAdapter;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Tests\TestCase;

final class LaunchDemoSeedTest extends TestCase
{
    public function testSeedCreatesLaunchDataAndIsIdempotent(): void
    {
        $service = new DemoSeedService();
        $first = $service->seed();

        self::assertSame(3, $first['created']['theme']);
        self::assertSame(3, $first['created']['categories']);
        self::assertSame(6, $first['created']['products']);
        self::assertSame(6, $first['created']['variants']);
        self::assertSame(6, $first['created']['inventory']);
        self::assertSame(6, $first['created']['prices']);
        // 14 slugs x 3 scopes (launch-demo, prod B2C web/USD, B2C web/VND)
        // x 2 locales (en + vi; vi shoppers previously 404'd on every page).
        self::assertSame(84, $first['created']['pages']);
        self::assertSame(1, $first['created']['menus']);
        self::assertSame(4, $first['created']['menu_items']);
        self::assertSame(0, array_sum($first['skipped']));

        self::assertSame(3, $this->countRows("SELECT COUNT(*) FROM categories WHERE slug LIKE 'demo-%'"));
        self::assertSame(6, $this->countRows("SELECT COUNT(*) FROM products WHERE slug LIKE 'demo-%'"));
        self::assertSame(84, $this->countRows("SELECT COUNT(*) FROM cms_pages WHERE slug IN ('about','shipping','returns','contact','support','faq','privacy','terms','cookie-policy','journal','size-guide','delivery','warranty','about-us') AND status = 'published'"));
        self::assertSame(28, $this->countRows("SELECT COUNT(*) FROM cms_pages WHERE status = 'published' AND store_id = 'default' AND channel_id = 'web' AND currency = 'USD'"));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM cms_menus WHERE key = 'primary' AND status = 'published'"));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM storefront_configs WHERE status = 'published' AND version >= 1"));

        // Every slug resolves through the same read path the public API
        // uses (CmsController::show -> CmsService::published), under the
        // production B2C scope (default/web/en/USD).
        $cms = new CmsService(new CmsStoreAdapter());
        $prodScope = new CommerceScope('default', 'web', 'en', 'USD');
        foreach (DemoSeedService::PAGE_SLUGS as $slug) {
            $page = $cms->published($slug, 'en', $prodScope);
            self::assertNotNull($page, "slug '{$slug}' must resolve under the prod scope");
            self::assertNotSame('', trim((string) ($page['body'] ?? '')));
            // Vietnamese shoppers get the Vietnamese page, not a 404;
            // other locales fall back to English instead of 404ing.
            $vi = $cms->published($slug, 'vi', new CommerceScope('default', 'web', 'vi', 'USD'));
            self::assertNotNull($vi, "slug '{$slug}' must resolve in vi");
            self::assertSame('vi', $vi['locale'] ?? null);
            $ja = $cms->published($slug, 'ja', new CommerceScope('default', 'web', 'ja', 'USD'));
            self::assertNotNull($ja, "slug '{$slug}' must fall back for ja");
            self::assertSame('en', $ja['locale'] ?? null);
        }

        $second = $service->seed();
        self::assertSame(0, array_sum($second['created']));
        self::assertSame($first['created'], $second['skipped']);
        self::assertSame(6, $this->countRows("SELECT COUNT(*) FROM products WHERE slug LIKE 'demo-%'"));
    }

    public function testSeedPagesOnlyCreatesAllSlugsInEveryScopeAndIsIdempotent(): void
    {
        $service = new DemoSeedService();
        $first = $service->seedPagesOnly();

        self::assertSame(84, $first['created']['pages']);
        self::assertSame(0, $first['created']['products']);
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM products WHERE slug LIKE 'demo-%'"));
        self::assertSame(28, $this->countRows("SELECT COUNT(*) FROM cms_pages WHERE status = 'published' AND store_id = 'default' AND channel_id = 'default' AND currency = 'VND'"));
        self::assertSame(28, $this->countRows("SELECT COUNT(*) FROM cms_pages WHERE status = 'published' AND store_id = 'default' AND channel_id = 'web' AND currency = 'USD'"));
        self::assertSame(28, $this->countRows("SELECT COUNT(*) FROM cms_pages WHERE status = 'published' AND store_id = 'default' AND channel_id = 'web' AND currency = 'VND'"));

        $second = $service->seedPagesOnly();
        self::assertSame(0, array_sum($second['created']));
        self::assertSame($first['created'], $second['skipped']);
        self::assertSame(84, $this->countRows("SELECT COUNT(*) FROM cms_pages WHERE status = 'published'"));
    }

    public function testSeedPreservesExistingOperatorData(): void
    {
        Database::execute(
            'INSERT INTO products (id, name, slug, status) VALUES (?,?,?,?)',
            ['real-1', 'Real product', 'real-product', 'active'],
        );

        (new DemoSeedService())->seed();

        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM products WHERE slug = 'real-product' AND status = 'active'"));
        self::assertSame(6, $this->countRows("SELECT COUNT(*) FROM products WHERE slug LIKE 'demo-%'"));
    }

    public function testSeedRefusesEstablishedCatalog(): void
    {
        for ($index = 1; $index <= 51; $index++) {
            Database::execute(
                'INSERT INTO products (id, name, slug, status) VALUES (?,?,?,?)',
                ['real-' . $index, 'Real ' . $index, 'real-' . $index, 'active'],
            );
        }

        $this->expectException(LaunchSeedRefused::class);
        $this->expectExceptionMessage('51 active products');
        (new DemoSeedService())->seed();
    }

    public function testSeedPagesOnlyRollsBackAndRethrowsWhenPagesTableIsMissing(): void
    {
        Database::connection()->exec('DROP TABLE cms_pages');

        try {
            (new DemoSeedService())->seedPagesOnly();
            self::fail('Expected seedPagesOnly() to throw.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no such table', $e->getMessage());
        }
        self::assertFalse(Database::connection()->inTransaction());
    }

    public function testSeedRollsBackAndRethrowsWhenProductsTableIsMissing(): void
    {
        // The products COUNT in seed() fails soft (scalar() swallows it and
        // reports 0), but the later product insert throws, so the whole
        // seed — including the categories written before it — rolls back.
        Database::connection()->exec('DROP TABLE products');

        try {
            (new DemoSeedService())->seed();
            self::fail('Expected seed() to throw.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no such table', $e->getMessage());
        }
        self::assertFalse(Database::connection()->inTransaction());
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM categories WHERE slug LIKE 'demo-%'"));
    }

    private function countRows(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }
}
