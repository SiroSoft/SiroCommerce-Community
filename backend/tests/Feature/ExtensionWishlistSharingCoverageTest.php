<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\WishlistSharing\Extension as WishlistSharingExtension;
use App\Extensions\Siro\WishlistSharing\WishlistSharingController;
use App\Extensions\Siro\WishlistSharing\WishlistSharingService;
use App\Models\Extension;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Wishlist\Application\WishlistService;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Wishlist Sharing (siro/wishlist-sharing).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionWishlistSharingTest: saveSettings/updateMine/regenerate
 * failure branches, recordConverted gates, resolver guards, value
 * coercions, controller 401/scope-400 branches, and Extension::config().
 * Harness copied from ExtensionWishlistSharingTest (same Router +
 * routes/api.php + helpers). Owner identity is the numeric auth user id.
 */
final class ExtensionWishlistSharingCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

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
        Container::setInstance(new Container());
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
        $email = 'ws-cov-' . bin2hex(random_bytes(4)) . '@test.local';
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
            'Idempotency-Key' => $idempotencyKey ?? ('ws-cov-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => $idempotencyKey ?? ('ws-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'ws-cov-noscope-' . bin2hex(random_bytes(6)),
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

    /**
     * Seed one share row directly (bypasses updateMine) so states no
     * public flow can produce can be staged — e.g. a private row that
     * still holds a token hash, or a non-numeric owner id.
     * @param array<string, mixed> $overrides
     * @return array<string, mixed> The seeded row.
     */
    private function seedShare(array $overrides = []): array
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'customer_id' => 'cov-owner',
            'visibility' => 'private', 'token_hash' => null,
            'message' => null, 'expires_at' => null,
            'views_count' => 0, 'added_count' => 0, 'added_lines' => 0,
            'revoked_at' => null, 'last_viewed_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_wishlist_sharing_shares')->insert($row);
        return $row;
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

    /**
     * Call one controller method directly (bypasses routing) so the 401
     * branches can be staged: the router's auth middleware would reject
     * an unauthenticated request before the controller ever sees it.
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $user
     * @param array<string, string> $params
     * @return array{status: int, json: mixed}
     */
    private function callController(string $method, array $body = [], ?array $user = null, array $params = [], array $headers = []): array
    {
        $request = new Request('GET', '/api/ext/siro/wishlist-sharing/mine', [], $headers, $body, '127.0.0.1');
        if ($user !== null) $request->setUser($user);
        if ($params !== []) $request->setParams($params);
        $response = (new WishlistSharingController())->{$method}($request);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    // ------------------------------------------------------------ saveSettings (116, 131-136, 141)

    public function testSaveSettingsUpdateSavedRowMissingThrows(): void
    {
        $this->enable();
        $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'message_max_length' => 280]);
        $this->deleteTrigger('cov_trg_ws_settings_upd', 'ext_wishlist_sharing_settings', 'AFTER UPDATE');
        try {
            $this->plugin()->saveSettings($this->scope(), ['enabled' => false, 'message_max_length' => 280]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ws_settings_upd');
        }
    }

    public function testSaveSettingsInsertFailureThrows(): void
    {
        $this->enable();
        Database::connection()->prepare('DELETE FROM ext_wishlist_sharing_settings')->execute();
        $this->abortTrigger('cov_trg_ws_settings_ins', 'ext_wishlist_sharing_settings', 'BEFORE INSERT');
        try {
            $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'message_max_length' => 280]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ws_settings_ins');
        }
    }

    public function testSaveSettingsInsertSavedRowMissingThrows(): void
    {
        $this->enable();
        Database::connection()->prepare('DELETE FROM ext_wishlist_sharing_settings')->execute();
        $this->deleteTrigger('cov_trg_ws_settings_ins2', 'ext_wishlist_sharing_settings', 'AFTER INSERT');
        try {
            $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'message_max_length' => 280]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ws_settings_ins2');
        }
    }

    // ------------------------------------------------------------ updateMine validation (192, 201, 205, 220)

    public function testUpdateMineRejectsBadVisibility(): void
    {
        $this->enable();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('visibility must be private or link_only');
        $this->plugin()->updateMine($this->scope(), '1', ['visibility' => 'bogus']);
    }

    public function testUpdateMineRejectsNonStringMessage(): void
    {
        $this->enable();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('message must be a string');
        $this->plugin()->updateMine($this->scope(), '1', ['message' => 123]);
    }

    public function testUpdateMineRejectsMessageWhenDisabled(): void
    {
        $this->enable();
        $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'message_max_length' => 0]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('messages are disabled by the store');
        $this->plugin()->updateMine($this->scope(), '1', ['message' => 'hello']);
    }

    public function testUpdateMineNullExpiryClearsExpiry(): void
    {
        $this->enable();
        $owner = $this->token();
        $first = $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'link_only', 'expiry_days' => 30]);
        self::assertNotNull($first['share']['expires_at'] ?? null);
        $second = $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['expiry_days' => null]);
        self::assertNull($second['share']['expires_at'] ?? null);
    }

    // ------------------------------------------------------------ updateMine branches (262, 274-275, 284-293, 297-298, 318)

    public function testUpdateMineCreateSavedRowMissingThrows(): void
    {
        $this->enable();
        $this->deleteTrigger('cov_trg_ws_share_ins', 'ext_wishlist_sharing_shares', 'AFTER INSERT');
        try {
            $this->plugin()->updateMine($this->scope(), '1', ['visibility' => 'private']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ws_share_ins');
        }
    }

    public function testUpdateMineMessageUpdate(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'private']);
        $updated = $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['message' => 'My birthday list']);
        self::assertSame('My birthday list', $updated['share']['message'] ?? null);
        self::assertSame('private', $updated['share']['visibility'] ?? null);
    }

    public function testUpdateMinePrivateToLinkOnlyMintsToken(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'private']);
        $updated = $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'link_only']);
        self::assertNotNull($updated['link']);
        self::assertStringContainsString('wishlist-share=', (string) $updated['link']);
        self::assertTrue($updated['share']['has_token'] ?? false);
        self::assertSame('link_only', $updated['share']['visibility'] ?? null);
    }

    public function testUpdateMineReenablesRevokedLinkWithHash(): void
    {
        $this->enable();
        // A row holding BOTH a token hash and a revoked mark cannot be
        // produced by the public flows (revoke clears the hash), so it is
        // seeded directly: re-enabling must clear the revoke mark and keep
        // the same hash — no fresh token is minted, so link stays null.
        $token = 'cov-revive-token-' . bin2hex(random_bytes(8));
        $hash = hash('sha256', $token);
        $row = $this->seedShare([
            'customer_id' => '7',
            'visibility' => 'private',
            'token_hash' => $hash,
            'revoked_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        $updated = $this->plugin()->updateMine($this->scope(), '7', ['visibility' => 'link_only']);
        self::assertNull($updated['link']);
        self::assertSame('link_only', $updated['share']['visibility'] ?? null);
        $db = $this->firstRow('SELECT * FROM ext_wishlist_sharing_shares WHERE id = ?', [$row['id']]);
        self::assertNotNull($db);
        self::assertNull($db['revoked_at'] ?? null);
        self::assertSame($hash, $db['token_hash'] ?? null, 'Same hash kept — the old link works again');
    }

    public function testUpdateMineSavedRowMissingThrows(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'private']);
        $this->deleteTrigger('cov_trg_ws_share_upd', 'ext_wishlist_sharing_shares', 'AFTER UPDATE');
        try {
            $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['message' => 'x']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ws_share_upd');
        }
    }

    // ------------------------------------------------------------ regenerate (367)

    public function testRegenerateSavedRowMissingThrows(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'link_only']);
        $this->deleteTrigger('cov_trg_ws_share_regen', 'ext_wishlist_sharing_shares', 'AFTER UPDATE');
        try {
            $this->plugin()->regenerate($this->scope(), $owner['user_id']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be regenerated', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ws_share_regen');
        }
    }

    // ------------------------------------------------------------ recordConverted (453, 460, 463, 467)

    public function testRecordConvertedRejectsNegative(): void
    {
        $this->enable();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be non-negative integers');
        $this->plugin()->recordConverted($this->scope(), 'cov-token', -1, 0);
    }

    public function testRecordConvertedDisabledReturnsNull(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        $this->plugin()->saveSettings($this->scope(), ['enabled' => false, 'message_max_length' => 280]);
        self::assertNull($this->plugin()->recordConverted($this->scope(), $enabled['token'], 0, 0));
    }

    public function testRecordConvertedPrivateReturnsNull(): void
    {
        $this->enable();
        // Private row that still holds a token hash (seeded directly — the
        // public flows clear the hash on revoke/private-toggle-off).
        $token = 'cov-private-token-' . bin2hex(random_bytes(8));
        $this->seedShare([
            'customer_id' => '8',
            'visibility' => 'private',
            'token_hash' => hash('sha256', $token),
        ]);
        self::assertNull($this->plugin()->recordConverted($this->scope(), $token, 0, 0));
    }

    public function testRecordConvertedExpiredReturnsNull(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        Database::table('ext_wishlist_sharing_shares')
            ->where('customer_id', $owner['user_id'])
            ->update(['expires_at' => date('Y-m-d H:i:s', time() - 3600)]);
        self::assertNull($this->plugin()->recordConverted($this->scope(), $enabled['token'], 0, 0));
    }

    // ------------------------------------------------------------ resolveShared (613, 659, 697, 717)

    public function testResolveSharedEmptyTokenReturnsNull(): void
    {
        $this->enable();
        self::assertNull($this->plugin()->resolveShared($this->scope(), ''));
        self::assertNull($this->plugin()->resolveShared($this->scope(), str_repeat('a', 129)));
    }

    public function testResolveSharedWishlistServiceUnavailableThrows(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        Container::getInstance()->instance(WishlistService::class, new \stdClass());
        try {
            $this->plugin()->resolveShared($this->scope(), $enabled['token']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Wishlist service is unavailable', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    public function testDefaultExpiryAppliesWhenEnabling(): void
    {
        $this->enable();
        $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'default_expiry_days' => 30, 'message_max_length' => 280]);
        $owner = $this->token();
        $result = $this->plugin()->updateMine($this->scope(), $owner['user_id'], ['visibility' => 'link_only']);
        $expiresAt = strtotime((string) ($result['share']['expires_at'] ?? ''));
        self::assertNotFalse($expiresAt);
        self::assertGreaterThan(time() + 29 * 86400, $expiresAt);
        self::assertLessThanOrEqual(time() + 30 * 86400 + 60, $expiresAt);
    }

    public function testResolveSharedSkipsBlankProductRows(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->seedProduct('prod-cov-blank-1', 'cov-blank-one', 'var-cov-blank-1');
        $added = $this->addWishlist($owner['access'], 'prod-cov-blank-1', 'var-cov-blank-1');
        self::assertSame(200, $added['status'], (string) json_encode($added['json']));
        // A wishlist row with an empty product_id cannot come from the API;
        // it is seeded directly so the resolveItems skip branch is hit.
        Database::table('wishlists')->insert([
            'id' => Ids::new(), 'customer_id' => $owner['user_id'], 'product_id' => '',
            'variant_id' => null, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $enabled = $this->enableSharing($owner['access']);
        $resolved = $this->plugin()->resolveShared($this->scope(), $enabled['token']);
        self::assertNotNull($resolved);
        self::assertCount(1, $resolved['items'] ?? []);
        self::assertSame('prod-cov-blank-1', $resolved['items'][0]['product_id'] ?? null);
    }

    // ------------------------------------------------------------ admin (587, 730, 750)

    public function testAdminRevokeSavedRowMissingReturnsNull(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->enableSharing($owner['access']);
        $shareId = (string) ($this->firstRow('SELECT id FROM ext_wishlist_sharing_shares WHERE customer_id = ?', [$owner['user_id']])['id'] ?? '');
        self::assertNotSame('', $shareId);
        $this->deleteTrigger('cov_trg_ws_share_admrev', 'ext_wishlist_sharing_shares', 'AFTER UPDATE');
        try {
            self::assertNull($this->plugin()->adminRevoke($this->scope(), $shareId));
        } finally {
            $this->dropTrigger('cov_trg_ws_share_admrev');
        }
    }

    public function testSharesTableMarksExpired(): void
    {
        $this->enable();
        $owner = $this->token();
        $this->enableSharing($owner['access']);
        Database::table('ext_wishlist_sharing_shares')
            ->where('customer_id', $owner['user_id'])
            ->update(['expires_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $table = $this->plugin()->sharesTable($this->scope());
        $rows = $table['table']['rows'] ?? [];
        self::assertCount(1, $rows);
        self::assertSame('expired', $rows[0]['status'] ?? null);
    }

    public function testSharesTableNonNumericOwnerFallsBack(): void
    {
        $this->enable();
        $this->seedShare(['customer_id' => 'cov-cust']);
        $table = $this->plugin()->sharesTable($this->scope());
        $rows = $table['table']['rows'] ?? [];
        self::assertCount(1, $rows);
        self::assertSame('customer #cov-cust', $rows[0]['owner'] ?? null);
    }

    // ------------------------------------------------------------ normalizeSettings + coercions (818, 822-826, 874-883, 892, 895)

    public function testSaveSettingsRejectsNonBooleanEnabled(): void
    {
        $this->enable();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('enabled must be a boolean');
        $this->plugin()->saveSettings($this->scope(), ['enabled' => 'maybe', 'message_max_length' => 280]);
    }

    public function testSaveSettingsRejectsBadDefaultExpiry(): void
    {
        $this->enable();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('default_expiry_days must be null, 7, 30 or 90');
        $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'default_expiry_days' => 5, 'message_max_length' => 280]);
    }

    public function testSaveSettingsAcceptsDefaultExpiry(): void
    {
        $this->enable();
        $saved = $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'default_expiry_days' => 30, 'message_max_length' => 280]);
        self::assertSame(30, $saved['default_expiry_days'] ?? null);
    }

    public function testSaveSettingsStringBooleans(): void
    {
        $this->enable();
        $on = $this->plugin()->saveSettings($this->scope(), ['enabled' => 'true', 'message_max_length' => 280]);
        self::assertTrue($on['enabled'] ?? false);
        $off = $this->plugin()->saveSettings($this->scope(), ['enabled' => 'false', 'message_max_length' => 280]);
        self::assertFalse($off['enabled'] ?? true);
    }

    public function testSaveSettingsFloatAndStringLengths(): void
    {
        $this->enable();
        $fromFloat = $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'message_max_length' => 280.0]);
        self::assertSame(280, $fromFloat['message_max_length'] ?? null);
        $fromString = $this->plugin()->saveSettings($this->scope(), ['enabled' => true, 'message_max_length' => '200']);
        self::assertSame(200, $fromString['message_max_length'] ?? null);
    }

    // ------------------------------------------------------------ controller: 401s (36, 54, 82, 101, 245)

    public function testOwnerEndpointsReturn401WithoutUser(): void
    {
        $this->enable();
        // Direct controller calls: the router's auth middleware would
        // reject an unauthenticated request before the controller sees it.
        self::assertSame(401, $this->callController('mine')['status']);
        self::assertSame(401, $this->callController('updateMine', ['visibility' => 'private'])['status']);
        self::assertSame(401, $this->callController('regenerate')['status']);
        self::assertSame(401, $this->callController('revoke')['status']);
    }

    // ------------------------------------------------------------ controller: scope 400s (40-41, 58-59, 86-87, 105-106, 122-123, 137-138, 168-169, 178-179, 192-193, 205-207, 216-217)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enable();
        $owner = $this->token();
        $admin = $this->token('admin');
        $token = bin2hex(random_bytes(32));

        $mine = $this->call('GET', '/api/ext/siro/wishlist-sharing/mine', [], $this->noScopeHeaders($owner['access']));
        self::assertSame(400, $mine['status'], (string) json_encode($mine['json']));

        $update = $this->call('PUT', '/api/ext/siro/wishlist-sharing/mine', ['visibility' => 'private'], $this->noScopeHeaders($owner['access']));
        self::assertSame(400, $update['status'], (string) json_encode($update['json']));

        $regen = $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/regenerate', [], $this->noScopeHeaders($owner['access']));
        self::assertSame(400, $regen['status'], (string) json_encode($regen['json']));

        $revoke = $this->call('POST', '/api/ext/siro/wishlist-sharing/mine/revoke', [], $this->noScopeHeaders($owner['access']));
        self::assertSame(400, $revoke['status'], (string) json_encode($revoke['json']));

        $shared = $this->call('GET', '/api/ext/siro/wishlist-sharing/shared/' . $token, [], []);
        self::assertSame(400, $shared['status'], (string) json_encode($shared['json']));

        $converted = $this->call('POST', '/api/ext/siro/wishlist-sharing/shared/' . $token . '/converted', ['added' => 0, 'skipped' => 0], ['Idempotency-Key' => 'ws-cov-conv-' . bin2hex(random_bytes(6))]);
        self::assertSame(400, $converted['status'], (string) json_encode($converted['json']));

        $overview = $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/overview', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $overview['status'], (string) json_encode($overview['json']));

        $shares = $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/shares', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $shares['status'], (string) json_encode($shares['json']));

        $revokeShare = $this->call('POST', '/api/ext/siro/wishlist-sharing/admin/shares/cov-id/revoke', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $revokeShare['status'], (string) json_encode($revokeShare['json']));

        $settings = $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/settings', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $settings['status'], (string) json_encode($settings['json']));

        $updateSettings = $this->call('PUT', '/api/ext/siro/wishlist-sharing/admin/settings', ['enabled' => true, 'message_max_length' => 280], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $updateSettings['status'], (string) json_encode($updateSettings['json']));
    }

    // ------------------------------------------------------------ controller: converted (150), revokeShare (188)

    public function testConvertedStringCountsReturn422(): void
    {
        $this->enable();
        $owner = $this->token();
        $enabled = $this->enableSharing($owner['access']);
        // validate() returns raw body values without casting, so string
        // counts pass the integer rule but fail the controller's is_int
        // narrowing — the 'invalid counts' branch.
        $result = $this->call(
            'POST',
            '/api/ext/siro/wishlist-sharing/shared/' . $enabled['token'] . '/converted',
            ['added' => '2', 'skipped' => '0'],
            $this->publicHeaders()
        );
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('invalid counts', (string) json_encode($result['json']));
    }

    public function testRevokeShareEmptyIdReturns422(): void
    {
        $this->enable();
        $result = $this->callController('revokeShare');
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('Share id is required', (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ controller: settings table (209, 268-277, 282-285)

    public function testAdminSettingsReturnsTable(): void
    {
        $this->enable();
        $admin = $this->token('admin');
        $result = $this->call('GET', '/api/ext/siro/wishlist-sharing/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        $table = $result['json']['data']['table'] ?? null;
        self::assertIsArray($table);
        self::assertCount(1, $table['rows'] ?? []);
        $row = $table['rows'][0];
        self::assertSame('1', $row['enabled'] ?? null, 'Bool true renders as "1"');
        self::assertSame('', $row['default_expiry_days'] ?? null, 'Null renders as ""');
        self::assertSame('280', $row['message_max_length'] ?? null);
    }

    // ------------------------------------------------------------ extension (90)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        self::assertSame([
            'enabled' => true,
            'default_visibility' => 'private',
            'default_expiry_days' => null,
            'message_max_length' => 280,
        ], (new WishlistSharingExtension())->config());
    }
}
