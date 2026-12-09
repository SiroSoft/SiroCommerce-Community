<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\CustomerWallet\CustomerWalletService;
use App\Extensions\Siro\CustomerWallet\Extension as CustomerWalletExtension;
use App\Models\Customer;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\CheckoutTenderRegistry;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/customer-wallet money tests: append-only ledger, atomic
 * anti-overdraft debit, idempotency replay/conflict, full + partial
 * checkout tender inside the order transaction, proportional refund
 * return, cancel return, currency mismatch, cross-customer authz,
 * admin permission + reason, ledger reconciliation.
 */
final class ExtensionCustomerWalletTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private CartService $carts;
    private CheckoutService $checkout;
    private ?string $variantId = null;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $container = Container::getInstance();
        $this->carts = $container->make(CartService::class);
        $this->checkout = $container->make(CheckoutService::class);
        class_exists(CustomerWalletExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        CheckoutTenderRegistry::reset();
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
        CheckoutTenderRegistry::reset();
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

    /** @return array{access: string, email: string} */
    private function tokenFor(string $email, string $role = 'viewer'): array
    {
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'Wallet Test', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'email' => $email];
    }

    /** @return array<string, string> */
    private function headers(string $access, ?string $key = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $key ?? ('wallet-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'wallet-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(bool $settingsEnabled = true): CustomerWalletService
    {
        $lifecycle = new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
        $lifecycle->discover();
        $lifecycle->install(ExtensionManifest::fromArray((new CustomerWalletExtension())->manifest()));
        $lifecycle->enable(CustomerWalletExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
        $service = new CustomerWalletService();
        if ($settingsEnabled) {
            $service->saveSettings($this->scope(), ['enabled' => true, 'allow_partial' => true]);
        }
        return $service;
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function seedCustomer(string $email): string
    {
        $id = Ids::new();
        Customer::create(['id' => $id, 'email' => $email, 'name' => 'Wallet Test', 'created_at' => date('Y-m-d H:i:s')]);
        return $id;
    }

    private function variantId(int $priceMinor = 100000): string
    {
        if ($this->variantId !== null) {
            return $this->variantId;
        }
        $productId = Ids::new();
        $this->variantId = Ids::new();
        Product::create([
            'id' => $productId, 'name' => 'Widget ' . $productId, 'slug' => 'widget-' . $productId,
            'type' => 'simple', 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web',
            'locale' => 'en', 'currency' => 'VND',
        ]);
        (new CartRepository())->createVariant([
            'id' => $this->variantId, 'product_id' => $productId,
            'sku' => 'CW-' . $this->variantId, 'price_minor' => $priceMinor,
        ]);
        (new InventoryRepository())->setOnHand($this->variantId, 100, 'test');
        return $this->variantId;
    }

    /** @return array{cart_id: string, cart_token: string} */
    private function openCart(string $currency = 'VND'): array
    {
        $cart = $this->carts->open(null, $currency);
        $cartId = (string) ($cart['id'] ?? '');
        $this->carts->addLine($cartId, $this->variantId(), 1);
        return ['cart_id' => $cartId, 'cart_token' => (string) ($cart['access_token'] ?? '')];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    private function ledgerSum(string $customerId): int
    {
        $rows = $this->rows(
            'SELECT COALESCE(SUM(delta_minor), 0) AS total FROM ext_customer_wallet_entries WHERE customer_id = ?',
            [$customerId]
        );
        return (int) ($rows[0]['total'] ?? 0);
    }

    // ------------------------------------------------------------ manifest

    public function testManifestAndMigrationDeclareWallet(): void
    {
        self::assertContains(CustomerWalletExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new CustomerWalletExtension())->manifest();
        self::assertSame('siro/customer-wallet', $manifest['id']);
        self::assertSame(['customer-wallet:read', 'customer-wallet:manage'], $manifest['capabilities']);
        self::assertSame(['customer-wallet:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261207140001_create_ext_customer_wallet.php', $manifest['migrations'][0]);
        self::assertSame(['my-account', 'checkout'], $manifest['slots']['storefront']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/CustomerWallet/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/customer-wallet', $package['id'] ?? null);
        self::assertSame(['my-account', 'checkout'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach ([
            'ext_customer_wallet_settings', 'ext_customer_wallets',
            'ext_customer_wallet_entries', 'ext_customer_wallet_tenders',
        ] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    // ------------------------------------------------------------ ledger core

    public function testAdminCreditAdjustAndLedgerBalance(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('ledger@test.local');

        $entry = $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'credit-1', 'admin@test.local', 'Welcome top-up');
        self::assertSame(200000, $entry['delta_minor']);
        self::assertSame(200000, $entry['balance_after_minor']);
        self::assertSame('topup_admin', $entry['kind']);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));

        $adjust = $service->adminAdjust($this->scope(), $customer, 'VND', -50000, 'adjust-1', 'admin@test.local', 'Correction');
        self::assertSame(150000, $adjust['balance_after_minor']);
        self::assertSame($service->balance($this->scope(), $customer, 'VND'), $this->ledgerSum($customer));

        // Reason is mandatory for staff money creation/removal.
        try {
            $service->adminCredit($this->scope(), $customer, 'VND', 1000, 'credit-noreason', 'admin@test.local', '  ');
            self::fail('credit without reason must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('reason', $exception->getMessage());
        }

        // Overdrawing adjustment is refused, never clamped.
        try {
            $service->adminAdjust($this->scope(), $customer, 'VND', -150001, 'adjust-over', 'admin@test.local', 'Too much');
            self::fail('overdrawing adjustment must throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Insufficient', $exception->getMessage());
        }
        self::assertSame(150000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(150000, $this->ledgerSum($customer));
    }

    public function testIdempotencyReplayAndConflict(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('idem@test.local');

        $first = $service->adminCredit($this->scope(), $customer, 'VND', 80000, 'same-key', 'admin@test.local', 'Top-up');
        $replay = $service->adminCredit($this->scope(), $customer, 'VND', 80000, 'same-key', 'admin@test.local', 'Top-up');
        self::assertSame($first['id'], $replay['id']);
        self::assertSame(80000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertCount(1, $this->rows('SELECT * FROM ext_customer_wallet_entries WHERE customer_id = ?', [$customer]));

        // Same key, different movement = conflict, no money moves.
        try {
            $service->adminCredit($this->scope(), $customer, 'VND', 90000, 'same-key', 'admin@test.local', 'Top-up');
            self::fail('conflicting idempotency key must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('different wallet movement', $exception->getMessage());
        }
        self::assertSame(80000, $service->balance($this->scope(), $customer, 'VND'));
    }

    public function testConcurrentDebitsCannotOverdraw(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('race@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 100000, 'race-credit', 'admin@test.local', 'Seed');

        // Two debits of 70000 against 100000: exactly one may succeed.
        // The conditional UPDATE is the atomic guard; run both through
        // the service and prove the loser is refused with balance and
        // ledger intact (never negative, never double-spent).
        $results = [];
        foreach (['race-debit-a', 'race-debit-b'] as $key) {
            try {
                $service->move(
                    $this->scope(), $customer, 'VND', -70000,
                    CustomerWalletService::KIND_ADJUSTMENT, $key, 'admin', 'admin@test.local', 'Race debit', null, null
                );
                $results[] = 'ok';
            } catch (\RuntimeException) {
                $results[] = 'refused';
            }
        }
        sort($results);
        self::assertSame(['ok', 'refused'], $results);
        self::assertSame(30000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(30000, $this->ledgerSum($customer));

        // Raw two-connection interleave on the same guard statement the
        // service uses: connection A debits inside an open transaction,
        // connection B's identical conditional debit must affect zero
        // rows once A commits (funds already gone).
        $walletRows = $this->rows('SELECT * FROM ext_customer_wallets WHERE customer_id = ?', [$customer]);
        $walletId = (string) $walletRows[0]['id'];
        $pdo = Database::connection();
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $dsn = null;
            foreach ($this->rows('PRAGMA database_list') as $db) {
                if (($db['name'] ?? '') === 'main' && is_string($db['file'] ?? null) && $db['file'] !== '') {
                    $dsn = 'sqlite:' . $db['file'];
                }
            }
            if ($dsn !== null) {
                $a = new \PDO($dsn);
                $b = new \PDO($dsn);
                $b->exec('PRAGMA busy_timeout = 5000');
                $guard = 'UPDATE ext_customer_wallets SET balance_minor = balance_minor - 30000 WHERE id = ? AND balance_minor >= 30000';
                $a->beginTransaction();
                $stmtA = $a->prepare($guard);
                $stmtA->execute([$walletId]);
                self::assertSame(1, $stmtA->rowCount());
                $a->commit();
                $stmtB = $b->prepare($guard);
                $stmtB->execute([$walletId]);
                self::assertSame(0, $stmtB->rowCount(), 'second racing debit must affect zero rows');
                // Restore the balance the raw probe consumed.
                $restore = $b->prepare('UPDATE ext_customer_wallets SET balance_minor = balance_minor + 30000 WHERE id = ?');
                $restore->execute([$walletId]);
            }
        }
        self::assertSame(30000, $service->balance($this->scope(), $customer, 'VND'));
    }

    public function testCurrencySeparationAndMismatch(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('currency@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 100000, 'cur-vnd', 'admin@test.local', 'VND seed');
        $service->adminCredit($this->scope(), $customer, 'USD', 5000, 'cur-usd', 'admin@test.local', 'USD seed');
        self::assertSame(100000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(5000, $service->balance($this->scope(), $customer, 'USD'));
        self::assertSame(0, $service->balance($this->scope(), $customer, 'EUR'));

        // Selecting wallet money for a cart in another currency: the
        // cart currency decides; a VND-only balance cannot fund USD.
        $usdOnly = $this->seedCustomer('usd-only@test.local');
        $service->adminCredit($this->scope(), $usdOnly, 'USD', 5000, 'cur-usd-only', 'admin@test.local', 'USD seed');
        $cart = $this->openCart('VND');
        try {
            $service->selectTender($this->scope(), $usdOnly, $cart['cart_id'], $cart['cart_token'], 1000);
            self::fail('currency mismatch selection must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('empty for this currency', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ checkout tender

    public function testPartialWalletPaymentAtCheckout(): void
    {
        $service = $this->enablePlugin();
        $email = 'partial@test.local';
        $customer = $this->seedCustomer($email);
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'partial-seed', 'admin@test.local', 'Seed');

        $cart = $this->openCart();
        $selection = $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 40000);
        self::assertSame(40000, $selection['selected_minor']);
        self::assertSame(200000, $selection['balance_minor']);
        // Nothing debited before place.
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));

        $placed = $this->checkout->place(
            $cart['cart_id'],
            'wallet-partial-' . bin2hex(random_bytes(6)),
            null,
            null,
            ['store_id' => 'default', 'channel_id' => 'web'],
            'cod',
            $customer
        );
        self::assertSame(60000, (int) ($placed['grand_total_minor'] ?? -1), (string) json_encode($placed));
        self::assertSame(40000, (int) ($placed['tender_discount_minor'] ?? -1));
        self::assertSame(160000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(160000, $this->ledgerSum($customer));

        $tenders = $this->rows('SELECT * FROM ext_customer_wallet_tenders WHERE order_id = ?', [(string) $placed['id']]);
        self::assertCount(1, $tenders);
        self::assertSame('applied', $tenders[0]['state']);
        self::assertSame(40000, (int) $tenders[0]['applied_minor']);
    }

    public function testFullWalletPaymentAtCheckout(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('full@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 500000, 'full-seed', 'admin@test.local', 'Seed');

        $cart = $this->openCart();
        // Select more than the amount due: applied is capped to the due.
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 500000);
        $placed = $this->checkout->place(
            $cart['cart_id'],
            'wallet-full-' . bin2hex(random_bytes(6)),
            null,
            null,
            ['store_id' => 'default', 'channel_id' => 'web'],
            'cod',
            $customer
        );
        self::assertSame(0, (int) ($placed['grand_total_minor'] ?? -1), (string) json_encode($placed));
        self::assertSame(100000, (int) ($placed['tender_discount_minor'] ?? -1));
        self::assertSame(400000, $service->balance($this->scope(), $customer, 'VND'));
    }

    public function testPlaceReplayDoesNotDebitTwice(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('replay@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'replay-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 30000);

        $key = 'wallet-replay-' . bin2hex(random_bytes(6));
        $placed = $this->checkout->place($cart['cart_id'], $key, null, null, ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer);
        $again = $this->checkout->place($cart['cart_id'], $key, null, null, ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer);
        self::assertSame($placed['id'], $again['id']);
        self::assertSame(170000, $service->balance($this->scope(), $customer, 'VND'));
        $debits = $this->rows(
            'SELECT * FROM ext_customer_wallet_entries WHERE customer_id = ? AND kind = ?',
            [$customer, CustomerWalletService::KIND_ORDER_PAYMENT]
        );
        self::assertCount(1, $debits);
    }

    public function testTenderRefusedForAnotherCustomer(): void
    {
        $service = $this->enablePlugin();
        $owner = $this->seedCustomer('owner@test.local');
        $other = $this->seedCustomer('other@test.local');
        $service->adminCredit($this->scope(), $owner, 'VND', 200000, 'owner-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $owner, $cart['cart_id'], $cart['cart_token'], 30000);

        // A different member placing the same cart cannot spend the
        // owner's wallet; the place fails and no money moves.
        try {
            $this->checkout->place(
                $cart['cart_id'],
                'wallet-cross-' . bin2hex(random_bytes(6)),
                null,
                null,
                ['store_id' => 'default', 'channel_id' => 'web'],
                'cod',
                $other
            );
            self::fail('cross-customer tender must throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('another customer', $exception->getMessage());
        }
        self::assertSame(200000, $service->balance($this->scope(), $owner, 'VND'));
    }

    // ------------------------------------------------------------ refund / cancel

    public function testRefundReturnsWalletPortionProportionally(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('refund@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'refund-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 40000);
        $placed = $this->checkout->place(
            $cart['cart_id'], 'wallet-refund-' . bin2hex(random_bytes(6)), null, null,
            ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
        );
        $orderId = (string) $placed['id'];
        self::assertSame(60000, (int) $placed['grand_total_minor']);
        self::assertSame(160000, $service->balance($this->scope(), $customer, 'VND'));

        /** @var OrderAdminService $orderAdmin */
        $orderAdmin = Container::getInstance()->make(OrderAdminService::class);
        // Capture the COD payment so it can be refunded.
        $orderAdmin->transition($orderId, 'paid', 'test-admin', 'captured');

        // Refund half the amount due (30000 of 60000): half the wallet
        // tender (20000 of 40000) comes back.
        $orderAdmin->refund($orderId, 30000, 'test-admin', 'partial refund', 'refund-key-1-' . bin2hex(random_bytes(4)));
        self::assertSame(180000, $service->balance($this->scope(), $customer, 'VND'));

        // Refund the rest: the remaining wallet tender returns too.
        $orderAdmin->refund($orderId, 30000, 'test-admin', 'rest refund', 'refund-key-2-' . bin2hex(random_bytes(4)));
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(200000, $this->ledgerSum($customer));

        // Replayed signals return nothing more.
        $service->onOrderRefunded(['order_id' => $orderId, 'amount_minor' => 60000]);
        $service->onOrderTransitioned(['order_id' => $orderId, 'from' => 'partially_refunded', 'to' => 'refunded']);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
    }

    public function testCancelReturnsFullWalletTender(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('cancel@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'cancel-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 100000);
        $placed = $this->checkout->place(
            $cart['cart_id'], 'wallet-cancel-' . bin2hex(random_bytes(6)), null, null,
            ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
        );
        self::assertSame(100000, $service->balance($this->scope(), $customer, 'VND'));

        /** @var OrderAdminService $orderAdmin */
        $orderAdmin = Container::getInstance()->make(OrderAdminService::class);
        $orderAdmin->transition((string) $placed['id'], 'cancelled', 'test-admin', 'customer cancelled');
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(200000, $this->ledgerSum($customer));
    }

    public function testRollbackAndDuplicateRefundSignalsReturnExactlyOnce(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('rollback@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'rollback-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 40000);
        $placed = $this->checkout->place(
            $cart['cart_id'], 'wallet-rollback-' . bin2hex(random_bytes(6)), null, null,
            ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
        );
        $orderId = (string) $placed['id'];
        self::assertSame(160000, $service->balance($this->scope(), $customer, 'VND'));

        // Authorization-failure rollback, replayed with a DIFFERENT
        // place key: the tender claim, not the key, gates the credit.
        $service->rollbackTender(['order_id' => $orderId, 'idempotency_key' => 'place-a']);
        $service->rollbackTender(['order_id' => $orderId, 'idempotency_key' => 'place-b']);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(200000, $this->ledgerSum($customer));
        $rollbacks = $this->rows(
            "SELECT * FROM ext_customer_wallet_entries WHERE customer_id = ? AND kind = 'tender_rollback'",
            [$customer]
        );
        self::assertCount(1, $rollbacks);
    }

    // ------------------------------------------------------------ HTTP authz

    public function testHttpAuthzAndCustomerIsolation(): void
    {
        $service = $this->enablePlugin();
        $aliceEmail = 'alice-' . bin2hex(random_bytes(4)) . '@test.local';
        $bobEmail = 'bob-' . bin2hex(random_bytes(4)) . '@test.local';
        $alice = $this->seedCustomer($aliceEmail);
        $bob = $this->seedCustomer($bobEmail);
        $service->adminCredit($this->scope(), $alice, 'VND', 123000, 'alice-seed', 'admin@test.local', 'Seed');
        $service->adminCredit($this->scope(), $bob, 'VND', 45000, 'bob-seed', 'admin@test.local', 'Seed');

        // Anonymous cannot read a wallet.
        $anon = $this->call('GET', '/api/ext/siro/customer-wallet/wallet', [], $this->scopeHeaders());
        self::assertSame(401, $anon['status']);

        // Alice sees only her own balance; Bob only his.
        $aliceToken = $this->tokenFor($aliceEmail);
        $mine = $this->call('GET', '/api/ext/siro/customer-wallet/wallet', [], $this->headers($aliceToken['access']));
        self::assertSame(200, $mine['status'], (string) json_encode($mine['json']));
        self::assertSame(123000, $mine['json']['data']['wallets'][0]['balance_minor']);
        self::assertSame($alice, $mine['json']['data']['wallets'][0]['customer_id']);

        $bobToken = $this->tokenFor($bobEmail);
        $his = $this->call('GET', '/api/ext/siro/customer-wallet/wallet', [], $this->headers($bobToken['access']));
        self::assertSame(45000, $his['json']['data']['wallets'][0]['balance_minor']);

        // A customer cannot select against a cart claimed by another
        // customer, and cannot read that selection.
        $cart = $this->openCart();
        $select = $this->call('POST', '/api/ext/siro/customer-wallet/select', [
            'cart_id' => $cart['cart_id'], 'amount_minor' => 10000,
        ], $this->headers($aliceToken['access']) + ['X-Cart-Token' => $cart['cart_token']]);
        self::assertSame(200, $select['status'], (string) json_encode($select['json']));

        $bobSelect = $this->call('POST', '/api/ext/siro/customer-wallet/select', [
            'cart_id' => $cart['cart_id'], 'amount_minor' => 10000,
        ], $this->headers($bobToken['access']) + ['X-Cart-Token' => $cart['cart_token']]);
        self::assertSame(422, $bobSelect['status'], (string) json_encode($bobSelect['json']));

        // Top-up refuses honestly instead of faking a credit.
        $topup = $this->call('POST', '/api/ext/siro/customer-wallet/topup', [
            'amount_minor' => 100000, 'currency' => 'VND',
        ], $this->headers($aliceToken['access']));
        self::assertSame(422, $topup['status']);
        self::assertSame(123000, $service->balance($this->scope(), $alice, 'VND'));
    }

    public function testHttpAdminPermissionAndMoneyEndpoints(): void
    {
        $this->enablePlugin();
        $customer = $this->seedCustomer('http-admin@test.local');

        $viewer = $this->tokenFor('viewer-' . bin2hex(random_bytes(4)) . '@test.local', 'viewer');
        $denied = $this->call('GET', '/api/ext/siro/customer-wallet/admin/wallets', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $deniedCredit = $this->call('POST', '/api/ext/siro/customer-wallet/admin/credit', [
            'customer_id' => $customer, 'currency' => 'VND', 'amount_minor' => 1000, 'reason' => 'x',
        ], $this->headers($viewer['access']));
        self::assertSame(403, $deniedCredit['status']);

        $admin = $this->tokenFor('admin-' . bin2hex(random_bytes(4)) . '@test.local', 'admin');
        $credit = $this->call('POST', '/api/ext/siro/customer-wallet/admin/credit', [
            'customer_id' => $customer, 'currency' => 'VND', 'amount_minor' => 77000, 'reason' => 'Goodwill',
        ], $this->headers($admin['access'], 'http-credit-1'));
        self::assertSame(201, $credit['status'], (string) json_encode($credit['json']));
        self::assertSame(77000, $credit['json']['data']['balance_after_minor']);

        // Replay with the same key returns the same entry, no double credit.
        $replay = $this->call('POST', '/api/ext/siro/customer-wallet/admin/credit', [
            'customer_id' => $customer, 'currency' => 'VND', 'amount_minor' => 77000, 'reason' => 'Goodwill',
        ], $this->headers($admin['access'], 'http-credit-1'));
        self::assertSame($credit['json']['data']['id'], $replay['json']['data']['id']);

        $overview = $this->call('GET', '/api/ext/siro/customer-wallet/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overview['status']);
        self::assertSame(77000, $overview['json']['data']['totals'][0]['liability_minor']);

        $wallets = $this->call('GET', '/api/ext/siro/customer-wallet/admin/wallets', [], $this->headers($admin['access']));
        self::assertSame(200, $wallets['status']);
        $walletId = $wallets['json']['data']['wallets'][0]['id'];
        $detail = $this->call('GET', '/api/ext/siro/customer-wallet/admin/wallets/' . $walletId, [], $this->headers($admin['access']));
        self::assertSame(200, $detail['status'], (string) json_encode($detail['json']));
        self::assertTrue($detail['json']['data']['balanced']);
        self::assertSame(77000, $detail['json']['data']['ledger_sum_minor']);
    }

    public function testCreditMustBePositiveAndCustomerMustExist(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('positive@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 100000, 'pos-seed', 'admin@test.local', 'Seed');

        // A negative "credit" must never debit through the credit path.
        foreach ([0, -50000] as $amount) {
            try {
                $service->adminCredit($this->scope(), $customer, 'VND', $amount, 'pos-neg-' . $amount, 'admin@test.local', 'Sneaky debit');
                self::fail('non-positive credit must throw');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('positive', $exception->getMessage());
            }
        }
        self::assertSame(100000, $service->balance($this->scope(), $customer, 'VND'));

        // Ghost customers cannot accumulate liability.
        try {
            $service->adminCredit($this->scope(), 'no-such-customer', 'VND', 1000, 'pos-ghost', 'admin@test.local', 'Ghost');
            self::fail('ghost customer credit must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not found', $exception->getMessage());
        }

        // Staff may address the customer by email instead of raw id.
        $entry = $service->adminCredit($this->scope(), 'Positive@Test.Local', 'VND', 5000, 'pos-email', 'admin@test.local', 'By email');
        self::assertSame($customer, $entry['customer_id']);
        self::assertSame(105000, $service->balance($this->scope(), $customer, 'VND'));

        // Admin search finds the wallet by customer email.
        $found = $service->adminWallets($this->scope(), 'positive@test');
        self::assertSame(1, $found['total']);
        self::assertSame('positive@test.local', $found['wallets'][0]['customer_email']);

        // Cumulative balance cap: credits cannot push past MAX_MINOR.
        $rich = $this->seedCustomer('rich@test.local');
        $service->adminCredit($this->scope(), $rich, 'VND', \App\Modules\Shared\Domain\Money::MAX_MINOR, 'pos-rich', 'admin@test.local', 'Max');
        try {
            $service->adminCredit($this->scope(), $rich, 'VND', 1, 'pos-rich-2', 'admin@test.local', 'One more');
            self::fail('credit past the cap must throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('maximum', $exception->getMessage());
        }
        self::assertSame(\App\Modules\Shared\Domain\Money::MAX_MINOR, $service->balance($this->scope(), $rich, 'VND'));
    }

    public function testTenderAndRollbackKeysAreOrderBound(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('orderkey@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 300000, 'ok-seed', 'admin@test.local', 'Seed');

        // Same client place key, two different carts/orders: both
        // debits must land (the ledger key binds to the order).
        $orderIds = [];
        foreach ([1, 2] as $n) {
            $cart = $this->openCart();
            $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 40000);
            $placed = $this->checkout->place(
                $cart['cart_id'], 'shared-place-key-' . $n . '-' . bin2hex(random_bytes(4)), null, null,
                ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
            );
            $orderIds[] = (string) $placed['id'];
        }
        self::assertSame(220000, $service->balance($this->scope(), $customer, 'VND'));

        // Rollback both with the SAME (empty-ish) context key: both
        // returns must land exactly once.
        foreach ($orderIds as $orderId) {
            $service->rollbackTender(['order_id' => $orderId, 'idempotency_key' => '']);
            $service->rollbackTender(['order_id' => $orderId, 'idempotency_key' => '']);
        }
        self::assertSame(300000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(300000, $this->ledgerSum($customer));
    }

    public function testBalanceDropBelowSelectionBlocksPlace(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('drop@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 100000, 'drop-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 80000);
        // Staff claw back most of the balance before place.
        $service->adminAdjust($this->scope(), $customer, 'VND', -70000, 'drop-claw', 'admin@test.local', 'Correction');
        try {
            $this->checkout->place(
                $cart['cart_id'], 'wallet-drop-' . bin2hex(random_bytes(6)), null, null,
                ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
            );
            self::fail('place with a stale selection must throw, not silently apply less');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('balance changed', $exception->getMessage());
        }
        self::assertSame(30000, $service->balance($this->scope(), $customer, 'VND'));
    }

    public function testPendingAndFailedRefundsDoNotReturnWalletMoney(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('pending-refund@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'pr-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 40000);
        $placed = $this->checkout->place(
            $cart['cart_id'], 'wallet-pr-' . bin2hex(random_bytes(6)), null, null,
            ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
        );
        $orderId = (string) $placed['id'];
        self::assertSame(160000, $service->balance($this->scope(), $customer, 'VND'));

        // Credit-memo style rows in pending/failed states: no return.
        $payments = $this->rows('SELECT id FROM payments WHERE order_id = ?', [$orderId]);
        foreach (['pending', 'failed'] as $state) {
            Database::table('refunds')->insert([
                'id' => Ids::new(), 'order_id' => $orderId,
                'payment_id' => (string) $payments[0]['id'],
                'amount_minor' => 60000, 'reason' => 'credit memo', 'state' => $state,
            ]);
        }
        $service->onCreditMemoIssued(['order_id' => $orderId]);
        self::assertSame(160000, $service->balance($this->scope(), $customer, 'VND'));

        // Once settled (done), the credit-memo signal returns it all:
        // refunded 60000 of 60000 due -> full 40000 wallet portion.
        Database::connection()->prepare("UPDATE refunds SET state = 'done' WHERE order_id = ? AND state = 'pending'")
            ->execute([$orderId]);
        $service->onCreditMemoIssued(['order_id' => $orderId]);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
        $service->onCreditMemoIssued(['order_id' => $orderId]);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
    }

    public function testRmaRefundReturnsWalletShareExactlyOnce(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('rma@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'rma-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 40000);
        $placed = $this->checkout->place(
            $cart['cart_id'], 'wallet-rma-' . bin2hex(random_bytes(6)), null, null,
            ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
        );
        $orderId = (string) $placed['id'];
        self::assertSame(160000, $service->balance($this->scope(), $customer, 'VND'));

        // RMA refunds half the amount due (30000 of 60000): half the
        // wallet tender returns, replayed signal credits nothing.
        $payload = ['order_id' => $orderId, 'return_id' => 'ret-1', 'amount_minor' => 30000];
        $service->onRefundCompleted($payload);
        $service->onRefundCompleted($payload);
        self::assertSame(180000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(180000, $this->ledgerSum($customer));
    }

    public function testSweepReturnsMoneySettledWhileDisabled(): void
    {
        $service = $this->enablePlugin();
        $customer = $this->seedCustomer('sweep@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 200000, 'sweep-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 100000);
        $placed = $this->checkout->place(
            $cart['cart_id'], 'wallet-sweep-' . bin2hex(random_bytes(6)), null, null,
            ['store_id' => 'default', 'channel_id' => 'web'], 'cod', $customer
        );
        $orderId = (string) $placed['id'];
        self::assertSame(100000, $service->balance($this->scope(), $customer, 'VND'));

        // Extension disabled (listeners gone), then the order is
        // cancelled in core: no signal reaches the wallet.
        (new CustomerWalletExtension())->shutdown();
        Database::connection()->prepare("UPDATE orders SET state = 'cancelled' WHERE id = ?")
            ->execute([$orderId]);
        self::assertSame(100000, $service->balance($this->scope(), $customer, 'VND'));

        // Re-enable boot sweep returns the full tender exactly once.
        $result = $service->sweepOutstandingReturns(true);
        self::assertGreaterThanOrEqual(1, $result['returned']);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
        $service->sweepOutstandingReturns(true);
        self::assertSame(200000, $service->balance($this->scope(), $customer, 'VND'));
        self::assertSame(200000, $this->ledgerSum($customer));
    }

    public function testCustomerViewNeverLeaksStaffIdentity(): void
    {
        $service = $this->enablePlugin();
        $email = 'leak-' . bin2hex(random_bytes(4)) . '@test.local';
        $customer = $this->seedCustomer($email);
        $service->adminCredit($this->scope(), $customer, 'VND', 50000, 'leak-seed', 'staff-secret@test.local', 'Goodwill');
        $token = $this->tokenFor($email);
        $mine = $this->call('GET', '/api/ext/siro/customer-wallet/wallet', [], $this->headers($token['access']));
        self::assertSame(200, $mine['status'], (string) json_encode($mine['json']));
        self::assertNull($mine['json']['data']['entries'][0]['actor_id']);
        self::assertStringNotContainsString('staff-secret', (string) json_encode($mine['json']));
    }

    public function testDisabledSettingsBlockSelection(): void
    {
        $service = $this->enablePlugin(false);
        $customer = $this->seedCustomer('disabled@test.local');
        $service->adminCredit($this->scope(), $customer, 'VND', 100000, 'disabled-seed', 'admin@test.local', 'Seed');
        $cart = $this->openCart();
        try {
            $service->selectTender($this->scope(), $customer, $cart['cart_id'], $cart['cart_token'], 10000);
            self::fail('selection while disabled must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not enabled', $exception->getMessage());
        }
        $public = $service->publicSettings($this->scope());
        self::assertFalse($public['enabled']);
        self::assertFalse($public['customer_topup_available']);
        self::assertFalse($public['balance_expires']);
    }
}
