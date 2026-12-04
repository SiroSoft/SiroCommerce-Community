<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extensions\Siro\ShopperAssistant\Extension as ShopperExtension;
use App\Extensions\Siro\ShopperAssistant\ShopperAssistantController;
use App\Extensions\Siro\ShopperAssistant\ShopperAssistantService;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Modules\Ai\Application\AiSuggestionService;
use App\Modules\Ai\Application\AssistantService;
use App\Modules\Ai\Contracts\AiAuditWriter;
use App\Modules\Ai\Contracts\AiCostLedger;
use App\Modules\Ai\Contracts\AiSuggestionGateway;
use App\Modules\Ai\Contracts\AiSuggestionRequest;
use App\Modules\Ai\Contracts\AiSuggestionResult;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Customer\Contracts\CustomerReader;
use App\Modules\Platform\Infrastructure\CustomerStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\OrderRepository;
use App\Repositories\ProductRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Request;
use Tests\TestCase;

require_once dirname(__DIR__, 2) . '/app/Extensions/Siro/ShopperAssistant/Extension.php';

/**
 * Coverage lane B — Shopper Assistant (siro/shopper-assistant).
 *
 * Targets the lines left uncovered by ShopperAssistantContextTest,
 * AssistantHttpDispatchTest, ShopperAssistantPublicGuardTest and
 * AiAssistantsTest: Extension config()/shutdown()/require lines, controller
 * header-token fallback + catch arms (400/422/409), service container
 * fallbacks (assistant-unavailable, customer-reader), userOwnsOrder early
 * return, and safeOrderFacts caps/skips. Harness copied from
 * ShopperAssistantContextTest. The Extension file is required at file scope
 * like every other ShopperAssistant test file: phpunit.xml orders defects
 * first, so relying on a class_exists() call inside one test to load the
 * classes breaks whenever a previously-failing test runs before it.
 */
final class ShopperAssistantCoverageTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->openEnv() as $key => $value) {
            $fromServer = $_ENV[$key] ?? null;
            $fromGetenv = getenv($key);
            $this->savedEnv[$key] = $fromServer ?? ($fromGetenv !== false ? $fromGetenv : null);
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $previous) {
            if ($previous === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $previous);
                $_ENV[$key] = $previous;
            }
        }
        $this->savedEnv = [];
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function openEnv(): array
    {
        return [
            'SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '1',
            'AI_PROVIDER' => 'openai',
            'AI_BASE_URL' => 'https://ai.example.test/v1',
            'AI_API_KEY' => 'test-key-not-real',
            'AI_BUDGET_MINOR' => '100000',
        ];
    }

    private function scope(string $store = 'store-shopper', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'USD', 'tenant-1');
    }

    private function assistant(AiSuggestionGateway $gateway): AssistantService
    {
        $costs = new class implements AiCostLedger {
            public function remainingMinor(string $tenantId): int { return 100; }
            public function reserveMinor(string $tenantId, int $amountMinor): bool { return true; }
        };
        $audit = new class implements AiAuditWriter {
            public function record(string $tenantId, string $actorId, string $task, string $status, array $metadata = []): void {}
        };

        return new AssistantService(new AiSuggestionService($gateway, $costs, $audit));
    }

    /**
     * @param CustomerReader|null|'default' $customers
     */
    private function service(AiSuggestionGateway $gateway, CustomerReader|null|string $customers = 'default'): ShopperAssistantService
    {
        return new ShopperAssistantService(
            $this->assistant($gateway),
            new ProductRepository(),
            new OrderRepository(),
            new UserRepository(),
            $customers === 'default' ? new CustomerStoreAdapter() : $customers,
        );
    }

    /** @return array<string, mixed> */
    private function member(string $email): array
    {
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'Shopper', 'email' => $email, 'password' => 'secret123', 'role' => 'viewer']);
        $user = (new UserRepository())->findByEmail($email);
        self::assertNotNull($user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function customerProfile(string $email): array
    {
        return (new CustomerStoreAdapter())->create(['id' => Ids::new(), 'email' => $email, 'name' => 'Shopper']);
    }

    /** @param array<string, mixed> $overrides */
    private function order(string $id, array $overrides = []): array
    {
        $createdAt = is_string($overrides['created_at'] ?? null) ? $overrides['created_at'] : '2026-11-01 10:00:00';
        $row = (new OrderRepository())->createOrder(array_merge([
            'id' => $id,
            'number' => 'SHOP-' . strtoupper($id),
            'currency' => 'USD',
            'subtotal_minor' => 2500,
            'discount_minor' => 0,
            'shipping_minor' => 0,
            'tax_minor' => 0,
            'grand_total_minor' => 2500,
            'state' => 'processing',
            'idempotency_key' => 'idem-' . $id,
            'store_id' => 'store-shopper',
            'channel_id' => 'web',
            'tenant_id' => 'tenant-1',
        ], $overrides));
        \Siro\Core\Database::connection()->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute([$createdAt, $id]);

        return $row;
    }

    private function addLine(string $orderId, string $name, int $qty, int $index = 0): void
    {
        (new OrderRepository())->addLine([
            'id' => Ids::new(),
            'order_id' => $orderId,
            'variant_id' => 'variant-' . $orderId,
            'sku' => 'SKU-' . $orderId . '-' . $index,
            'name' => $name,
            'qty' => $qty,
            'unit_price_minor' => 1250,
        ]);
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'store-shopper', string $channel = 'web'): array
    {
        // Tenant must match the seeded orders: OrderRepository::applyScope
        // filters tenant_id = scope tenant (or IS NULL when the scope has
        // none), so a tenant-less scope never finds tenant-1 orders.
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'X-Tenant-Id' => 'tenant-1',
        ];
    }

    /** @return array{status: int, json: mixed} */
    private function askViaController(ShopperAssistantController $controller, Request $request): array
    {
        $response = $controller->ask($request);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();

        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function swapContainer(): Container
    {
        $original = Container::getInstance();
        Container::setInstance(new Container());

        return $original;
    }

    private function restoreContainer(Container $original): void
    {
        Container::setInstance($original);
    }

    // ------------------------------------------------------------ Extension (9-12, 67, 88)

    public function testExtensionManifestConfigBootShutdown(): void
    {
        // First load of the Extension class inside a test: the file's
        // require_once lines run under coverage (other ShopperAssistant
        // test files require it at file scope, i.e. before coverage).
        self::assertTrue(class_exists(ShopperExtension::class));
        $extension = new ShopperExtension();
        self::assertSame('siro/shopper-assistant', ShopperExtension::id());
        self::assertSame('0.1.2', ShopperExtension::VERSION);
        self::assertSame('^1.0', ShopperExtension::compatibleCore());
        self::assertSame('^0.3', ShopperExtension::compatibleCommerce());
        self::assertSame('siro/shopper-assistant', $extension->manifest()['id']);
        self::assertSame(['max_question_length' => 1000, 'max_cost_minor' => 0], $extension->config());
        self::assertSame([], $extension->paymentGateways());
        self::assertSame([], $extension->shippingProviders());
        $extension->boot();
        $extension->shutdown();
        $this->addToAssertionCount(1);
    }

    // ------------------------------------------------------------ controller (48, 55-56, 59-60, 61-62)

    public function testAskWithHeaderOrderTokenUsesToken(): void
    {
        $this->order('cov-header-order', [
            'guest_email' => 'guest@example.test',
            'guest_access_token' => 'cov-header-token',
        ]);
        $this->addLine('cov-header-order', 'Stoneware mug', 1);

        $gateway = new CovCapturingShopperGateway();
        $controller = new ShopperAssistantController($this->service($gateway));
        $request = new Request(
            'POST',
            '/api/ext/siro/shopper-assistant/public/ask',
            [],
            array_merge($this->scopeHeaders(), ['X-Order-Token' => 'cov-header-token']),
            ['question' => 'Where is my order?', 'order_id' => 'cov-header-order'],
            '127.0.0.1',
        );

        $result = $this->askViaController($controller, $request);

        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertNotNull($gateway->request);
        $facts = $gateway->request->input['facts'];
        self::assertIsArray($facts);
        self::assertArrayHasKey('order', $facts);
        self::assertSame('SHOP-COV-HEADER-ORDER', $facts['order']['number']);
    }

    public function testAskWithoutScopeReturns400WhenOpen(): void
    {
        $gateway = new CovCapturingShopperGateway();
        $controller = new ShopperAssistantController($this->service($gateway));
        // Valid body, but no scope headers at all: scope parsing must fail
        // with 400 (the open guard already passed, so this is the catch).
        $request = new Request(
            'POST',
            '/api/ext/siro/shopper-assistant/public/ask',
            [],
            [],
            ['question' => 'What is the price?'],
            '127.0.0.1',
        );

        $result = $this->askViaController($controller, $request);

        self::assertSame(400, $result['status'], (string) json_encode($result['json']));
    }

    public function testAskOversizedContextReturns422(): void
    {
        // Product facts (300-char name, 1200-char description, 12 variants)
        // plus an owned guest order with 20 max-length line names push the
        // assistant context past its 6000-byte bound, so the service layer
        // rejects with InvalidArgumentException and the controller maps it
        // to 422 instead of calling the model.
        Product::create([
            'id' => 'p-cov-fat',
            'name' => str_repeat('n', 300),
            'slug' => 'cov-fat-product',
            'description' => str_repeat('d', 2000),
            'status' => 'active',
            'type' => 'simple',
            'store_id' => 'store-shopper',
            'channel_id' => 'web',
            'locale' => 'en',
            'currency' => 'USD',
            'allow_backorder' => 0,
        ]);
        for ($i = 0; $i < 12; $i++) {
            ProductVariant::create([
                'id' => 'v-cov-fat-' . $i,
                'product_id' => 'p-cov-fat',
                'sku' => 'COV-FAT-' . $i,
                'price_minor' => 100,
                'currency' => 'USD',
            ]);
        }
        $this->order('cov-fat-order', [
            'guest_email' => 'fat@example.test',
            'guest_access_token' => 'cov-fat-token',
        ]);
        for ($i = 0; $i < 20; $i++) {
            $this->addLine('cov-fat-order', str_repeat('l', 160), 1, $i);
        }

        $gateway = new CovCapturingShopperGateway();
        $controller = new ShopperAssistantController($this->service($gateway));
        $request = new Request(
            'POST',
            '/api/ext/siro/shopper-assistant/public/ask',
            [],
            $this->scopeHeaders(),
            [
                'question' => 'Explain my order total.',
                'product_slug' => 'cov-fat-product',
                'order_id' => 'cov-fat-order',
                'order_token' => 'cov-fat-token',
            ],
            '127.0.0.1',
        );

        $result = $this->askViaController($controller, $request);

        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('too large', (string) ($result['json']['message'] ?? ''));
        self::assertNull($gateway->request, 'The model must not be reached for an oversized context');
    }

    public function testAskGatewayFailureReturns409(): void
    {
        $gateway = new CovThrowingShopperGateway();
        $controller = new ShopperAssistantController($this->service($gateway));
        $request = new Request(
            'POST',
            '/api/ext/siro/shopper-assistant/public/ask',
            [],
            $this->scopeHeaders(),
            ['question' => 'What is the price?'],
            '127.0.0.1',
        );

        $result = $this->askViaController($controller, $request);

        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ service container fallbacks (86, 164-166, 169)

    public function testAskThrowsWhenContainerReturnsNonAssistantService(): void
    {
        $original = $this->swapContainer();
        try {
            Container::getInstance()->instance(AssistantService::class, new \stdClass());
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Assistant service is unavailable');
            (new ShopperAssistantService(null))->ask(
                $this->scope(),
                ['question' => 'What is the price?'],
            );
        } finally {
            $this->restoreContainer($original);
        }
    }

    public function testCustomerReaderResolvedFromContainer(): void
    {
        $user = $this->member('cov-container@example.test');
        $customer = $this->customerProfile('cov-container@example.test');
        $userId = (int) $user['id'];
        $this->order('cov-container-order', ['customer_id' => (string) $customer['id']]);
        $this->addLine('cov-container-order', 'Linen camp shirt', 2);

        $original = $this->swapContainer();
        try {
            Container::getInstance()->instance(CustomerReader::class, new CustomerStoreAdapter());
            $gateway = new CovCapturingShopperGateway();
            // No CustomerReader injected: the service must resolve one from
            // the container. The user array carries the email, so the reader
            // lookup (not the users-table fallback) proves ownership.
            $result = $this->service($gateway, null)->ask($this->scope(), [
                'question' => 'What is the status of my order?',
                'order_id' => 'cov-container-order',
            ], ['id' => $userId, 'email' => 'cov-container@example.test']);
        } finally {
            $this->restoreContainer($original);
        }

        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        $facts = $gateway->request->input['facts'];
        self::assertIsArray($facts);
        self::assertArrayHasKey('order', $facts);
        self::assertSame('SHOP-COV-CONTAINER-ORDER', $facts['order']['number']);
    }

    public function testCustomerReaderContainerFailureReturnsNull(): void
    {
        $user = $this->member('cov-noreader@example.test');
        $customer = $this->customerProfile('cov-noreader@example.test');
        $userId = (int) $user['id'];
        $this->order('cov-noreader-order', ['customer_id' => (string) $customer['id']]);
        $this->addLine('cov-noreader-order', 'Linen camp shirt', 2);

        $original = $this->swapContainer();
        try {
            // Fresh container, no CustomerReader binding: make() throws
            // (interface not instantiable), customerReader() catches and
            // returns null, so only the raw user id is an identity and the
            // profile-owned order stays hidden.
            $gateway = new CovCapturingShopperGateway();
            $result = $this->service($gateway, null)->ask($this->scope(), [
                'question' => 'What is the status of my order?',
                'order_id' => 'cov-noreader-order',
            ], ['id' => $userId, 'email' => 'cov-noreader@example.test']);
        } finally {
            $this->restoreContainer($original);
        }

        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        self::assertArrayNotHasKey('order', $gateway->request->input['facts']);
    }

    public function testCustomerReaderNonReaderBindingReturnsNull(): void
    {
        $user = $this->member('cov-wrongreader@example.test');
        $customer = $this->customerProfile('cov-wrongreader@example.test');
        $userId = (int) $user['id'];
        $this->order('cov-wrongreader-order', ['customer_id' => (string) $customer['id']]);
        $this->addLine('cov-wrongreader-order', 'Linen camp shirt', 2);

        $original = $this->swapContainer();
        try {
            Container::getInstance()->instance(CustomerReader::class, new \stdClass());
            $gateway = new CovCapturingShopperGateway();
            $result = $this->service($gateway, null)->ask($this->scope(), [
                'question' => 'What is the status of my order?',
                'order_id' => 'cov-wrongreader-order',
            ], ['id' => $userId, 'email' => 'cov-wrongreader@example.test']);
        } finally {
            $this->restoreContainer($original);
        }

        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        self::assertArrayNotHasKey('order', $gateway->request->input['facts']);
    }

    // ------------------------------------------------------------ userOwnsOrder early return (137)

    public function testUserOwnsOrderRejectsZeroUserIdAndEmptyCustomerId(): void
    {
        $user = $this->member('cov-owns@example.test');
        $customer = $this->customerProfile('cov-owns@example.test');
        $this->order('cov-owns-order', ['customer_id' => (string) $customer['id']]);
        $this->addLine('cov-owns-order', 'Linen camp shirt', 1);

        // user id 0: no identity at all, ownership fails fast.
        $gateway = new CovCapturingShopperGateway();
        $result = $this->service($gateway)->ask($this->scope(), [
            'question' => 'What did I buy?',
            'order_id' => 'cov-owns-order',
        ], ['id' => 0]);
        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        self::assertArrayNotHasKey('order', $gateway->request->input['facts']);

        // Order with no customer at all: a signed-in user still owns nothing.
        $this->order('cov-owns-guest', [
            'guest_email' => 'guest@example.test',
            'guest_access_token' => 'cov-owns-token',
        ]);
        $this->addLine('cov-owns-guest', 'Stoneware mug', 1);
        $gateway = new CovCapturingShopperGateway();
        $result = $this->service($gateway)->ask($this->scope(), [
            'question' => 'What did I buy?',
            'order_id' => 'cov-owns-guest',
        ], ['id' => (int) $user['id']]);
        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        self::assertArrayNotHasKey('order', $gateway->request->input['facts']);
    }

    // ------------------------------------------------------------ safeOrderFacts caps/skips (185, 189)

    public function testSafeOrderFactsCapsAtTwentyLines(): void
    {
        $user = $this->member('cov-cap@example.test');
        $customer = $this->customerProfile('cov-cap@example.test');
        $this->order('cov-cap-order', ['customer_id' => (string) $customer['id']]);
        for ($i = 0; $i < 21; $i++) {
            $this->addLine('cov-cap-order', 'Item ' . ($i + 1), 1, $i);
        }

        $gateway = new CovCapturingShopperGateway();
        $result = $this->service($gateway)->ask($this->scope(), [
            'question' => 'What did I buy?',
            'order_id' => 'cov-cap-order',
        ], ['id' => (int) $user['id']]);

        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        $facts = $gateway->request->input['facts'];
        self::assertIsArray($facts);
        self::assertArrayHasKey('order', $facts);
        $items = $facts['order']['items'] ?? null;
        self::assertIsArray($items);
        self::assertCount(20, $items);
        self::assertSame('Item 1', $items[0]['name']);
        self::assertSame('Item 20', $items[19]['name']);
    }

    public function testSafeOrderFactsSkipsBlankLineNames(): void
    {
        $user = $this->member('cov-blank@example.test');
        $customer = $this->customerProfile('cov-blank@example.test');
        $this->order('cov-blank-order', ['customer_id' => (string) $customer['id']]);
        $this->addLine('cov-blank-order', '', 1, 0);
        $this->addLine('cov-blank-order', 'Stoneware mug', 2, 1);

        $gateway = new CovCapturingShopperGateway();
        $result = $this->service($gateway)->ask($this->scope(), [
            'question' => 'What did I buy?',
            'order_id' => 'cov-blank-order',
        ], ['id' => (int) $user['id']]);

        self::assertSame('available', $result['status']);
        self::assertNotNull($gateway->request);
        $facts = $gateway->request->input['facts'];
        self::assertIsArray($facts);
        self::assertArrayHasKey('order', $facts);
        self::assertSame([['name' => 'Stoneware mug', 'qty' => 2]], $facts['order']['items']);
    }
}

final class CovCapturingShopperGateway implements AiSuggestionGateway
{
    public ?AiSuggestionRequest $request = null;

    public function suggest(AiSuggestionRequest $request): AiSuggestionResult
    {
        $this->request = $request;

        return new AiSuggestionResult('available', ['answer' => 'Grounded in the supplied facts.']);
    }
}

final class CovThrowingShopperGateway implements AiSuggestionGateway
{
    public function suggest(AiSuggestionRequest $request): AiSuggestionResult
    {
        throw new \RuntimeException('gateway boom');
    }
}
