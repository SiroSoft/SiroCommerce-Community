<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\StaffAssistant\Extension as StaffExtension;
use App\Extensions\Siro\StaffAssistant\StaffAssistantController;
use App\Extensions\Siro\StaffAssistant\StaffAssistantPolicy;
use App\Extensions\Siro\StaffAssistant\StaffAssistantService;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\Order;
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
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Providers\CommerceServiceProvider;
use App\Repositories\OrderRepository;
use App\Repositories\ProductRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Container;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

require_once dirname(__DIR__, 2) . '/app/Extensions/Siro/StaffAssistant/Extension.php';

/**
 * Coverage lane B — Staff Assistant (siro/staff-assistant).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * StaffAssistantAuthorizationTest / AssistantHttpDispatchTest: status()
 * configured/unconfigured + scope-400, ask() catch arms (400/403/422/
 * 409), service order/product/customer not-found throws, assistant-
 * unavailable throw, id() too-long arm, policy unknown-scope denial,
 * and Extension::config()/shutdown(). Harness combines the dispatch
 * test's container pattern with the authorization test's fake-AI
 * service and seed data.
 */
final class ExtensionStaffAssistantCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        class_exists(StaffExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
        $this->enableStaffAssistant();
        $this->seedStaffData();
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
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
        Container::getInstance()->clear();
        (new CommerceServiceProvider())->register();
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

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function enableStaffAssistant(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new StaffExtension())->manifest()));
        $service->enable(StaffExtension::id());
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

    /** @param array<string, string> $vars */
    private function setEnv(array $vars): void
    {
        foreach ($vars as $key => $value) {
            if (!array_key_exists($key, $this->savedEnv)) {
                $fromServer = $_ENV[$key] ?? null;
                $fromGetenv = getenv($key);
                $this->savedEnv[$key] = $fromServer ?? ($fromGetenv !== false ? $fromGetenv : null);
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    private function seedStaffData(): void
    {
        Order::create([
            'id' => 'staff-order-1',
            'number' => 'STAFF-1',
            'customer_id' => 'staff-customer-1',
            'guest_email' => 'guest-private@example.test',
            'currency' => 'USD',
            'subtotal_minor' => 1000,
            'grand_total_minor' => 1000,
            'state' => 'pending',
            'idempotency_key' => 'staff-order-key-1',
            'store_id' => 'store-1',
            'channel_id' => 'web',
            'tenant_id' => 'tenant-1',
        ]);
        Product::create([
            'id' => 'staff-product-1',
            'name' => 'Linen shirt',
            'slug' => 'linen-shirt',
            'status' => 'active',
            'store_id' => 'store-1',
            'channel_id' => 'web',
            'locale' => 'en',
            'currency' => 'USD',
        ]);
        ProductVariant::create([
            'id' => 'staff-variant-1',
            'product_id' => 'staff-product-1',
            'sku' => 'STAFF-LINEN',
            'price_minor' => 1250,
            'currency' => 'USD',
        ]);
        InventoryItem::create([
            'id' => 'staff-inventory-1',
            'variant_id' => 'staff-variant-1',
            'source_id' => 'default',
            'on_hand' => 4,
            'reserved' => 1,
        ]);
        Customer::create([
            'id' => 'staff-customer-1',
            'name' => 'Jane Buyer',
            'email' => 'buyer@example.test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Bind a canned AssistantService into the container so the real HTTP
     * path reaches a model call that never touches the network.
     *
     * @return \ArrayObject<int, AiSuggestionRequest> Captured gateway requests.
     */
    private function fakeAssistant(): \ArrayObject
    {
        $captured = new \ArrayObject();
        $gateway = new class($captured) implements AiSuggestionGateway {
            public function __construct(private readonly \ArrayObject $captured)
            {
            }

            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                $this->captured->append($request);

                return new AiSuggestionResult('available', ['answer' => 'Grounded answer']);
            }
        };
        $costs = new class implements AiCostLedger {
            public function remainingMinor(string $tenantId): int { return 1000; }
            public function reserveMinor(string $tenantId, int $amountMinor): bool { return true; }
        };
        $audit = new class implements AiAuditWriter {
            public function record(string $tenantId, string $actorId, string $task, string $status, array $metadata = []): void {}
        };
        Container::getInstance()->instance(
            AssistantService::class,
            new AssistantService(new AiSuggestionService($gateway, $costs, $audit)),
        );

        return $captured;
    }

    private function service(\ArrayObject $captured): StaffAssistantService
    {
        $gateway = new class($captured) implements AiSuggestionGateway {
            public function __construct(private readonly \ArrayObject $captured)
            {
            }

            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                $this->captured->append($request);

                return new AiSuggestionResult('available', ['answer' => 'Grounded answer']);
            }
        };
        $costs = new class implements AiCostLedger {
            public function remainingMinor(string $tenantId): int { return 100; }
            public function reserveMinor(string $tenantId, int $amountMinor): bool { return true; }
        };
        $audit = new class implements AiAuditWriter {
            public function record(string $tenantId, string $actorId, string $task, string $status, array $metadata = []): void {}
        };
        $assistant = new AssistantService(new AiSuggestionService($gateway, $costs, $audit));

        return new StaffAssistantService($assistant, new OrderRepository(), new ProductRepository(), new StaffAssistantPolicy());
    }

    /** @return array<string, mixed> */
    private function owner(): array
    {
        return ['id' => 1, 'role' => 'owner', 'email' => 'owner@example.test'];
    }

    private function tenantScope(): CommerceScope
    {
        return new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1');
    }

    private function token(string $role): string
    {
        $email = 'staff-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'staff', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');

        return (string) $tokens->access;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $headers = array_merge([
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'staff-cov-' . bin2hex(random_bytes(6)),
        ], $headers);
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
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

    /** @return array{status: int, json: mixed} */
    private function directCall(StaffAssistantController $controller, string $method, Request $request): array
    {
        $response = $controller->{$method}($request);
        self::assertInstanceOf(Response::class, $response);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    /**
     * Like call() but with exactly the given headers (no scope defaults),
     * for the scope-400 cases.
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed}
     */
    private function callNoScope(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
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

    // ------------------------------------------------------------ status() (25-27, 29, 32-42)

    public function testStatusReturnsConfiguredProvider(): void
    {
        $this->setEnv(['AI_PROVIDER' => 'openai']);
        $result = $this->call('GET', '/api/ext/siro/staff-assistant/admin/status', [], ['Authorization' => 'Bearer ' . $this->token('owner')]);
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertTrue((bool) ($result['json']['data']['configured'] ?? false));
        self::assertSame('openai', $result['json']['data']['provider'] ?? null);
        self::assertTrue((bool) ($result['json']['data']['read_only'] ?? false));
        self::assertSame('default / web', $result['json']['data']['scope'] ?? null);
    }

    public function testStatusReturnsUnconfiguredWithoutProvider(): void
    {
        $this->setEnv(['AI_PROVIDER' => '']);
        $result = $this->call('GET', '/api/ext/siro/staff-assistant/admin/status', [], ['Authorization' => 'Bearer ' . $this->token('owner')]);
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertFalse((bool) ($result['json']['data']['configured'] ?? true));
        self::assertSame('unavailable', $result['json']['data']['provider'] ?? null);
    }

    public function testStatusScopeMissingReturns400(): void
    {
        $result = $this->callNoScope('GET', '/api/ext/siro/staff-assistant/admin/status', [], ['Authorization' => 'Bearer ' . $this->token('owner')]);
        self::assertSame(400, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ ask() catches (59-66)

    public function testAskScopeMissingReturns400(): void
    {
        $this->fakeAssistant();
        $result = $this->callNoScope('POST', '/api/ext/siro/staff-assistant/admin/ask', ['question' => 'Summarize the order.'], [
            'Authorization' => 'Bearer ' . $this->token('owner'),
            'Idempotency-Key' => 'staff-cov-noscope-' . bin2hex(random_bytes(6)),
        ]);
        self::assertSame(400, $result['status'], (string) json_encode($result['json']));
    }

    public function testAskForbiddenRoleReturns403(): void
    {
        $captured = new \ArrayObject();
        $controller = new StaffAssistantController($this->service($captured));
        $request = new Request('POST', '/api/ext/siro/staff-assistant/admin/ask', [], [
            'X-Store-Id' => 'store-1', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'USD',
            'Idempotency-Key' => 'staff-cov-403-' . bin2hex(random_bytes(6)),
        ], ['question' => 'Describe this product.', 'product_id' => 'staff-product-1'], '127.0.0.1');
        // Support may read orders/customers but not products: the policy
        // throws before any lookup, and the controller maps it to 403.
        $request->setUser(['id' => 2, 'role' => 'support', 'email' => 'support@example.test']);
        $result = $this->directCall($controller, 'ask', $request);
        self::assertSame(403, $result['status'], (string) json_encode($result['json']));
    }

    public function testAskUnknownOrderReturns422(): void
    {
        $this->fakeAssistant();
        $result = $this->call('POST', '/api/ext/siro/staff-assistant/admin/ask', [
            'question' => 'Summarize this order.',
            'order_id' => 'no-such-order',
        ], ['Authorization' => 'Bearer ' . $this->token('owner')]);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('Order was not found', (string) ($result['json']['message'] ?? ''));
    }

    public function testAskAssistantUnavailableReturns409(): void
    {
        // Direct controller call: the router would autowire the service's
        // typed constructor params and TypeError on a non-service object,
        // so the service is built explicitly with a null assistant and the
        // container returns a non-service object at ask() time instead.
        $service = new StaffAssistantService(null, new OrderRepository(), new ProductRepository(), new StaffAssistantPolicy());
        $controller = new StaffAssistantController($service);
        Container::getInstance()->instance(AssistantService::class, new \stdClass());
        try {
            $request = new Request('POST', '/api/ext/siro/staff-assistant/admin/ask', [], [
                'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND',
                'Idempotency-Key' => 'staff-cov-409-' . bin2hex(random_bytes(6)),
            ], ['question' => 'Summarize the order status.'], '127.0.0.1');
            $request->setUser($this->owner());
            $result = $this->directCall($controller, 'ask', $request);
        } finally {
            Container::getInstance()->clear();
            (new CommerceServiceProvider())->register();
        }
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ service not-found throws (52, 73, 87)

    public function testAskUnknownOrderThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Order was not found in this scope');
        $this->service(new \ArrayObject())->ask(
            $this->tenantScope(),
            ['question' => 'Summarize this order.', 'order_id' => 'no-such-order'],
            '1',
            $this->owner(),
        );
    }

    public function testAskUnknownProductThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Product was not found in this scope');
        $this->service(new \ArrayObject())->ask(
            $this->tenantScope(),
            ['question' => 'Describe this product.', 'product_id' => 'no-such-product'],
            '1',
            $this->owner(),
        );
    }

    public function testAskUnknownCustomerThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Customer was not found in this scope');
        $this->service(new \ArrayObject())->ask(
            $this->tenantScope(),
            ['question' => 'Summarize this customer.', 'customer_id' => 'no-such-customer'],
            '1',
            $this->owner(),
        );
    }

    // ------------------------------------------------------------ assistant unavailable + long id (108, 155)

    public function testAskAssistantUnavailableThrows(): void
    {
        Container::getInstance()->instance(AssistantService::class, new \stdClass());
        try {
            $service = new StaffAssistantService(null, new OrderRepository(), new ProductRepository(), new StaffAssistantPolicy());
            $service->ask($this->tenantScope(), ['question' => 'Summarize the order status.'], '1', $this->owner());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Assistant service is unavailable', $exception->getMessage());
        } finally {
            Container::getInstance()->clear();
            (new CommerceServiceProvider())->register();
        }
    }

    public function testAskLongOrderIdIsIgnored(): void
    {
        $captured = new \ArrayObject();
        $result = $this->service($captured)->ask(
            $this->tenantScope(),
            ['question' => 'Summarize the order status.', 'order_id' => str_repeat('o', 65)],
            '1',
            $this->owner(),
        );
        self::assertSame('available', $result['status'] ?? null);
        self::assertCount(1, $captured);
        /** @var array<string, mixed> $facts */
        $facts = $captured[0]->input['facts'];
        self::assertArrayNotHasKey('order', $facts, 'An over-long id is dropped by id(), so no order context is built');
    }

    // ------------------------------------------------------------ policy unknown scope (37)

    public function testPolicyUnknownScopeDenies(): void
    {
        self::assertFalse((new StaffAssistantPolicy())->allows('bogus-scope', $this->owner()));
    }

    // ------------------------------------------------------------ Extension::config() + shutdown() (77, 98)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new StaffExtension())->config();
        self::assertSame(['max_question_length' => 1000, 'max_cost_minor' => 0], $config);
    }

    public function testExtensionShutdownIsNoop(): void
    {
        $this->addToAssertionCount(1);
        (new StaffExtension())->shutdown();
    }
}
