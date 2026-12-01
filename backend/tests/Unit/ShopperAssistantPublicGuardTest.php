<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Extensions\Siro\ShopperAssistant\AssistantUnavailableException;
use App\Extensions\Siro\ShopperAssistant\PublicAssistantGuard;
use App\Extensions\Siro\ShopperAssistant\ShopperAssistantController;
use App\Extensions\Siro\ShopperAssistant\ShopperAssistantService;
use App\Modules\Ai\Application\AiSuggestionService;
use App\Modules\Ai\Application\AssistantService;
use App\Modules\Ai\Contracts\AiAuditWriter;
use App\Modules\Ai\Contracts\AiCostLedger;
use App\Modules\Ai\Contracts\AiSuggestionGateway;
use App\Modules\Ai\Contracts\AiSuggestionRequest;
use App\Modules\Ai\Contracts\AiSuggestionResult;
use App\Support\CommerceScope;
use PHPUnit\Framework\TestCase;
use Siro\Core\Request;
use Siro\Core\ValidationException;

require_once dirname(__DIR__, 2) . '/app/Extensions/Siro/ShopperAssistant/Extension.php';

/**
 * AUD-07: the public shopper surface is fail-closed. It opens only when the
 * operator explicitly enables it AND a provider + funded budget are
 * configured. Env is saved/restored per test so the guard matrix cannot leak
 * into other test files sharing this process.
 */
final class ShopperAssistantPublicGuardTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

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

    /** @return list<string> */
    private function guardEnvKeys(): array
    {
        return [
            'SHOPPER_ASSISTANT_PUBLIC_ENABLED',
            'AI_PROVIDER',
            'AI_BASE_URL',
            'AI_API_KEY',
            'AI_BUDGET_MINOR',
        ];
    }

    /** Close the public surface regardless of what earlier tests left in env. */
    private function clearGuardEnv(): void
    {
        foreach ($this->guardEnvKeys() as $key) {
            if (!array_key_exists($key, $this->savedEnv)) {
                $fromServer = $_ENV[$key] ?? null;
                $fromGetenv = getenv($key);
                $this->savedEnv[$key] = $fromServer ?? ($fromGetenv !== false ? $fromGetenv : null);
            }
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    public function testClosedByDefault(): void
    {
        $guard = new PublicAssistantGuard();

        self::assertFalse($guard->isAvailable());
        $this->expectException(AssistantUnavailableException::class);
        $guard->assertAvailable();
    }

    public function testFlagAloneDoesNotOpen(): void
    {
        $this->setEnv(['SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '1']);

        self::assertFalse((new PublicAssistantGuard())->isAvailable());
    }

    public function testFlagPlusProviderWithoutBudgetStaysClosed(): void
    {
        $this->setEnv([
            'SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '1',
            'AI_PROVIDER' => 'openai',
            'AI_BASE_URL' => 'https://ai.example.test/v1',
            'AI_API_KEY' => 'test-key-not-real',
            'AI_BUDGET_MINOR' => '0',
        ]);

        self::assertFalse((new PublicAssistantGuard())->isAvailable());
    }

    public function testFlagPlusBudgetWithoutProviderStaysClosed(): void
    {
        $this->setEnv([
            'SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '1',
            'AI_BUDGET_MINOR' => '100000',
        ]);

        self::assertFalse((new PublicAssistantGuard())->isAvailable());
    }

    public function testFlagPlusProviderPlusBudgetOpens(): void
    {
        $this->setEnv($this->openEnv());

        self::assertTrue((new PublicAssistantGuard())->isAvailable());
    }

    public function testKillSwitchClosesConfiguredSurface(): void
    {
        $this->setEnv(array_merge($this->openEnv(), ['SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '0']));

        self::assertFalse((new PublicAssistantGuard())->isAvailable());
    }

    public function testUnknownProviderStaysClosed(): void
    {
        $this->setEnv(array_merge($this->openEnv(), ['AI_PROVIDER' => 'anthropic']));

        self::assertFalse((new PublicAssistantGuard())->isAvailable());
    }

    public function testOllamaOpensWithUrlOnly(): void
    {
        $this->setEnv([
            'SHOPPER_ASSISTANT_PUBLIC_ENABLED' => '1',
            'AI_PROVIDER' => 'ollama',
            'AI_OLLAMA_URL' => 'http://127.0.0.1:11434',
            'AI_BUDGET_MINOR' => '100000',
        ]);

        self::assertTrue((new PublicAssistantGuard())->isAvailable());

        $this->setEnv(['AI_OLLAMA_URL' => '']);

        self::assertFalse((new PublicAssistantGuard())->isAvailable());
    }

    public function testServiceAskThrowsBeforeTouchingAssistantWhenClosed(): void
    {
        $called = new \ArrayObject();
        $gateway = new class($called) implements AiSuggestionGateway {
            public function __construct(private readonly \ArrayObject $called)
            {
            }

            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                $this->called->append($request);

                throw new \RuntimeException('Assistant must not be reached while the public surface is closed');
            }
        };
        $assistant = new AssistantService(new AiSuggestionService($gateway, $this->ledger(), $this->audit()));

        try {
            (new ShopperAssistantService($assistant))->ask(
                new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
                ['question' => 'What is the price?', 'product_id' => 'p-1'],
            );
            self::fail('Expected AssistantUnavailableException');
        } catch (AssistantUnavailableException) {
            self::assertCount(0, $called);
        }
    }

    public function testServiceAskPassesThroughWhenOpen(): void
    {
        $this->setEnv($this->openEnv());
        $gateway = new class implements AiSuggestionGateway {
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                return new AiSuggestionResult('available', ['answer' => 'Grounded answer']);
            }
        };
        $assistant = new AssistantService(new AiSuggestionService($gateway, $this->ledger(), $this->audit()));

        $result = (new ShopperAssistantService($assistant))->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            ['question' => 'What is the price?'],
        );

        self::assertSame('available', $result['status']);
        self::assertSame('Grounded answer', $result['answer']);
    }

    public function testClosedEndpointReturns503BeforeValidation(): void
    {
        $this->clearGuardEnv();
        // L9: an invalid body (question below min:3) must NOT surface as 422
        // while the endpoint is closed — the guard runs before validation.
        $request = new Request('POST', '/api/ext/siro/shopper-assistant/public/ask', [], [], ['question' => 'x']);
        $response = (new ShopperAssistantController())->ask($request);

        self::assertSame(503, $response->statusCode());
    }

    public function testClosedEndpointReturns503BeforeScopeParsing(): void
    {
        $this->clearGuardEnv();
        // L9: a valid body but no CommerceScope headers — scope parsing would
        // fail with 400 if it ran first; the closed endpoint must answer 503.
        $request = new Request('POST', '/api/ext/siro/shopper-assistant/public/ask', [], [], ['question' => 'What is the price?']);
        $response = (new ShopperAssistantController())->ask($request);

        self::assertSame(503, $response->statusCode());
    }

    public function testOpenEndpointStillValidatesInvalidBody(): void
    {
        $this->setEnv($this->openEnv());
        $request = new Request('POST', '/api/ext/siro/shopper-assistant/public/ask', [], [], ['question' => 'x']);

        $this->expectException(ValidationException::class);
        (new ShopperAssistantController())->ask($request);
    }

    private function ledger(): AiCostLedger
    {
        return new class implements AiCostLedger {
            public function remainingMinor(string $tenantId): int { return 1000; }
            public function reserveMinor(string $tenantId, int $amountMinor): bool { return true; }
        };
    }

    private function audit(): AiAuditWriter
    {
        return new class implements AiAuditWriter {
            public function record(string $tenantId, string $actorId, string $task, string $status, array $metadata = []): void {}
        };
    }
}
