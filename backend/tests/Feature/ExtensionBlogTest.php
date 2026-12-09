<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\Blog\BlogService;
use App\Extensions\Siro\Blog\Extension as BlogExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/blog: scoped posts/categories/tags with draft/published/
 * scheduled visibility, slug generation, XSS sanitization, public
 * list/detail/category/search/related contract, RSS, auth matrix,
 * packaging and QIT-lite. Pure internal logic.
 */
final class ExtensionBlogTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(BlogExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed, raw: string}
     */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'blog-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'blog', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'blog-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'blog-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new BlogExtension())->manifest()));
        $service->enable(BlogExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'USD');
    }

    private function enabledService(): BlogService
    {
        $service = new BlogService();
        $service->saveSettings($this->scope(), ['enabled' => true, 'title' => 'Journal', 'posts_per_page' => 2]);
        return $service;
    }

    public function testManifestAndMigrationDeclareScopedBlog(): void
    {
        self::assertContains(BlogExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new BlogExtension())->manifest();
        self::assertSame('siro/blog', $manifest['id']);
        self::assertSame(['blog:read', 'blog:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206200001_create_ext_blog.php', $manifest['migrations'][0]);
        self::assertSame(['footer'], $manifest['slots']['storefront']);
        self::assertSame('admin/posts', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/categories', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('admin/tags', $manifest['admin']['panels'][2]['endpoint']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][3]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][4]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/Blog/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/blog', $package['id'] ?? null);
        self::assertSame(['footer'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_blog_settings', 'ext_blog_categories', 'ext_blog_posts'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/blog/admin/posts', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/blog/admin/posts', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/blog/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('Blog', $allowed['json']['data']['title']);
        self::assertArrayHasKey('table', $allowed['json']['data']);

        // Public contract works without auth, empty while disabled.
        $public = $this->call('GET', '/api/ext/siro/blog/public/posts', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['enabled']);
        self::assertSame([], $public['json']['data']['posts']);
    }

    public function testPostCrudSlugSeoAndExcerpt(): void
    {
        $this->enablePlugin();
        $service = $this->enabledService();
        $scope = $this->scope();
        $category = $service->saveCategory($scope, ['name' => 'Tin tức', 'description' => 'News']);
        self::assertSame('tin-tuc', $category['slug']);

        $post = $service->createPost($scope, [
            'title' => 'Bài viết mới nhất!',
            'body' => '<p>Hello <strong>world</strong> of commerce.</p>',
            'category_slug' => 'tin-tuc',
            'tags' => ['Sale', 'sale', 'Hướng dẫn'],
            'status' => 'published',
            'author_name' => 'Felix',
            'cover_image_url' => 'https://cdn.example/cover.jpg',
        ]);
        self::assertSame('bai-viet-moi-nhat', $post['slug']);
        self::assertTrue($post['is_live']);
        self::assertNotNull($post['published_at']);
        self::assertSame('Hello world of commerce.', $post['excerpt']);
        self::assertSame(
            [['name' => 'Sale', 'slug' => 'sale'], ['name' => 'Hướng dẫn', 'slug' => 'huong-dan']],
            $post['tags']
        );
        self::assertSame('tin-tuc', $post['category']['slug']);
        // SEO fallbacks: title/excerpt/cover.
        self::assertSame('Bài viết mới nhất!', $post['seo']['title']);
        self::assertSame('Hello world of commerce.', $post['seo']['description']);
        self::assertSame('https://cdn.example/cover.jpg', $post['seo']['og_image_url']);

        // Slug collision gets a suffix, explicit slug is normalized.
        $second = $service->createPost($scope, ['title' => 'Bài viết mới nhất!', 'status' => 'draft']);
        self::assertSame('bai-viet-moi-nhat-2', $second['slug']);
        self::assertFalse($second['is_live']);

        $updated = $service->updatePost($scope, (string) $post['id'], [
            'seo_title' => 'SEO title',
            'seo_description' => 'SEO description',
            'category_slug' => '',
            'tags' => [],
        ]);
        self::assertSame('SEO title', $updated['seo']['title']);
        self::assertNull($updated['category']);
        self::assertSame([], $updated['tags']);
        self::assertSame('bai-viet-moi-nhat', $updated['slug'], 'slug stays stable on partial update');

        $deleted = $service->deletePost($scope, (string) $second['id']);
        self::assertTrue($deleted['deleted']);
        self::assertNull($service->adminPost($scope, (string) $second['id']));
    }

    public function testVisibilityDraftScheduledAndFuture(): void
    {
        $this->enablePlugin();
        $service = $this->enabledService();
        $scope = $this->scope();
        $service->createPost($scope, ['title' => 'Draft post', 'status' => 'draft']);
        $service->createPost($scope, [
            'title' => 'Future scheduled',
            'status' => 'scheduled',
            'published_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $service->createPost($scope, [
            'title' => 'Due scheduled',
            'status' => 'scheduled',
            'published_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        $service->createPost($scope, [
            'title' => 'Future published',
            'status' => 'published',
            'published_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $service->createPost($scope, ['title' => 'Live post', 'status' => 'published']);

        $public = $service->publicPosts($scope, null, null, null, 1, 50);
        $titles = array_column($public['posts'], 'title');
        sort($titles);
        self::assertSame(['Due scheduled', 'Live post'], $titles);
        self::assertNull($service->publicPost($scope, 'draft-post'));
        self::assertNull($service->publicPost($scope, 'future-scheduled'));
        self::assertNotNull($service->publicPost($scope, 'due-scheduled'));

        $status = $service->status($scope);
        self::assertSame(5, $status['posts']);
        self::assertSame(2, $status['live']);
        self::assertSame(1, $status['draft']);
        self::assertSame(2, $status['scheduled']);

        // Scheduled without a date is rejected.
        try {
            $service->createPost($scope, ['title' => 'No date', 'status' => 'scheduled']);
            self::fail('scheduled post without published_at must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('published_at is required', $exception->getMessage());
        }
    }

    public function testSanitizerStripsXssAndKeepsRichText(): void
    {
        $dirty = '<p onclick="alert(1)">Hi<script>alert(2)</script>'
            . '<a href="javascript:alert(3)">bad</a>'
            . '<a href="https://example.com/x" target="_blank">good</a>'
            . '<img src="https://cdn.example/a.jpg" alt="A" onerror="alert(4)">'
            . '<iframe src="https://evil.example"></iframe>'
            . '<div><strong>kept</strong></div>'
            . '<p style="color:red">styled</p></p>';
        $clean = BlogService::sanitizeHtml($dirty);
        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('onerror', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringNotContainsString('<iframe', $clean);
        self::assertStringNotContainsString('style=', $clean);
        self::assertStringNotContainsString('<div', $clean);
        self::assertStringContainsString('<strong>kept</strong>', $clean);
        self::assertStringContainsString('href="https://example.com/x"', $clean);
        self::assertStringContainsString('rel="noopener noreferrer"', $clean);
        self::assertStringContainsString('src="https://cdn.example/a.jpg"', $clean);

        // Sanitization also happens on save, and unsafe cover URLs are rejected.
        $this->enablePlugin();
        $service = $this->enabledService();
        $post = $service->createPost($this->scope(), [
            'title' => 'XSS attempt',
            'body' => $dirty,
            'status' => 'published',
        ]);
        self::assertStringNotContainsString('<script', (string) $post['body']);
        try {
            $service->createPost($this->scope(), [
                'title' => 'Bad cover',
                'cover_image_url' => 'javascript:alert(1)',
            ]);
            self::fail('javascript: cover URL must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('cover_image_url', $exception->getMessage());
        }
    }

    public function testCategoryTagSearchRelatedAndPagination(): void
    {
        $this->enablePlugin();
        $service = $this->enabledService(); // posts_per_page = 2
        $scope = $this->scope();
        $service->saveCategory($scope, ['name' => 'Guides']);
        $service->saveCategory($scope, ['name' => 'News']);
        $a = $service->createPost($scope, [
            'title' => 'Alpha guide', 'body' => '<p>alpha body</p>', 'status' => 'published',
            'category_slug' => 'guides', 'tags' => ['sale'],
            'published_at' => date('Y-m-d H:i:s', time() - 300),
        ]);
        $service->createPost($scope, [
            'title' => 'Beta guide', 'body' => '<p>beta</p>', 'status' => 'published',
            'category_slug' => 'guides', 'tags' => ['new'],
            'published_at' => date('Y-m-d H:i:s', time() - 200),
        ]);
        $service->createPost($scope, [
            'title' => 'Gamma news', 'body' => '<p>gamma sale</p>', 'status' => 'published',
            'category_slug' => 'news', 'tags' => ['sale'],
            'published_at' => date('Y-m-d H:i:s', time() - 100),
        ]);

        $page1 = $service->publicPosts($scope);
        self::assertSame(3, $page1['total']);
        self::assertSame(2, $page1['pages']);
        self::assertCount(2, $page1['posts']);
        self::assertSame('Gamma news', $page1['posts'][0]['title'], 'newest first');
        $page2 = $service->publicPosts($scope, null, null, null, 2);
        self::assertCount(1, $page2['posts']);

        $byCategory = $service->publicPosts($scope, 'guides', null, null, 1, 50);
        self::assertSame(2, $byCategory['total']);
        $byTag = $service->publicPosts($scope, null, 'sale', null, 1, 50);
        self::assertSame(2, $byTag['total']);
        $bySearch = $service->publicPosts($scope, null, null, 'alpha', 1, 50);
        self::assertSame(1, $bySearch['total']);
        self::assertSame('Alpha guide', $bySearch['posts'][0]['title']);
        $unknownCategory = $service->publicPosts($scope, 'nope', null, null, 1, 50);
        self::assertSame(0, $unknownCategory['total']);

        // Related: same category (Beta) outranks shared tag only (Gamma).
        $detail = $service->publicPost($scope, (string) $a['slug']);
        self::assertNotNull($detail);
        self::assertSame(['Beta guide', 'Gamma news'], array_column($detail['related'], 'title'));

        // Category delete un-categorizes posts instead of deleting them.
        $removed = $service->deleteCategory($scope, 'guides');
        self::assertTrue($removed['deleted']);
        self::assertSame(2, $removed['posts_uncategorized']);
        self::assertSame(3, $service->publicPosts($scope, null, null, null, 1, 50)['total']);

        // Tag delete strips the tag everywhere in scope.
        $tagRemoved = $service->deleteTag($scope, 'sale');
        self::assertSame(2, $tagRemoved['posts_updated']);
        self::assertSame(0, $service->publicPosts($scope, null, 'sale', null, 1, 50)['total']);
    }

    public function testScopeIsolation(): void
    {
        $this->enablePlugin();
        $service = $this->enabledService();
        $service->createPost($this->scope(), ['title' => 'Default store post', 'status' => 'published']);

        $other = $this->scope('other-store', 'web');
        self::assertSame(0, $service->publicPosts($other)['total'], 'disabled + empty in other scope');
        $service->saveSettings($other, ['enabled' => true]);
        self::assertSame(0, $service->publicPosts($other)['total']);
        self::assertNull($service->publicPost($other, 'default-store-post'));
        // Same slug is free in the other scope.
        $post = $service->createPost($other, ['title' => 'Default store post', 'status' => 'published']);
        self::assertSame('default-store-post', $post['slug']);
    }

    public function testInvalidInputReturns422(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $noTitle = $this->call('POST', '/api/ext/siro/blog/admin/posts', [
            'status' => 'published',
        ], $this->headers($admin['access']));
        self::assertSame(422, $noTitle['status'], $noTitle['raw']);

        $badStatus = $this->call('POST', '/api/ext/siro/blog/admin/posts', [
            'title' => 'X', 'status' => 'archived',
        ], $this->headers($admin['access']));
        self::assertSame(422, $badStatus['status'], $badStatus['raw']);

        $badCategory = $this->call('POST', '/api/ext/siro/blog/admin/posts', [
            'title' => 'X', 'category_slug' => 'missing',
        ], $this->headers($admin['access']));
        self::assertSame(422, $badCategory['status'], $badCategory['raw']);

        $badSettings = $this->call('PUT', '/api/ext/siro/blog/admin/settings', [
            'posts_per_page' => 999,
        ], $this->headers($admin['access']));
        self::assertSame(422, $badSettings['status'], $badSettings['raw']);
    }

    public function testHttpPublicContractAdminPanelsAndRss(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/blog/admin/settings', [
            'enabled' => true, 'title' => 'Journal', 'description' => 'Store stories',
        ], $this->headers($admin['access']));
        $category = $this->call('PUT', '/api/ext/siro/blog/admin/categories', [
            'name' => 'Guides',
        ], $this->headers($admin['access']));
        self::assertSame(200, $category['status'], $category['raw']);

        $created = $this->call('POST', '/api/ext/siro/blog/admin/posts', [
            'title' => 'Hello World & friends',
            'body' => '<p>First post body.</p>',
            'status' => 'published',
            'category_slug' => 'guides',
            'tags' => ['sale'],
        ], $this->headers($admin['access']));
        self::assertSame(201, $created['status'], $created['raw']);
        self::assertIsArray($created['json']);
        self::assertSame('hello-world-friends', $created['json']['data']['slug']);

        $list = $this->call('GET', '/api/ext/siro/blog/public/posts', [], $this->scopeHeaders());
        self::assertSame(200, $list['status']);
        self::assertIsArray($list['json']);
        self::assertTrue($list['json']['data']['enabled']);
        self::assertSame('Journal', $list['json']['data']['title']);
        self::assertCount(1, $list['json']['data']['posts']);
        self::assertSame('guides', $list['json']['data']['categories'][0]['slug']);
        self::assertSame(1, $list['json']['data']['categories'][0]['posts']);

        $detail = $this->call('GET', '/api/ext/siro/blog/public/posts/hello-world-friends', [], $this->scopeHeaders());
        self::assertSame(200, $detail['status'], $detail['raw']);
        self::assertIsArray($detail['json']);
        self::assertSame([], $detail['json']['data']['related']);

        $missing = $this->call('GET', '/api/ext/siro/blog/public/posts/nope', [], $this->scopeHeaders());
        self::assertSame(404, $missing['status']);

        $adminPosts = $this->call('GET', '/api/ext/siro/blog/admin/posts', [], $this->headers($admin['access']));
        self::assertIsArray($adminPosts['json']);
        self::assertArrayHasKey('table', $adminPosts['json']['data']);
        self::assertSame('published', $adminPosts['json']['data']['table']['rows'][0]['status']);

        $rss = $this->call('GET', '/api/ext/siro/blog/public/rss', [], $this->scopeHeaders(), [
            'site_url' => 'https://shop.example',
        ]);
        self::assertSame(200, $rss['status']);
        self::assertStringContainsString('<rss version="2.0">', $rss['raw']);
        self::assertStringContainsString('<title>Journal</title>', $rss['raw']);
        self::assertStringContainsString('https://shop.example/blog/hello-world-friends', $rss['raw']);
        self::assertStringContainsString('Hello World &amp; friends', $rss['raw']);
        self::assertStringContainsString('<category>Guides</category>', $rss['raw']);

        // A hostile site_url never reaches the feed.
        $hostile = $this->call('GET', '/api/ext/siro/blog/public/rss', [], $this->scopeHeaders(), [
            'site_url' => 'https://shop.example/"><script>alert(1)</script>',
        ]);
        self::assertStringNotContainsString('<script>', $hostile['raw']);
        self::assertStringContainsString('<link>/blog/hello-world-friends</link>', $hostile['raw']);
    }

    public function testSlugSuffixFitsColumnAndCategorySlugConflictIs422(): void
    {
        $this->enablePlugin();
        $service = $this->enabledService();
        $scope = $this->scope();

        // A 191-char explicit post slug colliding must suffix within the
        // 191-char column, never overflow it (MySQL strict: error 1406).
        $longSlug = str_repeat('a', BlogService::POST_SLUG_MAX);
        $first = $service->createPost($scope, ['title' => 'Long slug', 'slug' => $longSlug]);
        self::assertSame($longSlug, $first['slug']);
        $second = $service->createPost($scope, ['title' => 'Long slug again', 'slug' => $longSlug]);
        self::assertLessThanOrEqual(BlogService::POST_SLUG_MAX, strlen((string) $second['slug']));
        self::assertStringEndsWith('-2', (string) $second['slug']);
        self::assertNotSame($first['slug'], $second['slug']);

        // Same for the 160-char category slug column with an auto slug.
        $longName = trim(str_repeat('word ', 32)); // 159 chars, slug near the 160 cap
        $catA = $service->saveCategory($scope, ['name' => $longName]);
        $catB = $service->saveCategory($scope, ['name' => $longName]);
        self::assertLessThanOrEqual(BlogService::CATEGORY_SLUG_MAX, strlen((string) $catA['slug']));
        self::assertLessThanOrEqual(BlogService::CATEGORY_SLUG_MAX, strlen((string) $catB['slug']));
        self::assertNotSame($catA['slug'], $catB['slug']);

        // Explicit category slug owned by another category: conflict,
        // never a silent overwrite of that category's name/description.
        $guides = $service->saveCategory($scope, [
            'name' => 'Guides', 'slug' => 'guides', 'description' => 'Original',
        ]);
        try {
            $service->saveCategory($scope, [
                'name' => 'Hijacked', 'slug' => 'guides', 'description' => 'Overwritten',
            ]);
            self::fail('explicit slug conflict must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('already in use', $exception->getMessage());
        }
        $after = $service->categories($scope);
        $stillGuides = array_values(array_filter(
            $after,
            static fn (array $c): bool => $c['slug'] === 'guides'
        ));
        self::assertCount(1, $stillGuides);
        self::assertSame('Guides', $stillGuides[0]['name']);
        self::assertSame('Original', $stillGuides[0]['description']);

        // Editing by id with the same slug still works.
        $edited = $service->saveCategory($scope, [
            'id' => $guides['id'], 'name' => 'Guides & tips', 'slug' => 'guides',
        ]);
        self::assertSame('Guides & tips', $edited['name']);
        self::assertSame('guides', $edited['slug']);
    }

    public function testLargeBodyRoundTripsAndMigrationWidensMysqlColumn(): void
    {
        $migration = file_get_contents(
            $this->basePath() . '/app/Extensions/Siro/Blog/migrations/20261206200001_create_ext_blog.php'
        );
        self::assertIsString($migration);
        self::assertStringContainsString('LONGTEXT', $migration);

        $this->enablePlugin();
        if (Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $type = Database::connection()->query(
                "SELECT DATA_TYPE FROM information_schema.COLUMNS "
                . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ext_blog_posts' AND COLUMN_NAME = 'body'"
            );
            self::assertNotFalse($type);
            self::assertSame('longtext', $type->fetchColumn());
        }
        $service = $this->enabledService();
        // Above MySQL TEXT's 65,535-byte cap, below the 200,000 limit.
        $body = '<p>' . str_repeat('a', 150_000) . '</p>';
        $post = $service->createPost($this->scope(), [
            'title' => 'Large body', 'body' => $body, 'status' => 'published',
        ]);
        self::assertSame(strlen($body), strlen((string) $post['body']));
    }

    public function testRssStripsControlCharsAndGuidPermalinkMatchesLink(): void
    {
        $this->enablePlugin();
        $service = $this->enabledService();
        $service->createPost($this->scope(), [
            'title' => "Control\x01\x0B chars & <tags>",
            'excerpt' => "Excerpt\x1F here",
            'status' => 'published',
        ]);

        $relative = $service->rss($this->scope());
        self::assertStringContainsString('<guid isPermaLink="false">/blog/', $relative);
        $document = new \DOMDocument();
        self::assertTrue(
            $document->loadXML($relative),
            'RSS with control chars in title/excerpt must stay valid XML'
        );

        $absolute = $service->rss($this->scope(), 'https://shop.example');
        self::assertStringContainsString(
            '<guid isPermaLink="true">https://shop.example/blog/',
            $absolute
        );
        self::assertTrue($document->loadXML($absolute));
    }

    public function testSanitizerFallbackMatchesDomContract(): void
    {
        $fallback = new \ReflectionMethod(BlogService::class, 'sanitizeHtmlFallback');
        $fallback->setAccessible(true);
        $payloads = [
            '<p><a href=javascript:alert(1)>x</a></p>',
            '<p><a href="java&#115;cript:alert(1)">x</a></p>',
            '<p><a href = javascript:alert(1)>x</a></p>',
            "<p><a href='vbscript:msgbox'>x</a></p>",
            '<p style="color:red;position:fixed;inset:0">x</p>',
            '<img src=x onerror=alert(1)>',
            '<p onclick=alert(1)>x</p>',
            '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>',
            '<p><a href="//evil.example/x">proto-rel</a></p>',
            '<script>alert(1)</script><p>kept</p>',
        ];
        foreach ($payloads as $payload) {
            $clean = $fallback->invoke(null, $payload);
            self::assertIsString($clean);
            self::assertStringNotContainsString('javascript:', $clean, $payload);
            self::assertStringNotContainsString('vbscript:', $clean, $payload);
            self::assertStringNotContainsString('data:text', $clean, $payload);
            self::assertStringNotContainsString('style=', $clean, $payload);
            self::assertStringNotContainsString('onerror', $clean, $payload);
            self::assertStringNotContainsString('onclick', $clean, $payload);
            self::assertStringNotContainsString('<script', $clean, $payload);
            self::assertStringNotContainsString('//evil.example', $clean, $payload);
        }
        $rich = '<p><a href=" https://example.com/x?a=1&amp;b=2 ">ok</a> '
            . '<img src="https://cdn.example/a.png" alt="A" width="640"></p>'
            . '<table><tr><td colspan="2">c</td></tr></table>';
        $clean = $fallback->invoke(null, $rich);
        self::assertIsString($clean);
        self::assertStringContainsString('href="https://example.com/x?a=1&amp;b=2"', $clean);
        self::assertStringContainsString('rel="noopener noreferrer"', $clean);
        self::assertStringContainsString('src="https://cdn.example/a.png"', $clean);
        self::assertStringContainsString('colspan="2"', $clean);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/Blog';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'blog-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/blog/admin/settings', [
            'enabled' => true,
        ], $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(BlogExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/blog/admin/posts', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(BlogExtension::id(), true);
        foreach (['ext_blog_settings', 'ext_blog_categories', 'ext_blog_posts'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }
}
