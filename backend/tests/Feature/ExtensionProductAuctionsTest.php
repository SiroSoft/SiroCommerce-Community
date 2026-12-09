<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ProductAuctions\Extension as AuctionsExtension;
use App\Extensions\Siro\ProductAuctions\ProductAuctionsService;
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
use App\Support\Mailer;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/product-auctions: draft/live/ended/cancelled lifecycle, signed-in
 * bidding under the auction row lock, anti-sniping, reserve handling,
 * winner order + payment deadline, offer-next/relist on unpaid wins,
 * masked bid history, notifications, scope isolation, auth matrix,
 * packaging/QIT and disable/uninstall.
 */
final class ExtensionProductAuctionsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private int $now = 0;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AuctionsExtension::class);
        ExtensionRegistry::reset();
        Mailer::reset();
        // HTTP validation uses the real clock, so the injected service
        // clock must never lag behind it (fixed date became a time bomb
        // once real time passed ends_at = fixed + 1 day).
        $this->now = max(strtotime('2026-12-07 10:00:00') ?: 0, time());
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        Mailer::reset();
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

    /** @return array{access: string, id: int, email: string, name: string} */
    private function user(string $role = 'viewer', string $name = 'Bidder One'): array
    {
        $email = 'auction-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => $name, 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        $rows = Database::select('SELECT id FROM users WHERE email = ?', [$email]);
        self::assertNotSame([], $rows);
        return ['access' => $tokens->access, 'id' => (int) $rows[0]['id'], 'email' => $email, 'name' => $name];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', string $currency = 'USD'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => $currency,
            'Idempotency-Key' => 'auction-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web', string $currency = 'USD'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => $currency,
            'Idempotency-Key' => 'auction-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AuctionsExtension())->manifest()));
        $service->enable(AuctionsExtension::id());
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

    private function scope(string $store = 'default', string $currency = 'USD'): CommerceScope
    {
        return new CommerceScope($store, 'web', 'en', $currency);
    }

    private function service(): ProductAuctionsService
    {
        return new ProductAuctionsService(fn (): int => $this->now);
    }

    /** @param array{store?: string, currency?: string, status?: string, stock?: int} $opts */
    private function seedVariant(string $productId, string $variantId, string $name = 'Rare Vase', array $opts = []): void
    {
        Database::table('products')->insert([
            'id' => $productId,
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . $productId,
            'status' => $opts['status'] ?? 'active',
            'store_id' => $opts['store'] ?? 'default',
            'channel_id' => 'web',
            'locale' => 'en',
            'currency' => $opts['currency'] ?? 'USD',
            'type' => 'simple',
        ]);
        Database::table('product_variants')->insert([
            'id' => $variantId,
            'product_id' => $productId,
            'sku' => 'SKU-' . $variantId,
            'price_minor' => 50000,
        ]);
        Database::table('inventory_items')->insert([
            'id' => 'inv-' . $variantId,
            'variant_id' => $variantId,
            'source_id' => 'default',
            'on_hand' => $opts['stock'] ?? 3,
            'reserved' => 0,
        ]);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function auctionData(array $overrides = []): array
    {
        return array_merge([
            'product_id' => 'prod-1',
            'variant_id' => 'var-1',
            'title' => 'Rare Vase auction',
            'start_price_minor' => 10000,
            'reserve_price_minor' => 15000,
            'bid_increment_minor' => 500,
            'starts_at' => date('Y-m-d H:i:s', $this->now - 3600),
            'ends_at' => date('Y-m-d H:i:s', $this->now + 86400),
            'anti_sniping_minutes' => 5,
            'extension_minutes' => 5,
        ], $overrides);
    }

    /** Create + publish a live auction; returns its id. @param array<string, mixed> $overrides */
    private function liveAuction(array $overrides = []): string
    {
        $service = $this->service();
        $created = $service->saveAuction($this->scope(), $this->auctionData($overrides), 1);
        $id = (string) $created['id'];
        $service->publishAuction($this->scope(), $id);
        return $id;
    }

    private function stockOf(string $variantId): int
    {
        $rows = Database::select(
            'SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?',
            [$variantId, 'default']
        );
        self::assertNotSame([], $rows);
        return (int) $rows[0]['on_hand'];
    }

    public function testManifestAndMigrationDeclareScopedAuctions(): void
    {
        self::assertContains(AuctionsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new AuctionsExtension())->manifest();
        self::assertSame('siro/product-auctions', $manifest['id']);
        self::assertSame(['product-auctions:read', 'product-auctions:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261207090001_create_ext_product_auctions.php', $manifest['migrations'][0]);
        self::assertSame('migrations/20261207090002_widen_auction_notification_params.php', $manifest['migrations'][1]);
        self::assertSame(['pdp', 'footer', 'my-account'], $manifest['slots']['storefront']);
        self::assertSame('admin/auctions', $manifest['admin']['panels'][0]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/ProductAuctions/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/product-auctions', $package['id'] ?? null);
        self::assertSame(['pdp', 'footer', 'my-account'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_product_auctions', 'ext_product_auction_bids', 'ext_product_auction_settings', 'ext_product_auction_notifications'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAuthMatrix(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/product-auctions/admin/auctions', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->user('viewer');
        $denied = $this->call('GET', '/api/ext/siro/product-auctions/admin/auctions', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->user('admin');
        $allowed = $this->call('GET', '/api/ext/siro/product-auctions/admin/auctions', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status'], (string) json_encode($allowed['json']));
        self::assertSame([], $allowed['json']['data']['auctions']);

        $public = $this->call('GET', '/api/ext/siro/product-auctions/public/auctions', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        self::assertSame([], $public['json']['data']['auctions']);

        // Bidding requires sign-in.
        $guestBid = $this->call('POST', '/api/ext/siro/product-auctions/auctions/whatever/bid',
            ['amount_minor' => 10000], $this->scopeHeaders());
        self::assertSame(401, $guestBid['status']);

        $mine = $this->call('GET', '/api/ext/siro/product-auctions/mine', [], $this->headers($viewer['access']));
        self::assertSame(200, $mine['status']);
        self::assertSame([], $mine['json']['data']['auctions']);
    }

    public function testCreateValidationMatrix(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $this->seedVariant('prod-2', 'var-2', 'Other');
        $service = $this->service();
        $bad = [
            'unknown product' => $this->auctionData(['product_id' => 'nope']),
            'variant of another product' => $this->auctionData(['variant_id' => 'var-2']),
            'zero start' => $this->auctionData(['start_price_minor' => 0]),
            'float start' => $this->auctionData(['start_price_minor' => 100.5]),
            'reserve below start' => $this->auctionData(['reserve_price_minor' => 9000]),
            'zero increment' => $this->auctionData(['bid_increment_minor' => 0]),
            'ends before starts' => $this->auctionData(['ends_at' => date('Y-m-d H:i:s', $this->now - 7200)]),
            'ends in past' => $this->auctionData([
                'starts_at' => date('Y-m-d H:i:s', $this->now - 7200),
                'ends_at' => date('Y-m-d H:i:s', $this->now - 3600),
            ]),
            'bad anti-sniping' => $this->auctionData(['anti_sniping_minutes' => 99999]),
        ];
        foreach ($bad as $case => $data) {
            try {
                $service->saveAuction($this->scope(), $data, 1);
                self::fail('Expected InvalidArgumentException for ' . $case);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true, $case);
            }
        }
        $created = $service->saveAuction($this->scope(), $this->auctionData(), 1);
        self::assertSame('draft', $created['status']);
        // One open auction per variant.
        try {
            $service->saveAuction($this->scope(), $this->auctionData(), 1);
            self::fail('Expected duplicate open auction to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('open auction already exists', $e->getMessage());
        }
        // Drafts never leak to the storefront.
        self::assertSame([], $service->publicAuctions($this->scope()));
        self::assertNull($service->publicAuction($this->scope(), (string) $created['id'], null));
    }

    public function testBiddingRulesMaskingAndIdempotency(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');

        // First bid must reach the start price.
        try {
            $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 9999, 'k-low');
            self::fail('Expected below-start bid to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('at least 10000', $e->getMessage());
        }
        $first = $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 10000, 'k-1');
        self::assertFalse($first['replayed']);
        self::assertSame(10500, $first['auction']['minimum_next_bid_minor']);
        self::assertTrue($first['auction']['is_highest_bidder']);
        self::assertFalse($first['auction']['reserve_met']);

        // Highest bidder cannot outbid themselves.
        try {
            $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 11000, 'k-self');
            self::fail('Expected self-outbid to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('already the highest', $e->getMessage());
        }
        // Below current + increment fails; exact minimum succeeds.
        try {
            $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 10499, 'k-low2');
            self::fail('Expected below-increment bid to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $second = $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 16000, 'k-2');
        self::assertTrue($second['auction']['reserve_met']);

        // Idempotent retry returns the original bid, no double count.
        $replay = $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 16000, 'k-2');
        self::assertTrue($replay['replayed']);
        self::assertSame($second['bid_id'], $replay['bid_id']);
        self::assertSame(2, $replay['auction']['bid_count']);
        // Same key, different amount: conflict.
        try {
            $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
            self::fail('Expected idempotency conflict');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('different bid', $e->getMessage());
        }

        // Masked history: no emails, no full names, own bid marked.
        $public = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertIsArray($public);
        self::assertCount(2, $public['bids']);
        self::assertSame('B*** T***', $public['bids'][0]['bidder']);
        self::assertFalse($public['bids'][0]['is_mine']);
        self::assertTrue($public['bids'][1]['is_mine']);
        self::assertStringNotContainsString($bo['email'], (string) json_encode($public));

        // Outbid notification landed in-app for An.
        $mine = $service->mine($this->scope(), $an['id']);
        self::assertCount(1, $mine['notifications']);
        self::assertSame('outbid', $mine['notifications'][0]['kind']);
        self::assertSame('not_configured', $mine['notifications'][0]['email_status']);
        $read = $service->markNotificationsRead($this->scope(), $an['id']);
        self::assertSame(1, $read['updated']);
    }

    public function testScheduledAndAntiSniping(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $id = $this->liveAuction([
            'starts_at' => date('Y-m-d H:i:s', $this->now + 3600),
            'ends_at' => date('Y-m-d H:i:s', $this->now + 7200),
        ]);
        $an = $this->user();
        $public = $service->publicAuction($this->scope(), $id, null);
        self::assertSame('scheduled', $public['phase']);
        try {
            $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 10000, 'k-early');
            self::fail('Expected scheduled bid to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('not started', $e->getMessage());
        }
        // Move inside the final anti-sniping window and bid.
        $this->now += 7200 - 120;
        $result = $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 10000, 'k-late');
        self::assertTrue($result['extended']);
        $expectedEnd = date('Y-m-d H:i:s', $this->now + 300);
        self::assertSame($expectedEnd, $result['auction']['ends_at']);
        self::assertTrue($result['auction']['extended']);
    }

    public function testWinnerOrderAndPaymentDeadline(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 2]);
        $service = $this->service();
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 12000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 16000, 'k-2');

        // End time passes; the next read settles it.
        $this->now += 86400 + 60;
        $public = $service->publicAuction($this->scope(), $id, $bo['id']);
        self::assertIsArray($public);
        self::assertSame('ended', $public['status']);
        self::assertSame('awaiting_payment', $public['settlement_status']);
        self::assertTrue($public['is_winner']);
        self::assertSame(16000, $public['winning_amount_minor']);
        self::assertNotNull($public['order_number']);
        self::assertNotNull($public['payment_deadline_at']);
        // Unit is reserved (not committed) until paid; on-hand intact.
        self::assertSame(2, $this->stockOf('var-1'));
        $reserved = Database::select(
            'SELECT reserved FROM inventory_items WHERE variant_id = ? AND source_id = ?',
            ['var-1', 'default']
        );
        self::assertSame(1, (int) $reserved[0]['reserved']);
        $orders = Database::select('SELECT state, grand_total_minor, currency, customer_id FROM orders');
        self::assertCount(1, $orders);
        self::assertSame('awaiting_payment', $orders[0]['state']);
        self::assertSame(16000, (int) $orders[0]['grand_total_minor']);
        self::assertSame('USD', $orders[0]['currency']);
        self::assertSame((string) $bo['id'], (string) $orders[0]['customer_id']);
        // Winner-only order_id for the pay CTA; loser/guest never see it.
        self::assertNotNull($public['order_id']);
        $payments = Database::select('SELECT provider FROM payments WHERE order_id = ?', [$public['order_id']]);
        self::assertSame('bank_transfer', $payments[0]['provider']);
        $loserView = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertNull($loserView['order_number']);
        self::assertNull($loserView['order_id']);
        self::assertFalse($loserView['is_winner']);
        $guestView = $service->publicAuction($this->scope(), $id, null);
        self::assertNull($guestView['order_id']);
        self::assertFalse($guestView['is_winner']);
        // Winner notified in-app.
        $mine = $service->mine($this->scope(), $bo['id']);
        $kinds = array_column($mine['notifications'], 'kind');
        self::assertContains('won', $kinds);
        // Bidding after the end is rejected.
        try {
            $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 20000, 'k-after');
            self::fail('Expected post-end bid to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testReserveNotMetEndsWithoutSale(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $id = $this->liveAuction();
        $an = $this->user();
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 12000, 'k-1');
        $this->now += 86400 + 60;
        $public = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertSame('ended', $public['status']);
        self::assertSame('no_sale', $public['settlement_status']);
        self::assertFalse($public['reserve_met']);
        self::assertNull($public['order_number']);
        self::assertSame([], Database::select('SELECT id FROM orders'));
        self::assertSame(3, $this->stockOf('var-1'));
        $mine = $service->mine($this->scope(), $an['id']);
        self::assertContains('ended_no_sale', array_column($mine['notifications'], 'kind'));
    }

    public function testUnpaidWinOfferedToNextBidder(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 2]);
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 24, 'expiry_action' => 'offer_next']);
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $cy = $this->user('viewer', 'Cy Le');
        $service->placeBid($this->scope(), $id, $cy['id'], $cy['name'], $cy['email'], 15500, 'k-0');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $this->now += 86400 + 60;
        $service->publicAuction($this->scope(), $id, null);
        // Winner Bo never pays; deadline passes.
        $this->now += 24 * 3600 + 60;
        $offered = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertSame('offered_next', $offered['settlement_status']);
        self::assertTrue($offered['is_offered']);
        self::assertSame(16000, $offered['offered_amount_minor']);
        // The expired winner is told their win lapsed.
        $boMine = $service->mine($this->scope(), $bo['id']);
        self::assertContains('win_expired', array_column($boMine['notifications'], 'kind'));
        // The winner's unpaid order was cancelled.
        $states = array_column(Database::select('SELECT state FROM orders ORDER BY created_at ASC'), 'state');
        self::assertContains('cancelled', $states);
        // Cy cannot accept An's offer.
        try {
            $service->acceptOffer($this->scope(), $id, $cy['id'], $cy['email']);
            self::fail('Expected foreign offer acceptance to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $accepted = $service->acceptOffer($this->scope(), $id, $an['id'], $an['email']);
        self::assertSame('awaiting_payment', $accepted['settlement_status']);
        self::assertTrue($accepted['is_winner']);
        self::assertNotNull($accepted['order_number']);
        $orders = Database::select('SELECT grand_total_minor FROM orders WHERE state = ?', ['awaiting_payment']);
        self::assertCount(1, $orders);
        self::assertSame(16000, (int) $orders[0]['grand_total_minor']);
        // The expired win released its unit; the accepted offer holds
        // exactly one again (no double decrement).
        $reserved = Database::select(
            'SELECT on_hand, reserved FROM inventory_items WHERE variant_id = ? AND source_id = ?',
            ['var-1', 'default']
        );
        self::assertSame(2, (int) $reserved[0]['on_hand']);
        self::assertSame(1, (int) $reserved[0]['reserved']);
    }

    public function testOfferExpiryFallsThroughToExpired(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 1, 'expiry_action' => 'offer_next']);
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $this->now += 86400 + 60;
        $service->publicAuction($this->scope(), $id, null);
        $this->now += 3600 + 60;
        $offered = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertSame('offered_next', $offered['settlement_status']);
        // An lets the offer lapse too; nobody is left.
        $this->now += 3600 + 60;
        $done = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertSame('expired', $done['settlement_status']);
        $anMine = $service->mine($this->scope(), $an['id']);
        self::assertContains('offer_expired', array_column($anMine['notifications'], 'kind'));
        self::assertFalse($done['is_offered']);
        try {
            $service->acceptOffer($this->scope(), $id, $an['id'], $an['email']);
            self::fail('Expected expired offer acceptance to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testUnpaidWinRelistsWhenConfigured(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $service->saveSettings($this->scope(), [
            'payment_window_hours' => 1,
            'expiry_action' => 'relist',
            'relist_duration_hours' => 48,
        ]);
        $id = $this->liveAuction();
        $an = $this->user();
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $this->now += 86400 + 60;
        $service->publicAuction($this->scope(), $id, null);
        $this->now += 3600 + 60;
        $admin = $service->adminAuctions($this->scope());
        $original = null;
        $relisted = null;
        foreach ($admin['auctions'] as $auction) {
            if ($auction['id'] === $id) {
                $original = $auction;
            } elseif ($auction['status'] === 'live') {
                $relisted = $auction;
            }
        }
        self::assertIsArray($original);
        self::assertSame('relisted', $original['settlement_status']);
        self::assertIsArray($relisted);
        self::assertSame($relisted['id'], $original['relisted_auction_id']);
        self::assertSame(0, $relisted['bid_count']);
        self::assertNull($relisted['current_bid_minor']);
    }

    public function testCancelWithBidsVoidsAndNotifies(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $id = $this->liveAuction();
        $an = $this->user();
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $cancelled = $service->cancelAuction($this->scope(), $id, 'Listing error');
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame('Listing error', $cancelled['cancelled_reason']);
        self::assertNull($service->publicAuction($this->scope(), $id, null));
        $bids = $service->adminBids($this->scope(), $id);
        self::assertSame('void', $bids[0]['status']);
        $mine = $service->mine($this->scope(), $an['id']);
        self::assertContains('cancelled', array_column($mine['notifications'], 'kind'));
        // Live auctions cannot be edited or deleted, only cancelled.
        $id2 = $this->liveAuction();
        try {
            $service->saveAuction($this->scope(), $this->auctionData(['id' => $id2, 'start_price_minor' => 1]), 1);
            self::fail('Expected live edit to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        try {
            $service->deleteAuction($this->scope(), $id2);
            self::fail('Expected live delete to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testScopeAndCurrencyIsolation(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $id = $this->liveAuction();
        $other = $this->scope('other-store');
        self::assertSame([], $service->adminAuctions($other)['auctions']);
        self::assertNull($service->publicAuction($other, $id, null));
        self::assertNull($service->publicAuction($this->scope('default', 'EUR'), $id, null));
        $an = $this->user();
        try {
            $service->placeBid($other, $id, $an['id'], $an['name'], $an['email'], 16000, 'k-x');
            self::fail('Expected cross-scope bid to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('not found', $e->getMessage());
        }
    }

    public function testDeletedProductBlocksBidsAndOutOfStockFailsSettlement(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 0]);
        $service = $this->service();
        $id = $this->liveAuction();
        $an = $this->user();
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $this->now += 86400 + 60;
        $public = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertSame('failed', $public['settlement_status']);
        self::assertTrue($public['is_winner']);
        self::assertNull($public['order_number']);
        $mine = $service->mine($this->scope(), $an['id']);
        self::assertContains('settlement_failed', array_column($mine['notifications'], 'kind'));

        // Deleted product: bids stop, history still renders.
        $this->seedVariant('prod-9', 'var-9', 'Gone Soon');
        $id2 = $this->liveAuction(['product_id' => 'prod-9', 'variant_id' => 'var-9']);
        Database::connection()->exec("DELETE FROM products WHERE id = 'prod-9'");
        try {
            $service->placeBid($this->scope(), $id2, $an['id'], $an['name'], $an['email'], 16000, 'k-gone');
            self::fail('Expected bid on deleted product to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $orphan = $service->publicAuction($this->scope(), $id2, null);
        self::assertIsArray($orphan);
        self::assertSame('', $orphan['product_name']);
    }

    public function testSettingsValidationAndDisabledGate(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        try {
            $service->saveSettings($this->scope(), ['expiry_action' => 'burn']);
            self::fail('Expected bad expiry_action to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        try {
            $service->saveSettings($this->scope(), ['payment_window_hours' => 0]);
            self::fail('Expected bad payment window to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        $created = $service->saveAuction($this->scope(), $this->auctionData(), 1);
        $service->saveSettings($this->scope(), ['enabled' => false]);
        try {
            $service->publishAuction($this->scope(), (string) $created['id']);
            self::fail('Expected publish while disabled to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        self::assertSame([], $service->publicAuctions($this->scope()));
        $service->saveSettings($this->scope(), ['enabled' => true]);
        $service->publishAuction($this->scope(), (string) $created['id']);
        $service->saveSettings($this->scope(), ['enabled' => false]);
        $an = $this->user();
        try {
            $service->placeBid($this->scope(), (string) $created['id'], $an['id'], $an['name'], $an['email'], 16000, 'k-off');
            self::fail('Expected bid while disabled to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testHttpContractEndToEnd(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $admin = $this->user('admin');
        $bidder = $this->user('viewer', 'An Nguyen');
        $now = time();
        $created = $this->call('POST', '/api/ext/siro/product-auctions/admin/auctions', [
            'product_id' => 'prod-1',
            'variant_id' => 'var-1',
            'title' => 'Rare Vase auction',
            'start_price_minor' => 10000,
            'reserve_price_minor' => 15000,
            'bid_increment_minor' => 500,
            'starts_at' => date('Y-m-d H:i:s', $now - 3600),
            'ends_at' => date('Y-m-d H:i:s', $now + 86400),
        ], $this->headers($admin['access']));
        self::assertSame(200, $created['status'], (string) json_encode($created['json']));
        $id = (string) $created['json']['data']['id'];

        $published = $this->call('POST', '/api/ext/siro/product-auctions/admin/auctions/' . $id . '/publish',
            [], $this->headers($admin['access']));
        self::assertSame(200, $published['status'], (string) json_encode($published['json']));
        self::assertSame('live', $published['json']['data']['status']);

        $public = $this->call('GET', '/api/ext/siro/product-auctions/public/auctions/' . $id, [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        self::assertSame(10000, $public['json']['data']['minimum_next_bid_minor']);

        $bidHeaders = $this->headers($bidder['access']);
        $bid = $this->call('POST', '/api/ext/siro/product-auctions/auctions/' . $id . '/bid',
            ['amount_minor' => 16000], $bidHeaders);
        self::assertSame(201, $bid['status'], (string) json_encode($bid['json']));
        self::assertSame(16000, $bid['json']['data']['amount_minor']);
        // Same Idempotency-Key replay over HTTP.
        $replay = $this->call('POST', '/api/ext/siro/product-auctions/auctions/' . $id . '/bid',
            ['amount_minor' => 16000], $bidHeaders);
        self::assertContains($replay['status'], [200, 201], (string) json_encode($replay['json']));

        $closed = $this->call('POST', '/api/ext/siro/product-auctions/admin/auctions/' . $id . '/close',
            [], $this->headers($admin['access']));
        self::assertSame(200, $closed['status'], (string) json_encode($closed['json']));
        self::assertSame('ended', $closed['json']['data']['status']);
        self::assertSame('awaiting_payment', $closed['json']['data']['settlement_status']);
        self::assertNotNull($closed['json']['data']['order_number']);

        $status = $this->call('GET', '/api/ext/siro/product-auctions/admin/status', [], $this->headers($admin['access']));
        self::assertSame(1, $status['json']['data']['auctions_ended']);
        self::assertArrayHasKey('table', $status['json']['data']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/ProductAuctions';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'product-auctions-' . bin2hex(random_bytes(4)) . '.zip';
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
        $admin = $this->user('admin');
        $lifecycle = $this->lifecycle();
        $lifecycle->disable(AuctionsExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/product-auctions/admin/auctions', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(AuctionsExtension::id(), true);
        foreach (['ext_product_auctions', 'ext_product_auction_bids', 'ext_product_auction_settings', 'ext_product_auction_notifications'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }


    /**
     * Viewer state over real HTTP (optional-auth): guest, highest
     * bidder, loser, winner and offered viewer each see truthful
     * is_* flags on detail AND list; order_id is winner-only; the
     * winner can submit bank-transfer proof for the core order.
     */
    public function testViewerStateOverHttp(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $admin = $this->user('admin');
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $cy = $this->user('viewer', 'Cy Le');
        $service = $this->service();
        $id = $this->liveAuction();
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $detail = '/api/ext/siro/product-auctions/public/auctions/' . $id;
        $list = '/api/ext/siro/product-auctions/public/auctions';

        $guest = $this->call('GET', $detail, [], $this->scopeHeaders());
        self::assertSame(200, $guest['status']);
        self::assertFalse($guest['json']['data']['is_highest_bidder']);
        self::assertFalse($guest['json']['data']['is_winner']);
        self::assertFalse($guest['json']['data']['is_offered']);
        self::assertNull($guest['json']['data']['order_id']);
        foreach ($guest['json']['data']['bids'] as $bid) {
            self::assertFalse($bid['is_mine']);
        }

        $highest = $this->call('GET', $detail, [], $this->headers($bo['access']));
        self::assertTrue($highest['json']['data']['is_highest_bidder']);
        self::assertTrue($highest['json']['data']['bids'][0]['is_mine']);
        $highestList = $this->call('GET', $list, [], $this->headers($bo['access']));
        self::assertTrue($highestList['json']['data']['auctions'][0]['is_highest_bidder']);
        $guestList = $this->call('GET', $list, [], $this->scopeHeaders());
        self::assertFalse($guestList['json']['data']['auctions'][0]['is_highest_bidder']);

        $loser = $this->call('GET', $detail, [], $this->headers($an['access']));
        self::assertFalse($loser['json']['data']['is_highest_bidder']);
        self::assertTrue($loser['json']['data']['bids'][1]['is_mine']);

        // Close over HTTP: Bo wins, order_id only for Bo.
        $closed = $this->call('POST', '/api/ext/siro/product-auctions/admin/auctions/' . $id . '/close',
            [], $this->headers($admin['access']));
        self::assertSame(200, $closed['status'], (string) json_encode($closed['json']));
        $winner = $this->call('GET', $detail, [], $this->headers($bo['access']));
        self::assertTrue($winner['json']['data']['is_winner']);
        $orderId = $winner['json']['data']['order_id'];
        self::assertIsString($orderId);
        self::assertNotSame('', $orderId);
        $winnerList = $this->call('GET', $list, [], $this->headers($bo['access']));
        self::assertTrue($winnerList['json']['data']['auctions'][0]['is_winner']);
        self::assertSame($orderId, $winnerList['json']['data']['auctions'][0]['order_id']);
        $loserAfter = $this->call('GET', $detail, [], $this->headers($an['access']));
        self::assertFalse($loserAfter['json']['data']['is_winner']);
        self::assertNull($loserAfter['json']['data']['order_id']);
        $guestAfter = $this->call('GET', $detail, [], $this->scopeHeaders());
        self::assertNull($guestAfter['json']['data']['order_id']);

        // Winner pays through the core bank-transfer proof path;
        // another customer cannot submit proof for Bo's order.
        $payments = Database::select('SELECT id, provider FROM payments WHERE order_id = ?', [$orderId]);
        self::assertSame('bank_transfer', $payments[0]['provider']);
        $proof = $this->call('POST', '/api/v2/payments/' . $payments[0]['id'] . '/proof',
            ['reference' => 'FT-AUCTION-1'], $this->headers($bo['access']));
        self::assertSame(200, $proof['status'], (string) json_encode($proof['json']));
        $foreignProof = $this->call('POST', '/api/v2/payments/' . $payments[0]['id'] . '/proof',
            ['reference' => 'FT-AUCTION-2'], $this->headers($an['access']));
        self::assertSame(403, $foreignProof['status']);

        // Offered viewer state (state injected; offer flow itself is
        // covered service-side): only Cy sees is_offered + amount.
        Database::connection()->prepare(
            'UPDATE ext_product_auctions SET settlement_status = ?, offered_user_id = ?, '
            . 'offered_amount_minor = ?, offer_deadline_at = ? WHERE id = ?'
        )->execute(['offered_next', $cy['id'], 15500, date('Y-m-d H:i:s', time() + 3600), $id]);
        $offered = $this->call('GET', $detail, [], $this->headers($cy['access']));
        self::assertTrue($offered['json']['data']['is_offered']);
        self::assertSame(15500, $offered['json']['data']['offered_amount_minor']);
        $notOffered = $this->call('GET', $detail, [], $this->headers($an['access']));
        self::assertFalse($notOffered['json']['data']['is_offered']);
        self::assertNull($notOffered['json']['data']['offered_amount_minor']);
        $offeredList = $this->call('GET', $list, [], $this->headers($cy['access']));
        self::assertTrue($offeredList['json']['data']['auctions'][0]['is_offered']);
    }

    /** Null-variant and variant auctions of one product overlap. */
    public function testNullVariantOverlapsVariantAuctions(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        Database::table('product_variants')->insert([
            'id' => 'var-2', 'product_id' => 'prod-1', 'sku' => 'SKU-var-2', 'price_minor' => 50000,
        ]);
        Database::table('inventory_items')->insert([
            'id' => 'inv-var-2', 'variant_id' => 'var-2', 'source_id' => 'default', 'on_hand' => 3, 'reserved' => 0,
        ]);
        $service = $this->service();

        // Null-variant draft blocks any variant auction.
        $whole = $service->saveAuction($this->scope(), $this->auctionData(['variant_id' => null]), 1);
        try {
            $service->saveAuction($this->scope(), $this->auctionData(['variant_id' => 'var-1']), 1);
            self::fail('Expected variant auction under null-variant auction to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('open auction already exists', $e->getMessage());
        }
        $service->deleteAuction($this->scope(), (string) $whole['id']);

        // Two different variants may run side by side...
        $first = $service->saveAuction($this->scope(), $this->auctionData(['variant_id' => 'var-1']), 1);
        $second = $service->saveAuction($this->scope(), $this->auctionData(['variant_id' => 'var-2']), 1);
        self::assertNotSame($first['id'], $second['id']);
        // ...but a null-variant auction is blocked by either of them.
        try {
            $service->saveAuction($this->scope(), $this->auctionData(['variant_id' => null]), 1);
            self::fail('Expected null-variant auction over variant auctions to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('open auction already exists', $e->getMessage());
        }
        // Publishing does not open a hole either.
        $service->publishAuction($this->scope(), (string) $first['id']);
        try {
            $service->saveAuction($this->scope(), $this->auctionData(['variant_id' => null]), 1);
            self::fail('Expected null-variant auction over live variant auction to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    /**
     * Notification i18n + email settings: money renders locale-correct
     * (never "minor units"), mine re-renders in the reader locale,
     * notify_outbid=false suppresses email only, cancel email follows
     * the same setting.
     */
    public function testNotificationI18nAndEmailSettings(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $service->saveSettings($this->scope(), ['notify_outbid' => false]);
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');

        // In-app outbid row exists despite notify_outbid=false; email off.
        $mine = $service->mine($this->scope(), $an['id']);
        self::assertCount(1, $mine['notifications']);
        self::assertSame('outbid', $mine['notifications'][0]['kind']);
        self::assertSame('not_requested', $mine['notifications'][0]['email_status']);
        self::assertStringContainsString('$160.00', $mine['notifications'][0]['body']);
        self::assertStringNotContainsString('minor units', $mine['notifications'][0]['body']);

        // Same row re-renders in Vietnamese for a vi reader.
        $viScope = new CommerceScope('default', 'web', 'vi', 'USD');
        $mineVi = $service->mine($viScope, $an['id']);
        self::assertStringContainsString('Bạn đã bị trả giá cao hơn', $mineVi['notifications'][0]['title']);
        self::assertStringNotContainsString('minor units', $mineVi['notifications'][0]['body']);

        // Cancel: in-app for both bidders, email still gated off.
        $service->cancelAuction($this->scope(), $id, 'Listing error');
        $mineAfter = $service->mine($this->scope(), $an['id']);
        $cancelNotes = array_values(array_filter(
            $mineAfter['notifications'],
            static fn (array $note): bool => $note['kind'] === 'cancelled'
        ));
        self::assertCount(1, $cancelNotes);
        self::assertSame('not_requested', $cancelNotes[0]['email_status']);

        // With the setting on, cancel email is attempted (not_configured
        // here: no core mailer in tests, recorded honestly).
        $service->saveSettings($this->scope(), ['notify_outbid' => true]);
        $id2 = $this->liveAuction();
        $service->placeBid($this->scope(), $id2, $an['id'], $an['name'], $an['email'], 16000, 'k-3');
        $service->cancelAuction($this->scope(), $id2, '');
        $mineFinal = $service->mine($this->scope(), $an['id']);
        $cancelNotes = array_values(array_filter(
            $mineFinal['notifications'],
            static fn (array $note): bool => $note['kind'] === 'cancelled'
        ));
        self::assertCount(2, $cancelNotes);
        // Same-second rows have no stable order; the pair must hold
        // one gated-off and one attempted email.
        $statuses = array_column($cancelNotes, 'email_status');
        sort($statuses);
        self::assertSame(['not_configured', 'not_requested'], $statuses);
    }


    /**
     * Real concurrent expiry settlement on MySQL: 8 forked workers
     * settle the same due auctions at once. Exactly one offer, one
     * win_expired and one relist may land; an accept racing offer
     * expiry produces exactly one consistent outcome, no orphans.
     */
    public function testConcurrentExpirySettlementMysql(): void
    {
        if (strtolower((string) (getenv('TEST_DB_DRIVER') ?: 'sqlite')) !== 'mysql'
            || !function_exists('pcntl_fork')) {
            self::markTestSkipped('Concurrent settlement proof requires MySQL + pcntl');
        }
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 2]);
        $this->seedVariant('prod-2', 'var-2', 'Relist Vase', ['store' => 'other-store', 'stock' => 2]);
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 1, 'expiry_action' => 'offer_next']);
        $service->saveSettings($this->scope('other-store'), [
            'payment_window_hours' => 1, 'expiry_action' => 'relist', 'relist_duration_hours' => 48,
        ]);
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $cy = $this->user('viewer', 'Cy Le');

        // A: unpaid win -> offer_next. B: unpaid win -> relist.
        $a = $this->liveAuction();
        $service->placeBid($this->scope(), $a, $cy['id'], $cy['name'], $cy['email'], 15500, 'k-a0');
        $service->placeBid($this->scope(), $a, $an['id'], $an['name'], $an['email'], 16000, 'k-a1');
        $service->placeBid($this->scope(), $a, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-a2');
        $bCreated = $service->saveAuction(
            $this->scope('other-store'),
            $this->auctionData(['product_id' => 'prod-2', 'variant_id' => 'var-2']),
            1
        );
        $b = (string) $bCreated['id'];
        $service->publishAuction($this->scope('other-store'), $b);
        $service->placeBid($this->scope('other-store'), $b, $an['id'], $an['name'], $an['email'], 16000, 'k-b1');

        $this->now += 86400 + 60;
        $service->publicAuction($this->scope(), $a, null);
        $service->publicAuction($this->scope('other-store'), $b, null);
        $this->now += 3600 + 60;
        $now = $this->now;

        $results = $this->forkWorkers(8, static function () use ($now): string {
            $worker = new ProductAuctionsService(static fn (): int => $now);
            $worker->settleDue(new CommerceScope('default', 'web', 'en', 'USD'));
            $worker->settleDue(new CommerceScope('other-store', 'web', 'en', 'USD'));
            return 'settled';
        });
        self::assertSame(array_fill(0, 8, 'settled'), $results);

        $aRow = Database::select('SELECT settlement_status, offered_user_id FROM ext_product_auctions WHERE id = ?', [$a])[0];
        self::assertSame('offered_next', $aRow['settlement_status']);
        self::assertSame($an['id'], (int) $aRow['offered_user_id']);
        $offerNotes = Database::select(
            'SELECT COUNT(*) AS total FROM ext_product_auction_notifications WHERE auction_id = ? AND kind = ?',
            [$a, 'offer']
        );
        self::assertSame(1, (int) $offerNotes[0]['total'], 'exactly one offer notification');
        $expiredNotes = Database::select(
            'SELECT COUNT(*) AS total FROM ext_product_auction_notifications WHERE auction_id = ? AND kind = ?',
            [$a, 'win_expired']
        );
        self::assertSame(1, (int) $expiredNotes[0]['total'], 'exactly one win_expired notification');

        $bRow = Database::select(
            'SELECT settlement_status, relisted_auction_id FROM ext_product_auctions WHERE id = ?', [$b]
        )[0];
        self::assertSame('relisted', $bRow['settlement_status'], 'relist must not be overwritten by expired');
        $liveB = Database::select(
            'SELECT COUNT(*) AS total FROM ext_product_auctions WHERE store_id = ? AND product_id = ? AND status = ?',
            ['other-store', 'prod-2', 'live']
        );
        self::assertSame(1, (int) $liveB[0]['total'], 'exactly one relisted auction');

        // C: accept-offer racing offer expiry.
        $this->seedVariant('prod-3', 'var-3', 'Race Vase', ['stock' => 2]);
        $c = $this->liveAuction(['product_id' => 'prod-3', 'variant_id' => 'var-3']);
        $service->placeBid($this->scope(), $c, $an['id'], $an['name'], $an['email'], 16000, 'k-c1');
        $service->placeBid($this->scope(), $c, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-c2');
        $this->now += 86400 + 60;
        $service->publicAuction($this->scope(), $c, null);
        $this->now += 3600 + 60;
        $offered = $service->publicAuction($this->scope(), $c, $an['id']);
        self::assertSame('offered_next', $offered['settlement_status']);
        $this->now += 3600 + 60;
        $raceNow = $this->now;
        $anId = $an['id'];
        $anEmail = $an['email'];
        $race = $this->forkWorkers(8, static function (int $workerIndex) use ($raceNow, $c, $anId, $anEmail): string {
            $worker = new ProductAuctionsService(static fn (): int => $raceNow);
            $scope = new CommerceScope('default', 'web', 'en', 'USD');
            if ($workerIndex % 2 === 0) {
                try {
                    $worker->acceptOffer($scope, $c, $anId, $anEmail);
                    return 'accepted';
                } catch (\InvalidArgumentException) {
                    return 'rejected';
                }
            }
            $worker->settleDue($scope);
            return 'settled';
        });
        $accepted = count(array_filter($race, static fn (string $r): bool => $r === 'accepted'));
        self::assertLessThanOrEqual(1, $accepted, 'at most one accept may win: ' . implode(',', $race));
        $cRow = Database::select(
            'SELECT settlement_status, order_id, winner_user_id FROM ext_product_auctions WHERE id = ?', [$c]
        )[0];
        $cOrders = Database::select(
            'SELECT COUNT(*) AS total FROM orders WHERE id IN '
            . '(SELECT order_id FROM ext_product_auctions WHERE id = ? AND order_id IS NOT NULL)',
            [$c]
        );
        if ($accepted === 1) {
            self::assertSame('awaiting_payment', $cRow['settlement_status']);
            self::assertSame($anId, (int) $cRow['winner_user_id']);
            self::assertSame(1, (int) $cOrders[0]['total']);
        } else {
            self::assertSame('expired', $cRow['settlement_status'], 'expiry won: ' . implode(',', $race));
            self::assertNull($cRow['order_id'], 'no orphan order after expiry won');
        }
        $offerExpired = Database::select(
            'SELECT COUNT(*) AS total FROM ext_product_auction_notifications WHERE auction_id = ? AND kind = ?',
            [$c, 'offer_expired']
        );
        self::assertLessThanOrEqual(1, (int) $offerExpired[0]['total']);
    }

    /**
     * Fork $count workers that start on a barrier file, each with its
     * own MySQL connection to the same test database.
     *
     * @param callable(int): string $work
     * @return list<string>
     */
    private function forkWorkers(int $count, callable $work): array
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'auc-fork-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        $pids = [];
        for ($i = 0; $i < $count; $i++) {
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid, 'pcntl_fork failed');
            if ($pid === 0) {
                // Child: fresh DB connection, wait for the barrier,
                // run, record, exit without phpunit teardown.
                try {
                    Database::purgeAll();
                    \Siro\Core\Model::clearIdentityMap();
                    Database::configure([
                        'driver' => 'mysql',
                        'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
                        'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
                        'database' => (string) (getenv('TEST_DB_EFFECTIVE_DATABASE') ?: getenv('TEST_DB_DATABASE') ?: 'sirocommerce_test'),
                        'username' => getenv('TEST_DB_USERNAME') ?: 'root',
                        'password' => getenv('TEST_DB_PASSWORD') ?: '',
                        'charset' => 'utf8mb4',
                    ]);
                    $deadline = microtime(true) + 20;
                    while (!is_file($dir . DIRECTORY_SEPARATOR . 'go') && microtime(true) < $deadline) {
                        usleep(2000);
                    }
                    $result = $work($i);
                    file_put_contents($dir . DIRECTORY_SEPARATOR . 'result-' . $i, $result);
                } catch (\Throwable $exception) {
                    file_put_contents(
                        $dir . DIRECTORY_SEPARATOR . 'result-' . $i,
                        'error:' . $exception::class . ':' . $exception->getMessage()
                    );
                }
                exit(0);
            }
            $pids[] = $pid;
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'go', 'go');
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        // The parent connection was forked; reconnect before asserting.
        Database::purgeAll();
        \Siro\Core\Model::clearIdentityMap();
        Database::configure([
            'driver' => 'mysql',
            'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
            'database' => (string) (getenv('TEST_DB_EFFECTIVE_DATABASE') ?: getenv('TEST_DB_DATABASE') ?: 'sirocommerce_test'),
            'username' => getenv('TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('TEST_DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
        ]);
        $results = [];
        for ($i = 0; $i < $count; $i++) {
            $file = $dir . DIRECTORY_SEPARATOR . 'result-' . $i;
            $results[] = is_file($file) ? trim((string) file_get_contents($file)) : 'missing';
            @unlink($file);
        }
        @unlink($dir . DIRECTORY_SEPARATOR . 'go');
        @rmdir($dir);
        return $results;
    }

    /**
     * Regression (audit round 2, P1): winner submitted proof before
     * the deadline but the merchant had not verified yet — settle
     * still cancelled the order and offered the item to the next
     * bidder. On-time proof must freeze expiry
     * (awaiting_verification), notify winner + merchant staff, and a
     * merchant rejection must reopen a short resubmission window.
     */
    public function testOnTimeProofFreezesExpiryAndRejectReopens(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 2]);
        $admin = $this->user('admin', 'Merchant');
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 48, 'expiry_action' => 'offer_next']);
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $this->now += 86400 + 60;
        $won = $service->publicAuction($this->scope(), $id, $bo['id']);
        self::assertSame('awaiting_payment', $won['settlement_status']);
        $orderId = (string) $won['order_id'];
        $deadline = strtotime((string) $won['payment_deadline_at']) ?: 0;

        // Winner submits proof one hour before the deadline.
        Database::connection()->prepare(
            'UPDATE payments SET proof_reference = ?, proof_uploaded_at = ? WHERE order_id = ?'
        )->execute(['FT-ONTIME', date('Y-m-d H:i:s', $deadline - 3600), $orderId]);

        // A week past the deadline, merchant still has not verified:
        // frozen, order alive, nothing offered to An.
        $this->now = $deadline + 7 * 86400;
        $frozen = $service->publicAuction($this->scope(), $id, $bo['id']);
        self::assertSame('awaiting_verification', $frozen['settlement_status']);
        self::assertTrue($frozen['is_winner']);
        $anView = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertFalse($anView['is_offered']);
        $states = array_column(Database::select('SELECT state FROM orders'), 'state');
        self::assertNotContains('cancelled', $states);
        $boKinds = array_column($service->mine($this->scope(), $bo['id'])['notifications'], 'kind');
        self::assertContains('proof_pending', $boKinds);
        self::assertNotContains('win_expired', $boKinds);
        // Merchant staff notified a proof needs verification.
        $merchantNotes = Database::select(
            'SELECT kind FROM ext_product_auction_notifications WHERE user_id = ? AND kind = ?',
            [$admin['id'], 'proof_submitted']
        );
        self::assertCount(1, $merchantNotes);
        // Repeated reads do not duplicate the freeze notifications.
        $service->publicAuction($this->scope(), $id, null);
        self::assertCount(1, Database::select(
            'SELECT kind FROM ext_product_auction_notifications WHERE user_id = ? AND kind = ?',
            [$admin['id'], 'proof_submitted']
        ));

        // Merchant rejects: proof cleared, short window reopened
        // (min(48h window, 24h) = 24h), winner notified.
        $rejected = $service->rejectProof($this->scope(), $id);
        self::assertSame('awaiting_payment', $rejected['settlement_status']);
        self::assertSame(date('Y-m-d H:i:s', $this->now + 24 * 3600), $rejected['payment_deadline_at']);
        $payment = Database::select('SELECT proof_reference, proof_uploaded_at FROM payments WHERE order_id = ?', [$orderId]);
        self::assertNull($payment[0]['proof_reference']);
        self::assertNull($payment[0]['proof_uploaded_at']);
        $boKinds = array_column($service->mine($this->scope(), $bo['id'])['notifications'], 'kind');
        self::assertContains('proof_rejected', $boKinds);

        // Winner resubmits inside the reopened window: frozen again,
        // even after that window passes.
        Database::connection()->prepare(
            'UPDATE payments SET proof_reference = ?, proof_uploaded_at = ? WHERE order_id = ?'
        )->execute(['FT-RESUBMIT', date('Y-m-d H:i:s', $this->now + 3600), $orderId]);
        $this->now += 72 * 3600;
        $refrozen = $service->publicAuction($this->scope(), $id, $bo['id']);
        self::assertSame('awaiting_verification', $refrozen['settlement_status']);

        // Merchant captures: order paid settles the frozen win.
        Database::connection()->prepare('UPDATE orders SET state = ? WHERE id = ?')->execute(['paid', $orderId]);
        $paid = $service->publicAuction($this->scope(), $id, $bo['id']);
        self::assertSame('paid', $paid['settlement_status']);
        $reserved = Database::select("SELECT reserved FROM inventory_items WHERE variant_id = 'var-1'");
        self::assertSame(0, (int) $reserved[0]['reserved']);
    }

    /** A proof first submitted after the deadline freezes nothing. */
    public function testLateProofDoesNotFreezeExpiry(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 2]);
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 24, 'expiry_action' => 'offer_next']);
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $this->now += 86400 + 60;
        $won = $service->publicAuction($this->scope(), $id, $bo['id']);
        $deadline = strtotime((string) $won['payment_deadline_at']) ?: 0;
        Database::connection()->prepare(
            'UPDATE payments SET proof_reference = ?, proof_uploaded_at = ? WHERE order_id = ?'
        )->execute(['FT-LATE', date('Y-m-d H:i:s', $deadline + 3600), (string) $won['order_id']]);
        $this->now = $deadline + 7200;
        $offered = $service->publicAuction($this->scope(), $id, $an['id']);
        self::assertSame('offered_next', $offered['settlement_status']);
        self::assertTrue($offered['is_offered']);
    }

    /**
     * Accept-offer retry after a lost response replays the accepted
     * state instead of 422; the original winner (never offered)
     * still cannot accept.
     */
    public function testAcceptOfferRetryReplays(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1', 'Rare Vase', ['stock' => 2]);
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 24, 'expiry_action' => 'offer_next']);
        $id = $this->liveAuction();
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $this->now += 86400 + 60;
        $service->publicAuction($this->scope(), $id, null);
        $this->now += 24 * 3600 + 60;
        $service->publicAuction($this->scope(), $id, $an['id']);
        $accepted = $service->acceptOffer($this->scope(), $id, $an['id'], $an['email']);
        self::assertSame('awaiting_payment', $accepted['settlement_status']);
        // Retry: same state, same order, no second order created.
        $replay = $service->acceptOffer($this->scope(), $id, $an['id'], $an['email']);
        self::assertSame('awaiting_payment', $replay['settlement_status']);
        self::assertSame($accepted['order_id'], $replay['order_id']);
        self::assertCount(1, Database::select("SELECT id FROM orders WHERE state = 'awaiting_payment'"));
        // Original winner Bo never held an offer: still rejected.
        try {
            $service->acceptOffer($this->scope(), $id, $bo['id'], $bo['email']);
            self::fail('Expected original winner accept to fail');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    /**
     * Regression (audit round 2, P1): a 180-character Vietnamese
     * title JSON-escaped to ~1196 chars overflowed params_json
     * varchar(1000) on MySQL — bid committed, HTTP 500, notification
     * lost. Params are now stored unescaped in a TEXT column, and
     * the title limit counts characters (191), not bytes.
     */
    public function testLongUnicodeTitleNotificationAndCharLimit(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $admin = $this->user('admin');
        // 191 Vietnamese characters (each multi-byte): must pass the
        // HTTP validator + service character limit.
        $title = str_repeat('ế', 191);
        self::assertSame(191, mb_strlen($title));
        self::assertGreaterThan(191, strlen($title));
        $created = $this->call('POST', '/api/ext/siro/product-auctions/admin/auctions', [
            'product_id' => 'prod-1',
            'variant_id' => 'var-1',
            'title' => $title,
            'start_price_minor' => 10000,
            'reserve_price_minor' => 15000,
            'bid_increment_minor' => 500,
            'starts_at' => date('Y-m-d H:i:s', $this->now - 3600),
            'ends_at' => date('Y-m-d H:i:s', $this->now + 86400),
        ], $this->headers($admin['access']));
        self::assertSame(200, $created['status'], (string) json_encode($created['json']));
        $id = (string) $created['json']['data']['id'];
        $service = $this->service();
        $service->publishAuction($this->scope(), $id);

        // Outbid notification carries the full title in params_json.
        $an = $this->user('viewer', 'An Nguyen');
        $bo = $this->user('viewer', 'Bo Tran');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $notes = Database::select(
            'SELECT params_json FROM ext_product_auction_notifications WHERE user_id = ? AND kind = ?',
            [$an['id'], 'outbid']
        );
        self::assertCount(1, $notes);
        $params = json_decode((string) $notes[0]['params_json'], true);
        self::assertSame($title, $params['title'] ?? null);
        // Stored unescaped: the raw column holds the Unicode itself.
        self::assertStringContainsString('ế', (string) $notes[0]['params_json']);
        self::assertStringNotContainsString('\\u1ebf', (string) $notes[0]['params_json']);
        $mine = $service->mine($this->scope(), $an['id']);
        self::assertStringContainsString($title, $mine['notifications'][0]['title'] . $mine['notifications'][0]['body']);

        // 192 characters still rejected (character limit is real).
        $this->seedVariant('prod-2', 'var-9', 'Other Vase');
        try {
            $service->saveAuction($this->scope(), $this->auctionData([
                'product_id' => 'prod-2', 'variant_id' => 'var-9', 'title' => str_repeat('ế', 192),
            ]), 1);
            self::fail('Expected 192-character title to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('title is too long', $e->getMessage());
        }
    }

    public function testMaskName(): void
    {
        self::assertSame('A*** N***', ProductAuctionsService::maskName('An Nguyen'));
        self::assertSame('***', ProductAuctionsService::maskName(''));
        self::assertSame('B***', ProductAuctionsService::maskName('Bo'));
    }

    public function testDisabledPausesCustomerSettlementButAdminSettles(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $service->saveSettings($this->scope(), ['payment_window_hours' => 1, 'expiry_action' => 'offer_next']);
        $id = $this->liveAuction();
        $an = $this->user();
        $bo = $this->user('viewer', 'Bidder Two');
        $service->placeBid($this->scope(), $id, $an['id'], $an['name'], $an['email'], 16000, 'k-1');
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 17000, 'k-2');
        $this->now += 86400 + 60;
        $won = $service->publicAuction($this->scope(), $id, $bo['id']);
        self::assertSame('awaiting_payment', $won['settlement_status']);
        $orderId = (string) $won['order_id'];

        // Disable, pass the payment deadline, then a customer surface
        // (mine) must NOT expire the win / cancel the order / offer next.
        $service->saveSettings($this->scope(), ['enabled' => false]);
        $this->now += 3600 + 60;
        $mine = $service->mine($this->scope(), $bo['id']);
        self::assertSame('awaiting_payment', $mine['auctions'][0]['settlement_status']);
        $orders = Database::select('SELECT state FROM orders WHERE id = ?', [$orderId]);
        self::assertNotSame('cancelled', $orders[0]['state']);
        $service->settleDue($this->scope());
        $row = Database::select('SELECT settlement_status FROM ext_product_auctions WHERE id = ?', [$id]);
        self::assertSame('awaiting_payment', $row[0]['settlement_status']);

        // Admin surface still settles while disabled.
        $admin = $service->adminAuctions($this->scope());
        self::assertSame('offered_next', $admin['auctions'][0]['settlement_status']);

        // Accepting the offer while disabled creates no order...
        $ordersBefore = Database::select('SELECT COUNT(*) AS c FROM orders');
        try {
            $service->acceptOffer($this->scope(), $id, $an['id'], $an['email']);
            self::fail('Expected disabled accept-offer to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('disabled', $e->getMessage());
        }
        $ordersAfter = Database::select('SELECT COUNT(*) AS c FROM orders');
        self::assertSame((int) $ordersBefore[0]['c'], (int) $ordersAfter[0]['c']);

        // ...and works again after re-enable.
        $service->saveSettings($this->scope(), ['enabled' => true]);
        $accepted = $service->acceptOffer($this->scope(), $id, $an['id'], $an['email']);
        self::assertSame('awaiting_payment', $accepted['settlement_status']);
    }

    public function testFrozenBacklogDoesNotStarveLiveSettlement(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        // 105 frozen wins permanently "due" for capture observation.
        for ($i = 0; $i < 105; $i++) {
            Database::table('ext_product_auctions')->insert([
                'id' => 'frozen-' . $i,
                'store_id' => 'default', 'channel_id' => 'web',
                'product_id' => 'prod-1', 'variant_id' => 'var-1',
                'title' => 'Frozen ' . $i, 'currency' => 'USD',
                'start_price_minor' => 10000, 'bid_increment_minor' => 500,
                'status' => 'ended', 'settlement_status' => 'awaiting_verification',
                'starts_at' => date('Y-m-d H:i:s', $this->now - 7200),
                'ends_at' => date('Y-m-d H:i:s', $this->now - 3600),
                'original_ends_at' => date('Y-m-d H:i:s', $this->now - 3600),
                'payment_deadline_at' => date('Y-m-d H:i:s', $this->now - 1800),
                'created_at' => date('Y-m-d H:i:s', $this->now - 7200),
                'updated_at' => date('Y-m-d H:i:s', $this->now - 7200),
            ]);
        }
        $liveId = $this->liveAuction();
        Database::connection()->prepare('UPDATE ext_product_auctions SET ends_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', $this->now - 60), $liveId]);
        $service->settleDue($this->scope());
        $row = Database::select('SELECT status, settlement_status FROM ext_product_auctions WHERE id = ?', [$liveId]);
        self::assertSame('ended', $row[0]['status']);
        self::assertSame('no_sale', $row[0]['settlement_status']);
    }

    public function testSaveSettingsAndDraftUnchangedValuesAreNotErrors(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        // Saving identical settings twice (MySQL rowCount=0 case).
        $first = $service->saveSettings($this->scope(), ['payment_window_hours' => 48]);
        $second = $service->saveSettings($this->scope(), ['payment_window_hours' => 48]);
        self::assertSame($first['payment_window_hours'], $second['payment_window_hours']);
        $rows = Database::select('SELECT COUNT(*) AS c FROM ext_product_auction_settings WHERE store_id = ?', ['default']);
        self::assertSame(1, (int) $rows[0]['c']);
        // Re-saving a draft with identical values.
        $draft = $service->saveAuction($this->scope(), $this->auctionData(), 1);
        $again = $service->saveAuction($this->scope(), $this->auctionData(['id' => $draft['id']]), 1);
        self::assertSame($draft['id'], $again['id']);
        self::assertSame('draft', $again['status']);
    }

    public function testMerchantProofNotificationIsScopeFiltered(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $service = $this->service();
        $scopedAdmin = $this->user('admin', 'Other Store Admin');
        Database::connection()->prepare('UPDATE users SET tenant_ids = ? WHERE id = ?')
            ->execute([json_encode(['other-store']), $scopedAdmin['id']]);
        $plainAdmin = $this->user('admin', 'Plain Admin');
        $id = $this->liveAuction();
        $bo = $this->user();
        $service->placeBid($this->scope(), $id, $bo['id'], $bo['name'], $bo['email'], 16000, 'k-1');
        $this->now += 86400 + 60;
        $won = $service->publicAuction($this->scope(), $id, $bo['id']);
        Database::connection()->prepare(
            'UPDATE payments SET proof_reference = ?, proof_uploaded_at = ? WHERE order_id = ?'
        )->execute(['BANK-1', date('Y-m-d H:i:s', $this->now), $won['order_id']]);
        $service->settleDue($this->scope());
        $notes = Database::select(
            'SELECT user_id FROM ext_product_auction_notifications WHERE auction_id = ? AND kind = ?',
            [$id, 'proof_submitted']
        );
        $notified = array_map(static fn (array $r): int => (int) $r['user_id'], $notes);
        self::assertContains($plainAdmin['id'], $notified);
        self::assertNotContains($scopedAdmin['id'], $notified);
    }

    public function testAdminAuctionsCursorPaginationAndCloseCancelled(): void
    {
        $this->enablePlugin();
        $this->seedVariant('prod-1', 'var-1');
        $this->seedVariant('prod-2', 'var-2', 'Old Clock');
        $this->seedVariant('prod-3', 'var-3', 'Bronze Bell');
        $service = $this->service();
        foreach ([['prod-1', 'var-1'], ['prod-2', 'var-2'], ['prod-3', 'var-3']] as [$pid, $vid]) {
            $service->saveAuction($this->scope(), $this->auctionData(['product_id' => $pid, 'variant_id' => $vid]), 1);
            $this->now += 10;
        }
        $page1 = $service->adminAuctions($this->scope(), null, 2);
        self::assertCount(2, $page1['auctions']);
        self::assertNotNull($page1['next_cursor']);
        $page2 = $service->adminAuctions($this->scope(), null, 2, $page1['next_cursor']);
        self::assertCount(1, $page2['auctions']);
        self::assertNull($page2['next_cursor']);
        $ids = array_merge(array_column($page1['auctions'], 'id'), array_column($page2['auctions'], 'id'));
        self::assertSame($ids, array_unique($ids));

        $this->seedVariant('prod-4', 'var-4', 'Silver Tray');
        $liveId = $this->liveAuction(['product_id' => 'prod-4', 'variant_id' => 'var-4']);
        $service->cancelAuction($this->scope(), $liveId, 'error');
        try {
            $service->closeAuction($this->scope(), $liveId);
            self::fail('Expected closing a cancelled auction to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Cancelled', $e->getMessage());
        }
    }
}
