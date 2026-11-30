<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ShopperAssistant\Extension as ShopperExtension;
use App\Extensions\Siro\StaffAssistant\Extension as StaffExtension;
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
use App\Repositories\UserRepository;
use Siro\Core\Container;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

require_once dirname(__DIR__, 2) . '/app/Extensions/Siro/StaffAssistant/Extension.php';
require_once dirname(__DIR__, 2) . '/app/Extensions/Siro/ShopperAssistant/Extension.php';

/**
 * AUD-10: full real-JWT HTTP dispatch for the staff assistant, and HTTP
 * coverage of the AUD-07 public guard for the shopper assistant.
 *
 * Requests go through the real Router (routes/api.php), the real auth/cap/
 * throttle middleware and the real controllers. Only the model call itself
 * is faked (a canned AssistantService bound into the container), so no
 * provider network is involved. Env is saved/restored per test so the guard
 * matrix cannot leak into other test files sharing this process.
 */
final class AssistantHttpDispatchTest extends TestCase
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
        class_exists(ShopperExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
        $this->enableAssistants();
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

    private function enableAssistants(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new StaffExtension())->manifest()));
        $service->enable(StaffExtension::id());
        $service->install(ExtensionManifest::fromArray((new ShopperExtension())->manifest()));
        $service->enable(ShopperExtension::id());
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

    /**
     * Bind a canned AssistantService into the container so the real HTTP path
     * reaches a model call that never touches the network.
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

    private function token(string $role): string
    {
        $email = 'assistant-http-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'assistant-http', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'assistant-http-' . bin2hex(random_bytes(6)),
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

    public function testStaffAskDispatchesWithRealJwt(): void
    {
        $captured = $this->fakeAssistant();
        $response = $this->call('POST', '/api/ext/siro/staff-assistant/admin/ask', [
            'question' => 'Summarize the current order status.',
        ], ['Authorization' => 'Bearer ' . $this->token('owner')]);

        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
        $json = $response['json'];
        self::assertIsArray($json);
        self::assertTrue((bool) ($json['success'] ?? false));
        self::assertSame('available', $json['data']['status']);
        self::assertSame('Grounded answer', $json['data']['answer']);
        self::assertTrue((bool) $json['data']['read_only']);
        self::assertFalse((bool) $json['data']['autonomous_mutation']);
        self::assertCount(1, $captured);
        self::assertSame('assistant.staff', $captured[0]->task);
    }

    public function testStaffAskWithoutJwtIsUnauthorized(): void
    {
        $response = $this->call('POST', '/api/ext/siro/staff-assistant/admin/ask', [
            'question' => 'Summarize the current order status.',
        ]);

        self::assertSame(401, $response['status']);
    }

    public function testStaffAskWithViewerJwtIsForbidden(): void
    {
        $response = $this->call('POST', '/api/ext/siro/staff-assistant/admin/ask', [
            'question' => 'Summarize the current order status.',
        ], ['Authorization' => 'Bearer ' . $this->token('viewer')]);

        self::assertSame(403, $response['status']);
    }

    public function testShopperAskClosedByDefaultReturns503(): void
    {
        $response = $this->call('POST', '/api/ext/siro/shopper-assistant/public/ask', [
            'question' => 'What is the price?',
        ]);

        self::assertSame(503, $response['status']);
        self::assertIsArray($response['json']);
        self::assertStringContainsString('not enabled', (string) ($response['json']['message'] ?? ''));
    }

    public function testShopperAskFlagWithoutProviderReturns503(): void
    {
        $this->setEnv(['SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '1']);
        $response = $this->call('POST', '/api/ext/siro/shopper-assistant/public/ask', [
            'question' => 'What is the price?',
        ]);

        self::assertSame(503, $response['status']);
    }

    public function testShopperAskOpenReturnsGroundedAnswer(): void
    {
        $this->setEnv($this->openEnv());
        $captured = $this->fakeAssistant();
        $response = $this->call('POST', '/api/ext/siro/shopper-assistant/public/ask', [
            'question' => 'What is the price?',
        ]);

        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
        $json = $response['json'];
        self::assertIsArray($json);
        self::assertTrue((bool) ($json['success'] ?? false));
        self::assertSame('available', $json['data']['status']);
        self::assertSame('Grounded answer', $json['data']['answer']);
        self::assertCount(1, $captured);
        self::assertSame('assistant.shopper', $captured[0]->task);
    }
}
