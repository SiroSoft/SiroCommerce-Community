<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\GiftCards\Extension as GiftCardsExtension;
use App\Extensions\Siro\GiftCards\GiftCardsService;
use App\Extensions\Siro\GiftCardsPro\Extension as GiftCardsProExtension;
use App\Extensions\Siro\GiftCardsPro\GiftCardsProService;
use App\Models\Extension;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Payment\Application\PaymentCommandService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Promotion\Application\GiftCreditService;
use App\Modules\Shared\Hooks\HookBus;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Gift Cards Pro (siro/gift-cards-pro).
 *
 * The happy paths live in ExtensionGiftCardsProTest; this file covers the
 * failure/edge branches: lifecycle gates, firstRow/select catches,
 * schedule healing, cancel-delivery failures, emit failures, bulk-issue
 * item failures, report liability by credit state, designs validation,
 * and the scope-400 / 422 controller paths. Tests only — production
 * code is untouched.
 */
final class ExtensionGiftCardsProCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    private ?string $packedZip = null;

    private CartService $carts;
    private CheckoutService $checkout;
    private QuoteService $quotes;

    /** @var array<string, string> */
    private array $originalEnv = [];

    private string $tempDir = '';

    private int $licenseCounter = 0;

    /** @var \OpenSSLAsymmetricKey */
    private mixed $privateKey;

    private const ENV_KEYS = [
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_LICENSE_PUBLIC_KEY_FILE',
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_STORE_FILE',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $container = Container::getInstance();
        $this->carts = $container->make(CartService::class);
        $this->checkout = $container->make(CheckoutService::class);
        $this->quotes = $container->make(QuoteService::class);
        class_exists(GiftCardsExtension::class);
        class_exists(GiftCardsProExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->sent = [];
        $sent = &$this->sent;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });

        // Pro license (AbandonedCartPro precedent): the lifecycle
        // service refuses to enable a license-required package without
        // a signed Pro license listing this extension id. A fresh RSA
        // keypair per test + a signed license file in a temp dir.
        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $_ENV)) {
                $env = $_ENV[$key];
                $this->originalEnv[$key] = is_scalar($env) ? (string) $env : '';
            }
            $this->setEnv($key, null);
        }
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-gift-pro-cov-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'Unable to generate RSA key pair for Pro tests');
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        $this->privateKey = $key;
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $details['key']);
        $this->activateLicense();

        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->resetMountedRoutes();
        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $this->originalEnv)) {
                $this->setEnv($key, $this->originalEnv[$key]);
            } else {
                $this->setEnv($key, null);
            }
        }
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
            @rmdir($this->tempDir);
        }
        if ($this->packedZip !== null && is_file($this->packedZip)) @unlink($this->packedZip);
        parent::tearDown();
    }

    private function activateLicense(): void
    {
        $now = time();
        $payload = [
            'license_id' => 'lic_gift_cards_pro',
            'customer_id' => 'cust_gift_cards_pro',
            'edition' => 'pro',
            'extensions' => ['siro/gift-cards-pro'],
            'features' => ['gift-cards.pro'],
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 3600),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 3600),
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now + 3600),
            'grace_days' => 30,
        ];
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        self::assertTrue(openssl_sign($canonical, $signature, $this->privateKey, OPENSSL_ALGO_SHA256));
        $license = json_encode(
            ['payload' => $payload, 'signature' => base64_encode($signature)],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $this->licenseCounter++;
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'active-' . $this->licenseCounter . '.json';
        self::assertNotFalse(file_put_contents($file, $license));
        $this->setEnv('EXTENSION_LICENSE_FILE', $file);
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key]);
            putenv($key);
            return;
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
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

    /** @return array{access: string, role: string, email: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'giftpro-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'giftpro', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role, 'email' => $email];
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
            'Idempotency-Key' => $idempotencyKey ?? ('giftpro-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => $idempotencyKey ?? ('giftpro-' . bin2hex(random_bytes(6))),
        ];
    }

    /**
     * Auth + Idempotency-Key but NO scope headers: every scope-guarded
     * controller method must answer 400 before touching the service.
     * @return array<string, string>
     */
    private function noScopeHeaders(?string $access = null): array
    {
        $headers = ['Idempotency-Key' => 'giftpro-noscope-' . bin2hex(random_bytes(6))];
        if ($access !== null) $headers['Authorization'] = 'Bearer ' . $access;
        return $headers;
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new GiftCardsExtension())->manifest()));
        $service->enable(GiftCardsExtension::id());
        $this->remountRoutes();
    }

    private function enablePro(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new GiftCardsProExtension())->manifest()));
        $service->enable(GiftCardsProExtension::id());
        $this->remountRoutes();
    }

    private function enableBoth(): void
    {
        $this->enableFree();
        $this->enablePro();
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

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function freePlugin(): GiftCardsService
    {
        return new GiftCardsService();
    }

    private function proPlugin(): GiftCardsProService
    {
        return new GiftCardsProService();
    }

    private function seedGiftProduct(string $productId, string $variantId, int $priceMinor, string $type = 'virtual'): void
    {
        Product::create([
            'id' => $productId, 'name' => 'Gift ' . $productId, 'slug' => 'gift-' . $productId,
            'type' => $type, 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web',
            'locale' => 'en', 'currency' => 'VND',
        ]);
        (new CartRepository())->createVariant(['id' => $variantId, 'product_id' => $productId, 'sku' => 'GC-' . $variantId, 'price_minor' => $priceMinor]);
        (new InventoryRepository())->setOnHand($variantId, 100, 'test');
    }

    /** @param list<string> $productIds */
    private function allowlist(array $productIds): void
    {
        $this->freePlugin()->saveSettings($this->scope(), ['product_ids' => $productIds]);
    }

    /**
     * Full PDP flow through the real endpoints: intent POST (public)
     * then the variant into the cart via CartService, quote, place.
     * @return array{order_id: string, line_id: string, cart_id: string, number: string, guest_token: string, payment_id: string, grand_total: int}
     */
    private function placeGiftCard(string $variantId, int $qty, string $key, string $email = 'buyer@example.com', string $recipientEmail = 'friend@example.com', string $message = 'Happy birthday!', ?string $customerId = null, ?string $deliverAt = null): array
    {
        $intentBody = [
            'variant_id' => $variantId, 'recipient_email' => $recipientEmail, 'message' => $message,
        ];
        if ($deliverAt !== null) $intentBody['deliver_at'] = $deliverAt;
        $intent = $this->call('POST', '/api/ext/siro/gift-cards/intents', $intentBody, $this->publicHeaders());
        self::assertContains($intent['status'], [200, 201], (string) json_encode($intent['json']));
        $cartId = (string) ($intent['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->carts->addLine($cartId, $variantId, $qty);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, $key, $email, null, ['store_id' => 'default', 'channel_id' => 'web'], null, $customerId);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        $lines = (new OrderRepository())->lines($orderId);
        self::assertNotSame([], $lines);
        $payments = (new OrderRepository())->payments($orderId);
        self::assertNotSame([], $payments);
        return [
            'order_id' => $orderId, 'line_id' => (string) ($lines[0]['id'] ?? ''),
            'cart_id' => $cartId, 'number' => (string) ($placed['number'] ?? ''),
            'guest_token' => (string) ($placed['guest_access_token'] ?? ''),
            'payment_id' => (string) ($payments[0]['id'] ?? ''),
            'grand_total' => (int) ($placed['grand_total_minor'] ?? 0),
        ];
    }

    private function capture(string $orderId, string $paymentId, int $amountMinor, string $key): void
    {
        /** @var PaymentCommandService $payments */
        $payments = Container::getInstance()->make(PaymentCommandService::class);
        $captured = $payments->execute($paymentId, 'capture', $amountMinor, 'VND', $key, ['order_id' => $orderId]);
        self::assertSame('captured', $captured['state'] ?? null, (string) json_encode($captured));
    }

    private function orderAdmin(): OrderAdminService
    {
        /** @var OrderAdminService $service */
        $service = Container::getInstance()->make(OrderAdminService::class);
        return $service;
    }

    /** @return list<array<string, mixed>> */
    private function giftRowsForOrder(string $orderId): array
    {
        return $this->rows('SELECT * FROM ext_gift_cards_orders WHERE order_id = ? ORDER BY unit_index ASC', [$orderId]);
    }

    /** @return array<string, mixed>|null */
    private function giftRowForOrder(string $orderId): ?array
    {
        $rows = $this->giftRowsForOrder($orderId);
        return $rows[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function deliveryRowsForOrder(string $orderId): array
    {
        return $this->rows(
            'SELECT d.* FROM ext_gift_cards_deliveries d JOIN ext_gift_cards_orders g ON g.id = d.gift_order_id WHERE g.order_id = ? ORDER BY d.created_at ASC',
            [$orderId]
        );
    }

    /** @return array<string, mixed>|null */
    private function creditRow(?string $creditId): ?array
    {
        if ($creditId === null || $creditId === '') return null;
        return $this->firstRow('SELECT * FROM gift_credits WHERE id = ?', [$creditId]);
    }

    /** @return array<string, mixed>|null */
    private function scheduleRowFor(string $giftOrderId): ?array
    {
        return $this->firstRow('SELECT * FROM ext_gift_cards_pro_schedules WHERE gift_order_id = ?', [$giftOrderId]);
    }

    /** @return string the customer-profile id for the member email */
    private function memberProfile(string $email, string $profileId): string
    {
        // Same split as the Free test: my-* reads resolve through the
        // customers profile row (customerForEmail); a users row alone
        // 404s. Insert before place() so the purchase row canonicalises
        // the auth user id to this profile id.
        Database::table('customers')->insert([
            'id' => $profileId, 'email' => $email, 'name' => 'Buyer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $profileId;
    }

    private function memberUserId(string $email): string
    {
        $rows = $this->rows('SELECT id FROM users WHERE email = ?', [$email]);
        self::assertNotSame([], $rows, 'The member user row must exist');
        $userId = (string) (int) ($rows[0]['id'] ?? 0);
        self::assertNotSame('', $userId, 'The member user id must not be empty');
        return $userId;
    }

    /**
     * Place + capture one gift card and return its Pro-relevant ids.
     * @return array{gift_order_id: string, credit_id: string, order_id: string}
     */
    private function issueGiftCard(string $tag, int $amountMinor = 100000): array
    {
        $this->seedGiftProduct('p-cov-' . $tag, 'v-cov-' . $tag, $amountMinor);
        $this->allowlist(['p-cov-' . $tag]);
        $placed = $this->placeGiftCard('v-cov-' . $tag, 1, 'cov-' . $tag . '-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'cov-' . $tag . '-cap-1');
        $giftRow = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($giftRow, 'The gift row must exist after capture');
        self::assertSame('issued', $giftRow['status'] ?? null);
        return [
            'gift_order_id' => (string) ($giftRow['id'] ?? ''),
            'credit_id' => (string) ($giftRow['credit_id'] ?? ''),
            'order_id' => $placed['order_id'],
        ];
    }

    /**
     * Place + capture a member gift card scheduled 3 days out.
     * @return array{gift_order_id: string, order_id: string}
     */
    private function placeScheduledGiftCard(string $tag, string $memberEmail, string $userId): array
    {
        $this->seedGiftProduct('p-cov-sch-' . $tag, 'v-cov-sch-' . $tag, 100000);
        $this->allowlist(['p-cov-sch-' . $tag]);
        $placed = $this->placeGiftCard(
            'v-cov-sch-' . $tag, 1, 'cov-sch-' . $tag . '-key-1',
            $memberEmail, 'friend@example.com', 'Hi', $userId,
            date('Y-m-d H:i:s', time() + 3 * 86400)
        );
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'cov-sch-' . $tag . '-cap-1');
        $giftRow = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($giftRow);
        $giftOrderId = (string) ($giftRow['id'] ?? '');
        self::assertNotNull($this->scheduleRowFor($giftOrderId), 'The schedule row must exist for a future deliver_at');
        return ['gift_order_id' => $giftOrderId, 'order_id' => $placed['order_id']];
    }

    // ------------------------------------------------------------ service

    public function testTablesPresentCatchReturnsDefaults(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_pro_settings');
        // The settings SELECT throws; tablesPresent catches and the
        // settings read falls back to defaults.
        self::assertSame(['max_schedule_days_ahead' => 365, 'bulk_max_recipients' => 100], $this->proPlugin()->settings($this->scope()));
    }

    public function testFreeTablesPresentCatchReturnsEmptyReport(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_orders');
        // The Free-orders SELECT throws; freeTablesPresent catches and
        // the report returns its all-zero shape.
        $report = $this->proPlugin()->report($this->scope());
        self::assertSame(0, $report['issued_count'] ?? null);
        self::assertSame(0, $report['issued_amount_minor'] ?? null);
        self::assertSame(0, $report['outstanding_liability_minor'] ?? null);
    }

    public function testIsLifecycleEnabledReturnsTrueWhenExtensionTableMissing(): void
    {
        $this->enableBoth();
        $this->dropTable('extensions');
        // Extension::find caches in the identity map; clear it so the
        // lookup really hits the (missing) table and throws.
        \Siro\Core\Model::clearIdentityMap();
        self::assertTrue($this->proPlugin()->isLifecycleEnabled());
    }

    public function testIsFreeEnabledStates(): void
    {
        // Free not installed at all: no row -> false.
        self::assertFalse($this->proPlugin()->isFreeEnabled());
        $this->enableBoth();
        // Free enabled: true.
        self::assertTrue($this->proPlugin()->isFreeEnabled());
        // The extensions lookup throws: the catch returns false.
        $this->dropTable('extensions');
        \Siro\Core\Model::clearIdentityMap();
        self::assertFalse($this->proPlugin()->isFreeEnabled());
    }

    public function testFirstRowFailureReturnsNull(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_pro_designs');
        // The designs SELECT throws; firstRow logs and returns null.
        self::assertNull($this->proPlugin()->designById('does-not-exist', 'default', 'web'));
    }

    public function testSaveSettingsInsertPath(): void
    {
        $this->enableBoth();
        Database::connection()->exec('DELETE FROM ext_gift_cards_pro_settings');
        $this->proPlugin()->saveSettings($this->scope(), ['max_schedule_days_ahead' => 30, 'bulk_max_recipients' => 5]);
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_pro_settings WHERE store_id = ? AND channel_id = ?', ['default', 'web']);
        self::assertNotNull($row);
        self::assertSame(30, (int) ($row['max_schedule_days_ahead'] ?? 0));
        self::assertSame(5, (int) ($row['bulk_max_recipients'] ?? 0));
    }

    public function testHealSchedulesSelectFailureIsSwallowed(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_pro_schedules');
        // The healing SELECT throws; healSchedules logs and returns.
        $this->proPlugin()->healSchedules($this->scope());
        self::assertFalse($this->tableExists('ext_gift_cards_pro_schedules'));
    }

    public function testMyScheduledSelectFailureReturnsEmpty(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_pro_schedules');
        // The heal inside myScheduled fails silently first, then the
        // listing SELECT throws and myScheduled returns [].
        self::assertSame([], $this->proPlugin()->myScheduled('cust-does-not-exist', $this->scope()));
    }

    public function testCancelDeliveryFailureIsLoggedNotThrown(): void
    {
        $this->enableBoth();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->memberProfile($member['email'], 'cust-cov-cancel-1');
        $placed = $this->placeScheduledGiftCard('cancel-1', $member['email'], $userId);
        $giftOrderId = $placed['gift_order_id'];
        // Remove the Free delivery row: cancelDelivery throws 'No pending
        // delivery found' — the schedule row is still the record that
        // matters, so the cancel succeeds and the failure is only logged.
        Database::execute('DELETE FROM ext_gift_cards_deliveries WHERE gift_order_id = ?', [$giftOrderId]);
        $this->proPlugin()->cancelForBuyer('cust-cov-cancel-1', $giftOrderId);
        self::assertSame('cancelled', ($this->scheduleRowFor($giftOrderId) ?? [])['status'] ?? null);
    }

    public function testCancelScheduleAdminEmitFailureIsSwallowed(): void
    {
        $this->enableBoth();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->memberProfile($member['email'], 'cust-cov-cancel-2');
        $placed = $this->placeScheduledGiftCard('cancel-2', $member['email'], $userId);
        $giftOrderId = $placed['gift_order_id'];
        // A listener that throws on the schedule-cancelled event: emit
        // propagates, cancelScheduleAdmin logs and still cancels.
        Event::on(GiftCardsProService::EVENT_SCHEDULE_CANCELLED, static function (): void {
            throw new \RuntimeException('listener boom for test');
        });
        $this->proPlugin()->cancelScheduleAdmin($giftOrderId);
        self::assertSame('cancelled', ($this->scheduleRowFor($giftOrderId) ?? [])['status'] ?? null);
    }

    public function testReconcileSentUpdateFailureIsSwallowed(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_deliveries');
        // The reconciliation UPDATE's subquery throws; reconcileSent logs
        // and returns.
        $this->proPlugin()->reconcileSent();
        self::assertFalse($this->tableExists('ext_gift_cards_deliveries'));
    }

    public function testMyPrintableSelectFailureReturnsEmpty(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_orders');
        self::assertSame([], $this->proPlugin()->myPrintable('cust-does-not-exist', $this->scope()));
    }

    public function testDesignsSelectFailureReturnsEmpty(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_pro_designs');
        self::assertSame([], $this->proPlugin()->designs($this->scope()));
    }

    public function testUpdateDesignLayoutValidation(): void
    {
        $this->enableBoth();
        $designId = $this->proPlugin()->createDesign($this->scope(), ['name' => 'Cov Design', 'layout' => 'classic']);
        try {
            $this->proPlugin()->updateDesign($this->scope(), $designId, ['layout' => 'bogus']);
            self::fail('Expected updateDesign to reject an invalid layout');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Invalid layout', $exception->getMessage());
        }
        $this->proPlugin()->updateDesign($this->scope(), $designId, ['layout' => 'minimal']);
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_pro_designs WHERE id = ?', [$designId]);
        self::assertSame('minimal', $row['layout'] ?? null);
    }

    public function testUpdateDesignDefaultBranchClearsOtherDefaults(): void
    {
        $this->enableBoth();
        $first = $this->proPlugin()->createDesign($this->scope(), ['name' => 'First Default', 'layout' => 'classic', 'is_default' => 1]);
        $second = $this->proPlugin()->createDesign($this->scope(), ['name' => 'Second', 'layout' => 'minimal', 'is_default' => 0]);
        self::assertSame(1, (int) ($this->firstRow('SELECT * FROM ext_gift_cards_pro_designs WHERE id = ?', [$first])['is_default'] ?? 0));
        $this->proPlugin()->updateDesign($this->scope(), $second, ['is_default' => 1]);
        self::assertSame(0, (int) ($this->firstRow('SELECT * FROM ext_gift_cards_pro_designs WHERE id = ?', [$first])['is_default'] ?? 1));
        self::assertSame(1, (int) ($this->firstRow('SELECT * FROM ext_gift_cards_pro_designs WHERE id = ?', [$second])['is_default'] ?? 0));
    }

    public function testBulkIssueItemFailureIsRecorded(): void
    {
        $this->enableBoth();
        $uploaded = $this->proPlugin()->bulkUpload($this->scope(), [
            ['recipient_name' => 'Alice', 'recipient_email' => 'alice@example.com', 'amount_minor' => 100000],
        ], 'cov.csv', 'admin@test.local', null);
        $bulkId = (string) ($uploaded['bulk_order_id'] ?? '');
        self::assertNotSame('', $bulkId);
        // Tighten the Free amount range AFTER upload: the item was valid
        // when uploaded, but issueAdminRow now rejects it.
        Database::connection()->exec("UPDATE ext_gift_cards_settings SET max_amount_minor = 50000 WHERE store_id = 'default' AND channel_id = 'web'");
        $result = $this->proPlugin()->bulkIssue($bulkId);
        self::assertSame(0, $result['issued'] ?? null);
        self::assertSame(1, $result['failed'] ?? null);
        $item = $this->firstRow('SELECT * FROM ext_gift_cards_pro_bulk_items WHERE bulk_order_id = ?', [$bulkId]);
        self::assertNotNull($item);
        self::assertSame('failed', $item['status'] ?? null);
        self::assertStringContainsString('outside the allowed', (string) ($item['last_error'] ?? ''));
        // The bulk order itself is marked failed (all items failed).
        $bulk = $this->firstRow('SELECT * FROM ext_gift_cards_pro_bulk_orders WHERE id = ?', [$bulkId]);
        self::assertSame('failed', $bulk['status'] ?? null);
    }

    public function testBulkIssueEmitFailureIsSwallowed(): void
    {
        $this->enableBoth();
        $uploaded = $this->proPlugin()->bulkUpload($this->scope(), [
            ['recipient_name' => 'Bob', 'recipient_email' => 'bob@example.com', 'amount_minor' => 100000],
        ], 'cov.csv', 'admin@test.local', null);
        $bulkId = (string) ($uploaded['bulk_order_id'] ?? '');
        self::assertNotSame('', $bulkId);
        // A listener that throws on the bulk-issued event: emit propagates,
        // bulkIssue logs and still returns its counts.
        Event::on(GiftCardsProService::EVENT_BULK_ISSUED, static function (): void {
            throw new \RuntimeException('listener boom for test');
        });
        $result = $this->proPlugin()->bulkIssue($bulkId);
        self::assertSame(1, $result['issued'] ?? null);
        self::assertSame(0, $result['failed'] ?? null);
        self::assertSame('issued', ($this->firstRow('SELECT * FROM ext_gift_cards_pro_bulk_items WHERE bulk_order_id = ?', [$bulkId]) ?? [])['status'] ?? null);
    }

    public function testRefreshBulkCountsUpdateFailureIsSwallowed(): void
    {
        $this->enableBoth();
        $uploaded = $this->proPlugin()->bulkUpload($this->scope(), [
            ['recipient_name' => 'Carol', 'recipient_email' => 'carol@example.com', 'amount_minor' => 100000],
        ], 'cov.csv', 'admin@test.local', null);
        $bulkId = (string) ($uploaded['bulk_order_id'] ?? '');
        self::assertNotSame('', $bulkId);
        // A BEFORE UPDATE trigger that aborts the bulk-orders count
        // refresh: the item still issues, the refresh logs and continues.
        Database::connection()->exec("CREATE TRIGGER giftpro_bulk_orders_update_fail_test BEFORE UPDATE ON ext_gift_cards_pro_bulk_orders BEGIN SELECT RAISE(ABORT, 'bulk orders update blocked for test'); END;");
        try {
            $result = $this->proPlugin()->bulkIssue($bulkId);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS giftpro_bulk_orders_update_fail_test');
        }
        self::assertSame(1, $result['issued'] ?? null);
        self::assertSame(0, $result['failed'] ?? null);
        self::assertSame('issued', ($this->firstRow('SELECT * FROM ext_gift_cards_pro_bulk_items WHERE bulk_order_id = ?', [$bulkId]) ?? [])['status'] ?? null);
        // The counts refresh never landed: the order is still 'draft'.
        self::assertSame('draft', ($this->firstRow('SELECT * FROM ext_gift_cards_pro_bulk_orders WHERE id = ?', [$bulkId]) ?? [])['status'] ?? null);
    }

    public function testBulkOrdersListsAndSelectFailureReturnsEmpty(): void
    {
        $this->enableBoth();
        $uploaded = $this->proPlugin()->bulkUpload($this->scope(), [
            ['recipient_name' => 'Dave', 'recipient_email' => 'dave@example.com', 'amount_minor' => 100000],
        ], 'cov.csv', 'admin@test.local', null);
        $bulkId = (string) ($uploaded['bulk_order_id'] ?? '');
        self::assertNotSame('', $bulkId);
        $orders = $this->proPlugin()->bulkOrders($this->scope());
        self::assertCount(1, $orders);
        self::assertSame($bulkId, $orders[0]['id'] ?? null);
        $this->dropTable('ext_gift_cards_pro_bulk_orders');
        self::assertSame([], $this->proPlugin()->bulkOrders($this->scope()));
    }

    public function testBulkItemsSelectFailureReturnsEmpty(): void
    {
        $this->enableBoth();
        $uploaded = $this->proPlugin()->bulkUpload($this->scope(), [
            ['recipient_name' => 'Erin', 'recipient_email' => 'erin@example.com', 'amount_minor' => 100000],
        ], 'cov.csv', 'admin@test.local', null);
        $bulkId = (string) ($uploaded['bulk_order_id'] ?? '');
        self::assertNotSame('', $bulkId);
        self::assertCount(1, $this->proPlugin()->bulkItems($bulkId));
        $this->dropTable('ext_gift_cards_pro_bulk_items');
        self::assertSame([], $this->proPlugin()->bulkItems($bulkId));
    }

    public function testReportLiabilityByCreditState(): void
    {
        $this->enableBoth();
        $active = $this->issueGiftCard('rep-active');
        $spent = $this->issueGiftCard('rep-spent');
        $expired = $this->issueGiftCard('rep-expired');
        $credits = new GiftCreditService();
        // Fully redeem the second card: balance 0, state 'exhausted'.
        $redeemed = $credits->redeem($spent['credit_id'], '', 100000, 'VND', 'cov-redeem-spent');
        self::assertSame('exhausted', $redeemed['state'] ?? null);
        // Expire the third card through the real API.
        $expiredCredit = $credits->expire($expired['credit_id'], 'cov-expire-expired');
        self::assertSame('expired', $expiredCredit['state'] ?? null);
        $report = $this->proPlugin()->report($this->scope());
        self::assertSame(3, $report['issued_count'] ?? null);
        self::assertSame(300000, $report['issued_amount_minor'] ?? null);
        self::assertSame(100000, $report['outstanding_liability_minor'] ?? null, 'Only the active card still holds a balance');
        self::assertSame(1, $report['redeemed_count'] ?? null);
        self::assertSame(100000, $report['redeemed_amount_minor'] ?? null);
        self::assertSame(1, $report['expired_count'] ?? null);
        self::assertNotSame('', $active['gift_order_id']);
    }

    public function testReportLiabilityFailureIsSwallowed(): void
    {
        $this->enableBoth();
        $issued = $this->issueGiftCard('rep-nocredit');
        // Drop the credit_id COLUMN (not the table): the earlier count
        // queries still work, but the liability SELECT — the only read of
        // credit_id — throws. The report must log it and still return the
        // issued counts with zero liability. (Dropping the gift_credits
        // table does NOT trigger this: GiftCreditService::balance swallows
        // lookup failures and returns null.)
        Database::connection()->exec('ALTER TABLE ext_gift_cards_orders DROP COLUMN credit_id');
        $report = $this->proPlugin()->report($this->scope());
        self::assertSame(1, $report['issued_count'] ?? null);
        self::assertSame(0, $report['outstanding_liability_minor'] ?? null);
        self::assertNotSame('', $issued['gift_order_id']);
    }

    public function testSchedulesTableSelectFailureReturnsEmpty(): void
    {
        $this->enableBoth();
        $this->dropTable('ext_gift_cards_pro_schedules');
        // heal + reconcile fail silently first, then the listing SELECT
        // throws and schedulesTable returns [].
        self::assertSame([], $this->proPlugin()->schedulesTable($this->scope()));
    }

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new GiftCardsProExtension())->config();
        self::assertSame(true, $config['enabled'] ?? null);
        self::assertSame(365, $config['max_schedule_days_ahead'] ?? null);
        self::assertSame(100, $config['bulk_max_recipients'] ?? null);
    }

    public function testBootSeedFailureIsBestEffort(): void
    {
        $this->enableBoth();
        Database::connection()->exec('DELETE FROM ext_gift_cards_pro_settings');
        // A BEFORE INSERT trigger that aborts the seed write: boot's
        // seedSettings throws, boot catches it and reads fall back to
        // defaults.
        Database::connection()->exec("CREATE TRIGGER giftpro_settings_fail_test BEFORE INSERT ON ext_gift_cards_pro_settings BEGIN SELECT RAISE(ABORT, 'settings insert blocked for test'); END;");
        try {
            (new GiftCardsProExtension())->boot();
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS giftpro_settings_fail_test');
        }
        self::assertSame([], $this->rows('SELECT * FROM ext_gift_cards_pro_settings'));
        self::assertSame(365, $this->proPlugin()->settings($this->scope())['max_schedule_days_ahead'] ?? null);
    }

    // ------------------------------------------------------------ controller

    public function testScopeMissingReturns400ForScopeGuardedEndpoints(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $member = $this->token('viewer');
        $this->memberProfile($member['email'], 'cust-cov-scope-400');
        $noScopeAdmin = $this->noScopeHeaders($admin['access']);
        $noScopeMember = $this->noScopeHeaders($member['access']);
        $noScopePublic = $this->noScopeHeaders();
        $future = date('Y-m-d H:i:s', time() + 86400);
        // [method, path, body, headers] — every scope-guarded endpoint must
        // answer 400 before the service is touched.
        $cases = [
            ['GET', '/api/ext/siro/gift-cards-pro/status', [], $noScopePublic],
            ['GET', '/api/ext/siro/gift-cards-pro/my-scheduled', [], $noScopeMember],
            ['GET', '/api/ext/siro/gift-cards-pro/my-printable', [], $noScopeMember],
            ['POST', '/api/ext/siro/gift-cards-pro/my-scheduled/gift-x/schedule', ['deliver_at' => $future], $noScopeMember],
            ['GET', '/api/ext/siro/gift-cards-pro/admin/report', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/gift-cards-pro/admin/schedules', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/gift-cards-pro/admin/designs', [], $noScopeAdmin],
            ['POST', '/api/ext/siro/gift-cards-pro/admin/designs', ['name' => 'Cov'], $noScopeAdmin],
            ['PUT', '/api/ext/siro/gift-cards-pro/admin/designs/d-x', ['name' => 'Cov 2'], $noScopeAdmin],
            ['DELETE', '/api/ext/siro/gift-cards-pro/admin/designs/d-x', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/gift-cards-pro/admin/bulk', [], $noScopeAdmin],
            ['POST', '/api/ext/siro/gift-cards-pro/admin/bulk', ['rows' => [['recipient_email' => 'a@example.com', 'amount_minor' => 100000]]], $noScopeAdmin],
            ['GET', '/api/ext/siro/gift-cards-pro/admin/settings', [], $noScopeAdmin],
            ['PUT', '/api/ext/siro/gift-cards-pro/admin/settings', ['max_schedule_days_ahead' => 30], $noScopeAdmin],
        ];
        foreach ($cases as [$method, $path, $body, $headers]) {
            $res = $this->call($method, $path, $body, $headers);
            self::assertSame(400, $res['status'], $method . ' ' . $path . ' should be 400 without scope headers: ' . (string) json_encode($res['json']));
        }
    }

    public function testAccountCustomerFailureReturns404(): void
    {
        $this->enableBoth();
        $member = $this->token('viewer');
        // The customer lookup reads the customers table: with it gone the
        // controller must answer 404, not 500.
        $this->dropTable('customers');
        $res = $this->call('GET', '/api/ext/siro/gift-cards-pro/my-scheduled', [], $this->headers($member['access']));
        self::assertSame(404, $res['status']);
    }

    public function testCancelScheduleUnknownReturns422(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $res = $this->call('POST', '/api/ext/siro/gift-cards-pro/admin/schedules/does-not-exist/cancel', [], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('No scheduled delivery', (string) json_encode($res['json']));
    }

    public function testUpdateDesignUnknownReturns422(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $res = $this->call('PUT', '/api/ext/siro/gift-cards-pro/admin/designs/does-not-exist', ['name' => 'Cov'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('Design not found', (string) json_encode($res['json']));
    }

    public function testBulkOrdersViaHttp(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $uploaded = $this->proPlugin()->bulkUpload($this->scope(), [
            ['recipient_name' => 'Frank', 'recipient_email' => 'frank@example.com', 'amount_minor' => 100000],
        ], 'cov.csv', 'admin@test.local', null);
        $bulkId = (string) ($uploaded['bulk_order_id'] ?? '');
        self::assertNotSame('', $bulkId);
        $res = $this->call('GET', '/api/ext/siro/gift-cards-pro/admin/bulk', [], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        $orders = $res['json']['data']['bulk_orders'] ?? [];
        self::assertCount(1, $orders);
        self::assertSame($bulkId, $orders[0]['id'] ?? null);
    }

    public function testBulkIssueUnknownReturns422(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $res = $this->call('POST', '/api/ext/siro/gift-cards-pro/admin/bulk/does-not-exist/issue', [], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('Bulk order not found', (string) json_encode($res['json']));
    }

    public function testBulkRetryUnknownReturns422(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $res = $this->call('POST', '/api/ext/siro/gift-cards-pro/admin/bulk/does-not-exist/retry', [], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('Bulk order not found', (string) json_encode($res['json']));
    }

    public function testSaveSettingsNotInstalledReturns422(): void
    {
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->dropTable('ext_gift_cards_pro_settings');
        $res = $this->call('PUT', '/api/ext/siro/gift-cards-pro/admin/settings', ['max_schedule_days_ahead' => 30], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('not installed', (string) json_encode($res['json']));
    }
}
