<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AiSuggestionController;
use App\Modules\Ai\Application\AiSuggestionService;
use App\Modules\Ai\Contracts\AiAuditWriter;
use App\Modules\Ai\Contracts\AiCostLedger;
use App\Modules\Ai\Contracts\AiSuggestionGateway;
use App\Modules\Ai\Contracts\AiSuggestionRequest;
use App\Modules\Ai\Contracts\AiSuggestionResult;
use Siro\Core\Request;
use Tests\TestCase;

final class AiSuggestionControllerTest extends TestCase
{
    /** @var AiSuggestionRequest|null */
    private ?AiSuggestionRequest $captured = null;

    private function controller(): AiSuggestionController
    {
        $captured = &$this->captured;
        $gateway = new class($captured) implements AiSuggestionGateway {
            public function __construct(private mixed &$captured) {}
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                $this->captured = $request;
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
        return new AiSuggestionController(new AiSuggestionService($gateway, $costs, $audit));
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    private function request(array $body, array $headers = [], array $query = []): Request
    {
        return new Request('POST', '/api/ai/suggest', $query, $headers, $body);
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND', 'X-Tenant-Id' => 'tenant-1'];
    }

    public function testSuggestHappy(): void
    {
        $response = $this->controller()->suggest($this->request(
            ['task' => 'assistant.staff', 'input' => ['question' => 'What is the return policy?', 0 => 'dropped'], 'max_cost_minor' => 100],
            $this->scopeHeaders(),
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('available', $response->payload()['data']['status']);
        self::assertSame('Grounded answer', $response->payload()['data']['suggestion']['answer']);
        self::assertSame('private, no-store', $response->getHeader('Cache-Control'));
        self::assertNotNull($this->captured);
        self::assertSame('assistant.staff', $this->captured->task);
        self::assertSame(['question' => 'What is the return policy?'], $this->captured->input);
        self::assertSame(100, $this->captured->maxCostMinor);
        self::assertSame('unknown', $this->captured->actorId);
    }

    public function testSuggestMissingScopeIs422(): void
    {
        $response = $this->controller()->suggest($this->request(['task' => 'assistant.staff', 'input' => []]));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Explicit commerce scope is required: store_id.', $response->payload()['message']);
        self::assertSame('AI_SUGGESTION_DENIED', $response->payload()['meta']['error_code'] ?? null);
    }

    public function testSuggestAmbiguousScopeIs422(): void
    {
        $response = $this->controller()->suggest($this->request(
            ['task' => 'assistant.staff', 'input' => []],
            ['X-Store-Id' => 'store-a', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'],
            ['store_id' => 'store-b'],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Ambiguous commerce scope: store_id.', $response->payload()['message']);
    }

    public function testSuggestWithUserIdUsesItAsActor(): void
    {
        $request = $this->request(
            ['task' => 'assistant.staff', 'input' => []],
            $this->scopeHeaders(),
        );
        $request->setUser(['id' => 'staff-7', 'email' => 'staff@example.test']);
        $response = $this->controller()->suggest($request);
        self::assertSame(200, $response->statusCode());
        self::assertSame('staff-7', $this->captured->actorId);
    }
}
