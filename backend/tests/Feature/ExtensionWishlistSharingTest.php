<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\WishlistSharing\Extension as WishlistSharingExtension;
use App\Extensions\Siro\WishlistSharing\WishlistSharingService;
use App\Models\Extension;
use App\Models\Product;
use App\Models\Wishlist;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Wishlist\Application\WishlistService;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Batch 3 C5 — Wishlist Sharing free package (siro/wishlist-sharing).
 * SPEC-wishlist-sharing §10.1 test list.
 */
final class ExtensionWishlistSharingTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    private ?string $packedZip = null;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        class_exists(WishlistSharingExtension::class);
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
        if ($this->packedZip !== null && is_file($this->packedZip)) {
            @unlink($this->packedZip);
        }
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(\App\Modules\Extension\Application\ExtensionRouteLoader::class))->getProperty('mounted');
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
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $query = [];
        $cleanPath = $path;
        $question = strpos($path, '?');
        if ($question !== false) {
            parse_str((string) substr($path, $question + 1), $query);
            $cleanPath = (string) substr($path, 0, $question);
        }
        $request = new Request($method, $cleanPath, $query, $headers, $body, '127.0.0.1');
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

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string, email: string, user_id: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'ws-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'ws', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        $row = $this->firstRow('SELECT id FROM users WHERE email = ?', [$email]);
        return ['access' => $tokens->access, 'role' => $role, 'email' => $email, 'user_id' => (string) (int) ($row['id'] ?? 0)];
    }

    /** @return array<string, string> */
    private function headers(string $access, ?string $idempotencyKey = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('ws-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function publicHeaders(?string $idempotencyKey = null): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('ws-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enable(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new WishlistSharingExtension())->manifest()));
        $service->enable(WishlistSharingExtension::id());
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

    private function state(string $id): ?string
    {
        $row = Extension::find($id);
        return $row === null ? null : ($row->toArray()['state'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @return array<string, mixed>|null */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    private function tableExists(string $table): bool
    {
        return $this->rows("SELECT name FROM sqlite_master WHERE type='table' AND name=?", [$table]) !== [];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): WishlistSharingService
    {
        return new WishlistSharingService();
    }

    private function seedProduct(string $productId, string $slug, string $variantId, int $priceMinor = 100000): void
    {
        if (Product::find($productId) === null) {
            Product::create([
                'id' => $productId, 'name' => 'Product ' . $slug, 'slug' => $slug,
                'type' => 'simple', 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web',
                'locale' => 'en', 'currency' => 'VND',
            ]);
        }
        (new CartRepository())->createVariant(['id' => $variantId, 'product_id' => $productId, 'sku' => 'WS-' . $variantId, 'price_minor' => $priceMinor]);
    }

    /** @return array{status: int, json: mixed} */
    private function addWishlist(string $access, string $productId, ?string $variantId = null): array
    {
        $body = ['product_id' => $productId];
        if ($variantId !== null) {
            $body['variant_id'] = $variantId;
        }
        return $this->call('POST', '/api/wishlist', $body, $this->headers($access));
    }

    /** @return array{status: int, json: mixed} */
    private function publicRead(string $token): array
    {
        return $this->call('GET', '/api/ext/siro/wishlist-sharing/shared/' . $token, [], $this->publicHeaders());
    }

    /** @return array{token: string, link: string} */
    private function enableSharing(string $access): array
    {
        $response = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'link_only'], $this->headers($access));
        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
        $link = (string) ($response['json']['data']['link'] ?? '');
        self::assertNotSame('', $link, 'Enabling sharing must return the link once');
        $query = [];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $token = (string) ($query['wishlist-share'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token, 'Token must be 64 hex chars');
        return ['token' => $token, 'link' => $link];
    }

    // ------------------------------------------------------------ manifest

    public function testManifestDeclaresWishlistSharing(): void
    {
        $manifest = (new WishlistSharingExtension())->manifest();
        self::assertSame('siro/wishlist-sharing', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame('^0.3', $manifest['requires']['commerce']);
        self::assertSame('^1.0', $manifest['requires']['core']);
        self::assertSame(['wishlist-sharing:read', 'wishlist-sharing:manage'], $manifest['capabilities']);
        self::assertSame(['wishlist-sharing:manage'], $manifest['permissions']);
        self::assertSame(
            ['migrations/20261129000031_create_ext_wishlist_sharing_settings.php', 'migrations/20261129000032_create_ext_wishlist_sharing_shares.php'],
            $manifest['migrations']
        );
        self::assertSame(['my-account', 'footer'], $manifest['slots']['storefront']);
        self::assertSame('Growth', $manifest['slots']['admin']['section']);
        self::assertSame('admin/overview', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/shares', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('siro-wishlist-sharing', $manifest['license']['sku']);
        self::assertFalse($manifest['license']['required']);
    }

    public function testWishlistServiceResolvesFromContainer(): void
    {
        // Build-start verification §10.3.1: the extension reads wishlists
        // through the container-resolved core service, never raw SQL.
        $resolved = Container::getInstance()->make(WishlistService::class);
        self::assertInstanceOf(WishlistService::class, $resolved);
    }

    // --------------------------------------------------------- token + visibility

    public function testFreshOwnerHasNoShareRowAndRandomToken404s(): void
    {
        $this->enable();
        $owner = $this->token();
        $mine = $this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $this->headers($owner['access']));
        self::assertSame(200, $mine['status'], (string) json_encode($mine['json']));
        self::assertNull($mine['json']['data']['share']);
        self::assertNull($mine['json']['data']['link']);
        self::assertTrue($mine['json']['data']['settings']['enabled']);

        $read = $this->publicRead(bin2hex(random_bytes(32)));
        self::assertSame(404, $read['status']);
        self::assertSame('not_found', $read['json']['message'] ?? null);
    }

    public function testEnableSharingMintsTokenStoredAsHashAndReturnsLinkOnce(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $token = $enabled['token'];

        $row = $this->firstRow('SELECT * FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]);
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $token), $row['token_hash']);
        self::assertNotSame($token, $row['token_hash']);
        self::assertSame('link_only', $row['visibility']);

        // A later owner read never re-issues the raw token.
        $mine = $this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $this->headers($owner['access']));
        self::assertSame(200, $mine['status']);
        self::assertNull($mine['json']['data']['link']);
        self::assertTrue($mine['json']['data']['share']['has_token']);
        // And the token never appears in the response body.
        self::assertStringNotContainsString($token, (string) json_encode($mine['json']));
    }

    public function testPublicReadResolvesMixedIdAndSlugRowsToSlugs(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-id-1', 'linen-overshirt', 'var-id-1');
        $this->seedProduct('prod-id-2', 'stoneware-mug', 'var-id-2');
        // Signed-in toggle posts the 26-char id; migration posts the slug.
        $added = $this->addWishlist($owner['access'], 'prod-id-1', 'var-id-1');
        self::assertSame(200, $added['status'], (string) json_encode($added['json']));
        Wishlist::create(['id' => 'wl-slug-1', 'customer_id' => $owner['user_id'], 'product_id' => 'stoneware-mug', 'variant_id' => 'var-id-2', 'created_at' => date('Y-m-d H:i:s')]);

        $enabled = $this->enableSharing($owner['access']);
        $read = $this->publicRead($enabled['token']);
        self::assertSame(200, $read['status'], (string) json_encode($read['json']));
        $body = (string) json_encode($read['json']);
        // No owner identity anywhere in the public payload: no customer_id
        // key, no owner email. (The numeric user id itself is not asserted
        // as a substring — a one-digit id occurs in timestamps/counts.)
        self::assertStringNotContainsString($owner['email'], $body);
        self::assertStringNotContainsString('customer_id', $body);
        $items = $read['json']['data']['items'] ?? [];
        self::assertCount(2, $items);
        $slugs = array_column($items, 'slug');
        self::assertContains('linen-overshirt', $slugs);
        self::assertContains('stoneware-mug', $slugs);
        $bySlug = [];
        foreach ($items as $item) {
            $bySlug[$item['slug']] = $item;
        }
        self::assertSame('var-id-1', $bySlug['linen-overshirt']['variant_id']);
        self::assertSame('var-id-2', $bySlug['stoneware-mug']['variant_id']);
    }

    public function testDeletedProductRendersAsUnresolvableRow(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-gone-1', 'gone-product', 'var-gone-1');
        $this->addWishlist($owner['access'], 'prod-gone-1', 'var-gone-1');
        Product::find('prod-gone-1')?->delete();
        $enabled = $this->enableSharing($owner['access']);
        $read = $this->publicRead($enabled['token']);
        self::assertSame(200, $read['status']);
        $items = $read['json']['data']['items'] ?? [];
        self::assertCount(1, $items);
        self::assertSame('prod-gone-1', $items[0]['product_id']);
        self::assertNull($items[0]['slug']);
    }

    public function testNoOracleIdentical404s(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-oracle-1', 'oracle-product', 'var-oracle-1');
        $this->addWishlist($owner['access'], 'prod-oracle-1', 'var-oracle-1');
        $enabled = $this->enableSharing($owner['access']);
        $token = $enabled['token'];

        $unknown = $this->publicRead(bin2hex(random_bytes(32)));
        self::assertSame(404, $unknown['status']);

        // Private visibility.
        $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'private'], $this->headers($owner['access']));
        $private = $this->publicRead($token);
        self::assertSame(404, $private['status']);

        // Expired token.
        $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'link_only', 'expiry_days' => 7], $this->headers($owner['access']));
        $row = $this->firstRow('SELECT id FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]);
        $stmt = Database::connection()->prepare('UPDATE ext_wishlist_sharing_shares SET expires_at = ? WHERE id = ?');
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $stmt->execute(['2000-01-01 00:00:00', $row['id']]);
        $stmt->closeCursor();
        $expired = $this->publicRead($token);
        self::assertSame(404, $expired['status']);

        // Revoked token.
        $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/revoke', [], $this->headers($owner['access']));
        $revoked = $this->publicRead($token);
        self::assertSame(404, $revoked['status']);

        // The 404 bodies are identical modulo the response timestamp:
        // same status, same message, no "revoked" vs "never existed" hint.
        foreach ([$unknown, $private, $expired, $revoked] as $response) {
            self::assertSame(404, $response['status']);
            self::assertFalse($response['json']['success'] ?? true);
            self::assertSame('not_found', $response['json']['message'] ?? null);
        }
        $normalize = static function (array $json): array {
            $json['meta']['timestamp'] = 'x';
            return $json;
        };
        self::assertSame($normalize($unknown['json']), $normalize($private['json']));
        self::assertSame($normalize($unknown['json']), $normalize($expired['json']));
        self::assertSame($normalize($unknown['json']), $normalize($revoked['json']));
    }

    public function testRevokeKillsLinkImmediately(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        self::assertSame(200, $this->publicRead($enabled['token'])['status']);
        $revoke = $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/revoke', [], $this->headers($owner['access']));
        self::assertSame(200, $revoke['status']);
        self::assertSame('private', $revoke['json']['data']['share']['visibility']);
        self::assertFalse($revoke['json']['data']['share']['has_token']);
        self::assertSame(404, $this->publicRead($enabled['token'])['status']);
        // Revoke is idempotent.
        $again = $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/revoke', [], $this->headers($owner['access']));
        self::assertSame(200, $again['status']);
    }

    public function testRegenerateKillsOldLinkIssuesNew(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $old = $enabled['token'];
        $regen = $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/regenerate', [], $this->headers($owner['access']));
        self::assertSame(200, $regen['status']);
        $link = (string) ($regen['json']['data']['link'] ?? '');
        self::assertNotSame('', $link);
        $query = [];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $new = (string) ($query['wishlist-share'] ?? '');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $new);
        self::assertNotSame($old, $new);
        self::assertSame(404, $this->publicRead($old)['status']);
        self::assertSame(200, $this->publicRead($new)['status']);
    }

    public function testTogglePrivateThenBackRestoresSameLink(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $token = $enabled['token'];
        $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'private'], $this->headers($owner['access']));
        self::assertSame(404, $this->publicRead($token)['status']);
        $back = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'link_only'], $this->headers($owner['access']));
        self::assertSame(200, $back['status']);
        // Re-enabling reuses the hash: no new link is issued.
        self::assertNull($back['json']['data']['link']);
        self::assertSame(200, $this->publicRead($token)['status']);
    }

    public function testExpiryFutureResolvesPast404s(): void
    {
        $this->enable();
        $owner = $this->token();
        $response = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'link_only', 'expiry_days' => 30], $this->headers($owner['access']));
        self::assertSame(200, $response['status']);
        $link = (string) ($response['json']['data']['link'] ?? '');
        $query = [];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $token = (string) ($query['wishlist-share'] ?? '');
        self::assertSame(200, $this->publicRead($token)['status']);
        self::assertNotNull($response['json']['data']['share']['expires_at']);

        $bad = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['expiry_days' => 5], $this->headers($owner['access']));
        self::assertSame(422, $bad['status']);
    }

    public function testMessageSavedShownAndOverLongRejected(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-msg-1', 'msg-product', 'var-msg-1');
        $this->addWishlist($owner['access'], 'prod-msg-1', 'var-msg-1');
        $message = 'Birthday list — please don\'t buy duplicates <script>alert(1)</script>';
        $saved = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'link_only', 'message' => $message], $this->headers($owner['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        $link = (string) ($saved['json']['data']['link'] ?? '');
        $query = [];
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $read = $this->publicRead((string) ($query['wishlist-share'] ?? ''));
        self::assertSame(200, $read['status']);
        // Stored as plain text (render escaping is the storefront's job —
        // React escapes text content by default; see the storefront test).
        self::assertSame($message, $read['json']['data']['message']);

        $long = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['message' => str_repeat('x', 281)], $this->headers($owner['access']));
        self::assertSame(422, $long['status']);
    }

    public function testEmptySharedListIs200Not404(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $read = $this->publicRead($enabled['token']);
        self::assertSame(200, $read['status']);
        self::assertSame([], $read['json']['data']['items']);
    }

    public function testGuestOwnerEndpointsAre401(): void
    {
        $this->enable();
        $anon = $this->publicHeaders();
        self::assertSame(401, $this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $anon)['status']);
        self::assertSame(401, $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'link_only'], $anon)['status']);
        self::assertSame(401, $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/regenerate', [], $anon)['status']);
        self::assertSame(401, $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/revoke', [], $anon)['status']);
    }

    public function testOwnerIsolation(): void
    {
        $this->enable();
        $ownerA = $this->token();
        $ownerB = $this->token();
        $enabledA = $this->enableSharing($ownerA['access']);
        $mineB = $this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $this->headers($ownerB['access']));
        self::assertSame(200, $mineB['status']);
        self::assertNull($mineB['json']['data']['share']);
        // B revoking affects only B (no-op); A's link still resolves.
        $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/revoke', [], $this->headers($ownerB['access']));
        self::assertSame(200, $this->publicRead($enabledA['token'])['status']);
        // B cannot regenerate A's link either: B's regenerate mints B's own.
        $regenB = $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/regenerate', [], $this->headers($ownerB['access']));
        self::assertSame(200, $regenB['status']);
        self::assertSame(200, $this->publicRead($enabledA['token'])['status']);
    }

    // ------------------------------------------------------------- counters

    public function testViewsCounterIncrementsPerRead(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $this->publicRead($enabled['token']);
        $this->publicRead($enabled['token']);
        $read = $this->publicRead($enabled['token']);
        self::assertSame(200, $read['status']);
        self::assertSame(3, $read['json']['data']['views_count']);
        $row = $this->firstRow('SELECT views_count, last_viewed_at FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]);
        self::assertSame(3, (int) ($row['views_count'] ?? 0));
        self::assertNotSame('', (string) ($row['last_viewed_at'] ?? ''));
    }

    public function testLiveListReflectsOwnerEdits(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-live-1', 'live-one', 'var-live-1');
        $this->seedProduct('prod-live-2', 'live-two', 'var-live-2');
        $this->addWishlist($owner['access'], 'prod-live-1', 'var-live-1');
        $enabled = $this->enableSharing($owner['access']);
        $first = $this->publicRead($enabled['token']);
        self::assertCount(1, $first['json']['data']['items']);
        $this->addWishlist($owner['access'], 'prod-live-2', 'var-live-2');
        $second = $this->publicRead($enabled['token']);
        self::assertCount(2, $second['json']['data']['items']);
        $this->call('DELETE', '/api/wishlist/prod-live-1', [], $this->headers($owner['access']));
        $third = $this->publicRead($enabled['token']);
        self::assertCount(1, $third['json']['data']['items']);
        self::assertSame('live-two', $third['json']['data']['items'][0]['slug']);
    }

    public function testBeaconIncrementsCountersAndRejectsOverClaim(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-bcn-1', 'beacon-one', 'var-bcn-1');
        $this->seedProduct('prod-bcn-2', 'beacon-two', 'var-bcn-2');
        $this->seedProduct('prod-bcn-3', 'beacon-three', 'var-bcn-3');
        $this->addWishlist($owner['access'], 'prod-bcn-1', 'var-bcn-1');
        $this->addWishlist($owner['access'], 'prod-bcn-2', 'var-bcn-2');
        $this->addWishlist($owner['access'], 'prod-bcn-3', 'var-bcn-3');
        $enabled = $this->enableSharing($owner['access']);
        $token = $enabled['token'];

        $ok = $this->call('POST', '/api/ext/siro/wishlist-sharing/shared/' . $token . '/converted', ['added' => 2, 'skipped' => 1], $this->publicHeaders());
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        $row = $this->firstRow('SELECT added_count, added_lines FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]);
        self::assertSame(1, (int) ($row['added_count'] ?? 0));
        self::assertSame(2, (int) ($row['added_lines'] ?? 0));

        $over = $this->call('POST', '/api/ext/siro/wishlist-sharing/shared/' . $token . '/converted', ['added' => 4, 'skipped' => 0], $this->publicHeaders());
        self::assertSame(422, $over['status']);
        $row = $this->firstRow('SELECT added_count, added_lines FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]);
        self::assertSame(1, (int) ($row['added_count'] ?? 0));
        self::assertSame(2, (int) ($row['added_lines'] ?? 0));

        $unknown = $this->call('POST', '/api/ext/siro/wishlist-sharing/shared/' . bin2hex(random_bytes(32)) . '/converted', ['added' => 1, 'skipped' => 0], $this->publicHeaders());
        self::assertSame(404, $unknown['status']);
    }

    // ---------------------------------------------------------------- admin

    public function testAdminOverviewReconcilesRowForRow(): void
    {
        $this->enable();
        $ownerA = $this->token();
        $ownerB = $this->token();
        $this->enableSharing($ownerA['access']);
        $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'private'], $this->headers($ownerB['access']));
        $admin = $this->token('admin');
        $overview = $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overview['status'], (string) json_encode($overview['json']));
        $stats = [];
        foreach ($overview['json']['data']['stats'] ?? [] as $stat) {
            $stats[$stat['label']] = $stat['value'];
        }
        self::assertSame('1', $stats['Active shares']);
        self::assertSame('1', $stats['Private shares']);
        self::assertSame('0', $stats['Revoked (last 30 days)']);
    }

    public function testAdminSharesTableShowsOwnerAndStatus(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $this->publicRead($enabled['token']);
        $admin = $this->token('admin');
        $shares = $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/shares', [], $this->headers($admin['access']));
        self::assertSame(200, $shares['status'], (string) json_encode($shares['json']));
        $rows = $shares['json']['data']['table']['rows'] ?? [];
        self::assertCount(1, $rows);
        self::assertStringContainsString($owner['email'], (string) ($rows[0]['owner'] ?? ''));
        self::assertSame('active', $rows[0]['status']);
        self::assertSame('1', $rows[0]['views']);
        self::assertStringNotContainsString($enabled['token'], (string) json_encode($shares['json']));
    }

    public function testAdminRevokeKillsLinkKeepsWishlist(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-adm-1', 'admin-one', 'var-adm-1');
        $this->addWishlist($owner['access'], 'prod-adm-1', 'var-adm-1');
        $enabled = $this->enableSharing($owner['access']);
        $shareId = (string) ($this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $this->headers($owner['access']))['json']['data']['share']['id'] ?? '');
        $admin = $this->token('admin');
        $revoke = $this->call('POST', '/api/ext/siro/wishlist-sharing/admin/shares/' . $shareId . '/revoke', [], $this->headers($admin['access']));
        self::assertSame(200, $revoke['status'], (string) json_encode($revoke['json']));
        self::assertSame(404, $this->publicRead($enabled['token'])['status']);
        // The owner's wishlist rows are untouched.
        self::assertCount(1, $this->rows('SELECT * FROM wishlists WHERE customer_id = ?', [$owner['user_id']]));
        // Admin revoke is idempotent.
        $again = $this->call('POST', '/api/ext/siro/wishlist-sharing/admin/shares/' . $shareId . '/revoke', [], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        $missing = $this->call('POST', '/api/ext/siro/wishlist-sharing/admin/shares/no-such-id/revoke', [], $this->headers($admin['access']));
        self::assertSame(404, $missing['status']);
    }

    public function testAdminEndpointsRequireManageCap(): void
    {
        $this->enable();
        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/overview', [], $this->headers($viewer['access']))['status']);
        self::assertSame(403, $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/shares', [], $this->headers($viewer['access']))['status']);
        self::assertSame(401, $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/overview', [], $this->publicHeaders())['status']);
    }

    public function testSettingsKillSwitchDisablesPublicRead(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        self::assertSame(200, $this->publicRead($enabled['token'])['status']);
        $admin = $this->token('admin');
        $off = $this->call('PUT', '/api/ext/siro/wishlist-sharing/admin/settings', ['enabled' => false, 'message_max_length' => 280], $this->headers($admin['access']));
        self::assertSame(200, $off['status'], (string) json_encode($off['json']));
        self::assertSame(404, $this->publicRead($enabled['token'])['status']);
        $mine = $this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $this->headers($owner['access']));
        self::assertFalse($mine['json']['data']['settings']['enabled']);
        $on = $this->call('PUT', '/api/ext/siro/wishlist-sharing/admin/settings', ['enabled' => true, 'message_max_length' => 280], $this->headers($admin['access']));
        self::assertSame(200, $on['status']);
        self::assertSame(200, $this->publicRead($enabled['token'])['status']);

        $bad = $this->call('PUT', '/api/ext/siro/wishlist-sharing/admin/settings', ['enabled' => true, 'message_max_length' => 501], $this->headers($admin['access']));
        self::assertSame(422, $bad['status']);
    }

    public function testTwoPrivateRowsCoexistWithNullTokenHash(): void
    {
        // Unique-NULL semantics (§10.3.4): the unique (store, channel,
        // token_hash) index must not forbid several NULL hashes.
        $this->enable();
        $ownerA = $this->token();
        $ownerB = $this->token();
        $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'private'], $this->headers($ownerA['access']));
        $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'private'], $this->headers($ownerB['access']));
        $rows = $this->rows('SELECT * FROM ext_wishlist_sharing_shares WHERE token_hash IS NULL');
        self::assertCount(2, $rows);
    }

    // ------------------------------------------------------- no mail + pack

    public function testPluginSendsNoMail(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/WishlistSharing';
        $hits = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            foreach (['Mailer::send', 'MailTemplateRegistry::send', 'Mail::'] as $needle) {
                if (str_contains($contents, $needle)) {
                    $hits[] = $file->getPathname() . ':' . $needle;
                }
            }
        }
        self::assertSame([], $hits, 'Wishlist Sharing must never send mail (SPEC §7)');
    }

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/WishlistSharing';
        $installer = new ExtensionPackageInstaller($this->basePath());
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-wishlist-sharing-' . bin2hex(random_bytes(4)) . '.zip';
        $packed = $installer->pack($dir, $out);
        self::assertTrue($packed['ok'] ?? false, (string) json_encode($packed));
        $this->packedZip = is_string($packed['path'] ?? null) ? (string) $packed['path'] : null;
        self::assertNotNull($this->packedZip);
        $report = $installer->verify($this->packedZip);
        self::assertTrue($report['ok'] === true, implode('; ', $report['errors'] ?? []));
        $qit = (new ExtensionQualityGate($this->basePath()))->run($this->packedZip);
        self::assertTrue($qit['ok'], (string) json_encode($qit));
        $checks = array_column($qit['checks'], 'ok', 'name');
        foreach (['package', 'signature', 'store-scope', 'route-auth', 'secret-scan', 'php-lint'] as $name) {
            self::assertTrue($checks[$name] ?? false, $name . ' check must pass');
        }
    }

    // ------------------------------------------------------------ lifecycle

    public function testInstallEnableDisableUninstallKeepDataReinstallReusesLink(): void
    {
        $this->enable();
        self::assertSame('enabled', $this->state('siro/wishlist-sharing'));
        self::assertTrue($this->tableExists('ext_wishlist_sharing_settings'));
        self::assertTrue($this->tableExists('ext_wishlist_sharing_shares'));

        $owner = $this->token();
        $this->seedProduct('prod-lc-1', 'lifecycle-one', 'var-lc-1');
        $this->addWishlist($owner['access'], 'prod-lc-1', 'var-lc-1');
        $enabled = $this->enableSharing($owner['access']);
        self::assertSame(200, $this->publicRead($enabled['token'])['status']);

        $service = $this->service();
        $service->disable('siro/wishlist-sharing');
        self::assertSame('disabled', $this->state('siro/wishlist-sharing'));
        self::assertTrue($this->tableExists('ext_wishlist_sharing_shares'));
        self::assertCount(1, $this->rows('SELECT * FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]));

        $service->uninstall('siro/wishlist-sharing', false);
        self::assertSame('disabled', $this->state('siro/wishlist-sharing'));
        self::assertCount(1, $this->rows('SELECT * FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']]));

        $service->install(ExtensionManifest::fromArray((new WishlistSharingExtension())->manifest()));
        $service->enable('siro/wishlist-sharing');
        self::assertSame('enabled', $this->state('siro/wishlist-sharing'));
        // Reinstall reuses the share rows: the same link resolves again.
        $this->remountRoutes();
        self::assertSame(200, $this->publicRead($enabled['token'])['status']);
    }

    public function testUninstallRemoveDataDropsTablesKeepsCoreIntact(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-lc-2', 'lifecycle-two', 'var-lc-2');
        $this->addWishlist($owner['access'], 'prod-lc-2', 'var-lc-2');
        $this->enableSharing($owner['access']);

        $service = $this->service();
        $service->uninstall('siro/wishlist-sharing', true);
        self::assertNull($this->state('siro/wishlist-sharing'));
        self::assertFalse($this->tableExists('ext_wishlist_sharing_settings'));
        self::assertFalse($this->tableExists('ext_wishlist_sharing_shares'));
        self::assertTrue($this->tableExists('wishlists'));
        self::assertCount(1, $this->rows('SELECT * FROM wishlists WHERE customer_id = ?', [$owner['user_id']]));
    }
}
