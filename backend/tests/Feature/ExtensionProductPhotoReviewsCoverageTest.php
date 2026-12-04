<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ProductPhotoReviews\Extension as PhotoReviewsExtension;
use App\Extensions\Siro\ProductPhotoReviews\PhotoReviewsController;
use App\Extensions\Siro\ProductPhotoReviews\PhotoReviewsService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Review\Application\ReviewService;
use App\Modules\Review\Contracts\ReviewStore;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Product Photo Reviews (siro/product-photo-reviews).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionProductPhotoReviewsTest: reviews() resolver guard,
 * listGallery blank-id skip + limit early-return, adminQueue state
 * default/bad-state/blank-row/product filter, moderateMedia /
 * moderateReview guards + saved-row-missing, ensureRows insert
 * failure swallow, reviewImages fallbacks + 5-cap, cleanNote /
 * plain-text arms, controller scope-400s + 409 + adminList 422 +
 * moderateReview blank-id 422, and Extension::config(). Harness
 * copied from ExtensionProductPhotoReviewsTest; review data is
 * driven through a fake ReviewStore (ReviewService itself is final).
 */
final class ExtensionProductPhotoReviewsCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(PhotoReviewsExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        Event::flush();
        ExtensionRegistry::reset();
        Container::setInstance(new Container());
        parent::tearDown();
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed}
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
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'photo-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'photo', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web', ?string $key = null): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $key ?? ('photo-cov-' . bin2hex(random_bytes(6))),
        ];
        if ($access !== null && $access !== '') {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'photo-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePhotoReviews(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new PhotoReviewsExtension())->manifest()));
        $service->enable(PhotoReviewsExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    /**
     * A real ReviewService driven by a fake store, so published()/all()
     * return exactly the review rows the test needs (including rows the
     * real store could never produce, e.g. a blank review id).
     *
     * @param list<array<string, mixed>> $published
     * @param list<array<string, mixed>> $all
     */
    private function fakeReviews(array $published = [], array $all = []): ReviewService
    {
        $store = new class($published, $all) implements ReviewStore {
            /** @param list<array<string, mixed>> $published @param list<array<string, mixed>> $all */
            public function __construct(private readonly array $published, private readonly array $all) {}
            /** @return array<int, array<string, mixed>> */
            public function published(string $productId): array { return $this->published; }
            /** @return array<string, mixed>|null */
            public function ownedOrderLine(string $customerId, string $orderId, string $lineId): ?array { return null; }
            public function alreadySubmitted(string $customerId, string $lineId): bool { return false; }
            /** @param array<string, mixed> $data @return array<string, mixed> */
            public function create(array $data): array { return $data; }
            /** @return array<int, array<string, mixed>> */
            public function all(): array { return $this->all; }
            /** @return array<string, mixed>|null */
            public function moderate(string $id, string $status, string $note): ?array { return null; }
        };
        return new ReviewService($store);
    }

    private function plugin(?ReviewService $reviews = null): PhotoReviewsService
    {
        return new PhotoReviewsService($reviews);
    }

    /** @return array<string, mixed> A review row shaped like the real store's. */
    private function reviewRow(string $id, string $productId, string $status = 'approved', ?string $imagesJson = null): array
    {
        return [
            'id' => $id, 'product_id' => $productId, 'status' => $status,
            'rating' => 5, 'title' => 'Great', 'images_json' => $imagesJson,
            'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Seed a media row directly.
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedMediaRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'review_id' => 'rev-1', 'product_id' => 'p-rev-1',
            'url' => '/storage/uploads/rev-1.jpg', 'sort' => 0, 'status' => 'pending',
            'moderation_note' => '', 'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_product_review_media')->insert($row);
        return (string) $row['id'];
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    private function abortTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'cov-abort'); END;"
        );
    }

    private function deleteTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . ' BEGIN DELETE FROM ' . $table . ' WHERE id = NEW.id; END;'
        );
    }

    private function dropTrigger(string $name): void
    {
        Database::connection()->exec('DROP TRIGGER IF EXISTS ' . $name);
    }

    /** @return array{status: int, json: mixed} */
    private function directCall(PhotoReviewsController $controller, string $method, Request $request): array
    {
        $response = $controller->{$method}($request);
        self::assertInstanceOf(Response::class, $response);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    // ------------------------------------------------------------ reviews() resolver guard (62)

    public function testReviewsResolverThrows(): void
    {
        $this->enablePhotoReviews();
        Container::getInstance()->instance(ReviewService::class, new \stdClass());
        try {
            $this->plugin()->listGallery($this->scope(), 'p-rev-1');
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('ReviewService could not be resolved from the container', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    // ------------------------------------------------------------ listGallery arms (82, 96)

    public function testListGallerySkipsBlankReviewId(): void
    {
        $this->enablePhotoReviews();
        $reviews = $this->fakeReviews([$this->reviewRow('', 'p-rev-1')]);
        $items = $this->plugin($reviews)->listGallery($this->scope(), 'p-rev-1');
        self::assertSame([], $items);
    }

    public function testListGalleryLimitReturnsEarly(): void
    {
        $this->enablePhotoReviews();
        $images = json_encode(['/storage/uploads/rev-1.jpg', '/storage/uploads/rev-2.jpg'], JSON_THROW_ON_ERROR);
        $reviews = $this->fakeReviews([$this->reviewRow('rev-1', 'p-rev-1', 'approved', $images)]);
        $items = $this->plugin($reviews)->listGallery($this->scope(), 'p-rev-1', 1);
        self::assertCount(1, $items);
        self::assertSame('/storage/uploads/rev-1.jpg', $items[0]['url'] ?? null);
    }

    // ------------------------------------------------------------ adminQueue arms (113, 116, 125, 128)

    public function testAdminQueueEmptyStateDefaultsToPending(): void
    {
        $this->enablePhotoReviews();
        $images = json_encode(['/storage/uploads/rev-1.jpg'], JSON_THROW_ON_ERROR);
        $reviews = $this->fakeReviews([], [$this->reviewRow('rev-1', 'p-rev-1', 'pending', $images)]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), '');
        self::assertCount(1, $items);
        self::assertSame('pending', $items[0]['status'] ?? null);
    }

    public function testAdminQueueBadStateThrows(): void
    {
        $this->enablePhotoReviews();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('state must be pending, approved, rejected or all');
        $this->plugin()->adminQueue($this->scope(), 'bogus');
    }

    public function testAdminQueueSkipsBlankReview(): void
    {
        $this->enablePhotoReviews();
        $reviews = $this->fakeReviews([], [
            $this->reviewRow('', 'p-rev-1'),
            $this->reviewRow('rev-2', ''),
        ]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all');
        self::assertSame([], $items);
    }

    public function testAdminQueueFiltersByProduct(): void
    {
        $this->enablePhotoReviews();
        $images = json_encode(['/storage/uploads/rev-1.jpg'], JSON_THROW_ON_ERROR);
        $reviews = $this->fakeReviews([], [
            $this->reviewRow('rev-1', 'p-rev-1', 'pending', $images),
            $this->reviewRow('rev-2', 'p-rev-2', 'pending', $images),
        ]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all', 'p-rev-1');
        self::assertCount(1, $items);
        self::assertSame('p-rev-1', $items[0]['product_id'] ?? null);
    }

    // ------------------------------------------------------------ moderateMedia / moderateReview guards (208, 212, 234, 249, 253)

    public function testModerateMediaBlankIdThrows(): void
    {
        $this->enablePhotoReviews();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Photo id is required');
        $this->plugin()->moderateMedia($this->scope(), '   ', 'approved');
    }

    public function testModerateMediaBadStatusThrows(): void
    {
        $this->enablePhotoReviews();
        $id = $this->seedMediaRow();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('status must be approved or rejected');
        $this->plugin()->moderateMedia($this->scope(), $id, 'bogus');
    }

    public function testModerateMediaSavedRowMissingThrows(): void
    {
        $this->enablePhotoReviews();
        $id = $this->seedMediaRow();
        $this->deleteTrigger('cov_trg_pr_upd_del', 'ext_product_review_media', 'AFTER UPDATE');
        try {
            $this->plugin()->moderateMedia($this->scope(), $id, 'approved');
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Photo could not be moderated', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_pr_upd_del');
        }
    }

    public function testModerateReviewBlankIdThrows(): void
    {
        $this->enablePhotoReviews();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Review id is required');
        $this->plugin()->moderateReview('', 'approved');
    }

    public function testModerateReviewBadStatusThrows(): void
    {
        $this->enablePhotoReviews();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('status must be approved, rejected or pending');
        $this->plugin()->moderateReview('rev-1', 'bogus');
    }

    // ------------------------------------------------------------ ensureRows insert failure (292, 296)

    public function testEnsureRowsInsertFailureIsSwallowed(): void
    {
        $this->enablePhotoReviews();
        $images = json_encode(['/storage/uploads/rev-1.jpg', '/storage/uploads/rev-2.jpg'], JSON_THROW_ON_ERROR);
        $reviews = $this->fakeReviews([], [$this->reviewRow('rev-1', 'p-rev-1', 'pending', $images)]);
        $this->abortTrigger('cov_trg_pr_ins', 'ext_product_review_media', 'BEFORE INSERT');
        try {
            $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all');
        } finally {
            $this->dropTrigger('cov_trg_pr_ins');
        }
        self::assertSame([], $items, 'Failed ensures leave no rows and throw nothing');
    }

    // ------------------------------------------------------------ reviewImages fallbacks + cap (329, 333, 338, 342, 346)

    public function testAdminQueueReviewWithoutImages(): void
    {
        $this->enablePhotoReviews();
        $reviews = $this->fakeReviews([], [$this->reviewRow('rev-1', 'p-rev-1', 'pending', null)]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all');
        self::assertSame([], $items);
    }

    public function testAdminQueueInvalidImagesJson(): void
    {
        $this->enablePhotoReviews();
        $reviews = $this->fakeReviews([], [$this->reviewRow('rev-1', 'p-rev-1', 'pending', 'not-json')]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all');
        self::assertSame([], $items);
    }

    public function testAdminQueueSkipsBlankAndLongUrls(): void
    {
        $this->enablePhotoReviews();
        $long = 'https://example.test/' . str_repeat('a', 2100);
        $images = json_encode(['', '/storage/uploads/rev-1.jpg', $long], JSON_THROW_ON_ERROR);
        $reviews = $this->fakeReviews([], [$this->reviewRow('rev-1', 'p-rev-1', 'pending', $images)]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all');
        self::assertCount(1, $items);
        self::assertSame('/storage/uploads/rev-1.jpg', $items[0]['url'] ?? null);
    }

    public function testAdminQueueCapsAtFiveImages(): void
    {
        $this->enablePhotoReviews();
        $urls = [];
        for ($i = 1; $i <= 6; $i++) {
            $urls[] = '/storage/uploads/rev-' . $i . '.jpg';
        }
        $reviews = $this->fakeReviews([], [$this->reviewRow('rev-1', 'p-rev-1', 'pending', json_encode($urls, JSON_THROW_ON_ERROR))]);
        $items = $this->plugin($reviews)->adminQueue($this->scope(), 'all');
        self::assertCount(5, $items);
        self::assertSame('/storage/uploads/rev-5.jpg', $items[4]['url'] ?? null);
    }

    // ------------------------------------------------------------ cleanNote arms (434, 445)

    public function testModerateMediaLongNoteThrows(): void
    {
        $this->enablePhotoReviews();
        $id = $this->seedMediaRow();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('moderation_note must be at most 500 characters');
        $this->plugin()->moderateMedia($this->scope(), $id, 'approved', str_repeat('n', 501));
    }

    public function testModerateMediaJavascriptNoteThrows(): void
    {
        $this->enablePhotoReviews();
        $id = $this->seedMediaRow();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('moderation_note must not contain scripts');
        $this->plugin()->moderateMedia($this->scope(), $id, 'approved', 'javascript:alert(1)');
    }

    // ------------------------------------------------------------ controller scope-400s + 409 + 422s (28, 42-45, 55-56, 72, 75-76, 94-97)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enablePhotoReviews();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $gallery = $this->call('GET', '/api/ext/siro/product-photo-reviews/public', [], []);
        self::assertSame(400, $gallery['status'], 'publicGallery without scope: ' . json_encode($gallery['json']));

        $list = $this->call('GET', '/api/ext/siro/product-photo-reviews/admin', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $list['status'], 'adminList without scope: ' . json_encode($list['json']));

        $overview = $this->call('GET', '/api/ext/siro/product-photo-reviews/admin/overview', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $overview['status'], 'adminOverview without scope: ' . json_encode($overview['json']));

        $media = $this->call('PUT', '/api/ext/siro/product-photo-reviews/admin/media/cov-id-1', ['status' => 'approved'], $noScope);
        self::assertSame(400, $media['status'], 'moderateMedia without scope: ' . json_encode($media['json']));

        $review = $this->call('PUT', '/api/ext/siro/product-photo-reviews/admin/reviews/cov-id-1', ['status' => 'approved'], $noScope);
        self::assertSame(400, $review['status'], 'moderateReview without scope: ' . json_encode($review['json']));
    }

    public function testAdminListBadStateReturns422(): void
    {
        $this->enablePhotoReviews();
        $admin = $this->token('admin');
        $result = $this->call('GET', '/api/ext/siro/product-photo-reviews/admin', [], $this->headers($admin['access']), ['state' => 'bogus']);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testModerateMediaTableFailureReturns409(): void
    {
        $this->enablePhotoReviews();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_product_review_media');
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/product-photo-reviews/admin/media/cov-id-1', ['status' => 'approved'], $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    public function testModerateReviewBlankIdReturns422(): void
    {
        $this->enablePhotoReviews();
        $admin = $this->token('admin');
        $controller = new PhotoReviewsController();
        // No route param: param('id', '') yields '', the service throws
        // InvalidArgumentException and the controller maps it to 422.
        $request = new Request('PUT', '/api/ext/siro/product-photo-reviews/admin/reviews/', [], $this->headers($admin['access']), ['status' => 'approved'], '127.0.0.1');
        $result = $this->directCall($controller, 'moderateReview', $request);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (79)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new PhotoReviewsExtension())->config();
        self::assertSame(['max_images_per_review' => 5, 'max_gallery_items' => 24], $config);
    }
}
