<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Ai\Application\AiSuggestionService;
use App\Modules\Ai\Application\AssistantService;
use App\Modules\Ai\Contracts\AiAuditWriter;
use App\Modules\Ai\Contracts\AiCostLedger;
use App\Modules\Ai\Contracts\AiSuggestionGateway;
use App\Modules\Ai\Contracts\AiSuggestionRequest;
use App\Modules\Ai\Contracts\AiSuggestionResult;
use App\Support\CommerceScope;
use PHPUnit\Framework\TestCase;

final class AssistantServiceTest extends TestCase
{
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

    private function gateway(?array $suggestion = null, string $status = 'available'): AiSuggestionGateway
    {
        return new class($suggestion, $status) implements AiSuggestionGateway {
            /** @param array<string, mixed>|null $suggestion */
            public function __construct(private readonly ?array $suggestion, private readonly string $status) {}
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                return $this->status === 'available'
                    ? new AiSuggestionResult('available', $this->suggestion ?? ['answer' => 'Grounded answer'])
                    : new AiSuggestionResult($this->status, reason: 'Provider is not configured.');
            }
        };
    }

    public function testShopperUsesStoreTenantWhenTenantIsMissing(): void
    {
        $captured = null;
        $gateway = new class($captured) implements AiSuggestionGateway {
            public function __construct(private mixed &$captured) {}
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                $this->captured = $request;
                return new AiSuggestionResult('available', ['answer' => 'This shirt is available in the catalog.']);
            }
        };
        $result = $this->assistant($gateway)->ask(
            new CommerceScope('store-1', 'web', 'en', 'VND'),
            'shopper',
            'Is this shirt still available?',
            ['product' => ['name' => 'Linen shirt']],
            'guest',
        );

        self::assertSame('available', $result['status']);
        self::assertSame('This shirt is available in the catalog.', $result['answer']);
        self::assertTrue($result['read_only']);
        self::assertFalse($result['autonomous_mutation']);
        self::assertInstanceOf(AiSuggestionRequest::class, $captured);
        self::assertSame('store-1', $captured->scope->tenantId);
        self::assertSame('assistant.shopper', $captured->task);
    }

    public function testSourcesAreLimitedToSafeRelativeOrHttpsLinks(): void
    {
        $result = $this->assistant($this->gateway())->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'staff',
            'Summarize the order status.',
            ['sources' => [
                ['label' => 'Order', 'url' => '/orders/123'],
                ['label' => 'Product', 'url' => 'https://example.test/product/x'],
                ['label' => 'Bad', 'url' => 'javascript:alert(1)'],
                ['label' => 'Missing URL'],
            ]],
            'staff-1',
        );

        self::assertSame([
            ['label' => 'Order', 'url' => '/orders/123'],
            ['label' => 'Product', 'url' => 'https://example.test/product/x'],
        ], $result['sources']);
    }

    public function testStructuredSummaryIsUsedAsTheAnswer(): void
    {
        $result = $this->assistant($this->gateway(['summary' => 'Order 1001 is paid.']))->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'staff',
            'Summarize this order.',
            [],
            'staff-1',
        );

        self::assertSame('available', $result['status']);
        self::assertSame('Order 1001 is paid.', $result['answer']);
    }

    public function testUnknownStructuredShapeFallsBackToGroundedScalars(): void
    {
        $result = $this->assistant($this->gateway(['order_state_summary' => ['number' => '1001', 'state' => 'paid']]))->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'staff',
            'Summarize this order.',
            [],
            'staff-1',
        );

        self::assertSame('available', $result['status']);
        self::assertSame('number: 1001; state: paid', $result['answer']);
    }

    public function testProviderUnavailableIsReturnedWithoutInventingAnAnswer(): void
    {
        $result = $this->assistant($this->gateway(status: 'provider_unavailable'))->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'shopper',
            'What is your return policy?',
            [],
            'guest',
        );

        self::assertSame('provider_unavailable', $result['status']);
        self::assertNull($result['answer']);
        self::assertSame('Provider is not configured.', $result['reason']);
        self::assertFalse($result['autonomous_mutation']);
    }

    public function testAssistantRequiresStoreScope(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Assistant requires a store scope');
        $this->assistant($this->gateway())->ask(
            new CommerceScope('', 'web', 'en', 'VND'),
            'shopper',
            'Is this shirt still available?',
            [],
            'guest',
        );
    }

    public function testNonEncodableContextIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Assistant context is not encodable');
        $this->assistant($this->gateway())->ask(
            new CommerceScope('store-1', 'web', 'en', 'VND', 'tenant-1'),
            'staff',
            'Summarize this order.',
            ['x' => INF],
            'staff-1',
        );
    }

    public function testEmptyLocaleFallsBackToEnglish(): void
    {
        // The nonsense question has no detectable language, so the scope
        // locale '' is consulted and baseLanguage('') returns null.
        $result = $this->assistant($this->gateway())->ask(
            new CommerceScope('store-1', 'web', '', 'VND', 'tenant-1'),
            'shopper',
            'Zqxj wvbn plok?',
            [],
            'guest',
        );
        self::assertSame('available', $result['status']);
        self::assertSame('Grounded answer', $result['answer']);
    }

    public function testTranslateReturnsNullForEmptyText(): void
    {
        $translate = new \ReflectionMethod(AssistantService::class, 'translate');
        $translate->setAccessible(true);
        $result = $translate->invoke(
            $this->assistant($this->gateway()),
            new CommerceScope('store-1', 'web', 'en', 'VND', 'tenant-1'),
            '', 'en', 'fr', 'assistant.translate.out', 'guest',
        );
        self::assertNull($result);
    }

    public function testTranslationFailureFallsBackToOriginalQuestion(): void
    {
        $gateway = new class implements AiSuggestionGateway {
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                if (str_starts_with($request->task, 'assistant.translate.')) {
                    throw new \RuntimeException('translation down');
                }
                return new AiSuggestionResult('available', ['answer' => 'Grounded answer']);
            }
        };
        // Scope locale 'fr' + an undetectable question forces the
        // translate-in call, which throws and degrades to null.
        $result = $this->assistant($gateway)->ask(
            new CommerceScope('store-1', 'web', 'vi', 'VND', 'tenant-1'),
            'shopper',
            'Zqxj wvbn plok?',
            [],
            'guest',
        );
        self::assertSame('available', $result['status']);
        self::assertSame('Grounded answer', $result['answer']);
    }

    public function testCacheFailuresDoNotBreakTranslation(): void
    {
        $gateway = new class implements AiSuggestionGateway {
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                if (str_starts_with($request->task, 'assistant.translate.')) {
                    return new AiSuggestionResult('available', ['translation' => 'Translated answer']);
                }
                return new AiSuggestionResult('available', ['answer' => 'Grounded answer']);
            }
        };
        \Siro\Core\Cache::setInstance(new ThrowingCache());
        try {
            $result = $this->assistant($gateway)->ask(
                new CommerceScope('store-1', 'web', 'vi', 'VND', 'tenant-1'),
                'shopper',
                'Zqxj wvbn plok?',
                [],
                'guest',
            );
        } finally {
            \Siro\Core\Cache::setInstance(null);
        }
        // Cache::get and Cache::set both throw and are swallowed; the
        // translated answer still comes back.
        self::assertSame('available', $result['status']);
        self::assertSame('Translated answer', $result['answer']);
    }

    public function testScalarSummaryCoversNumbersDepthCapAndEightPartCap(): void
    {
        $deep = $this->assistant($this->gateway(['a' => ['b' => ['c' => ['d' => 'deep']]]]))->ask(
            new CommerceScope('store-1', 'web', 'en', 'VND', 'tenant-1'),
            'staff', 'Summarize this.', [], 'staff-1',
        );
        self::assertNull($deep['answer']);

        $numbers = $this->assistant($this->gateway(['count' => 5, 'ratio' => 1.5]))->ask(
            new CommerceScope('store-1', 'web', 'en', 'VND', 'tenant-1'),
            'staff', 'Summarize this.', [], 'staff-1',
        );
        self::assertSame('count: 5; ratio: 1.5', $numbers['answer']);

        $many = [];
        for ($i = 1; $i <= 10; $i++) {
            $many['k' . $i] = 'v' . $i;
        }
        $capped = $this->assistant($this->gateway($many))->ask(
            new CommerceScope('store-1', 'web', 'en', 'VND', 'tenant-1'),
            'staff', 'Summarize this.', [], 'staff-1',
        );
        self::assertSame(7, substr_count((string) $capped['answer'], '; '));
        self::assertStringNotContainsString('k9', (string) $capped['answer']);
    }

    public function testSourcesHandleNonArrayAndCapAtFive(): void
    {
        $nonArray = $this->assistant($this->gateway())->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'staff', 'Summarize the order status.', ['sources' => 'not-an-array'], 'staff-1',
        );
        self::assertSame([], $nonArray['sources']);

        $mixed = $this->assistant($this->gateway())->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'staff', 'Summarize the order status.',
            ['sources' => ['junk', ['label' => 'Ok', 'url' => '/x']]],
            'staff-1',
        );
        self::assertSame([['label' => 'Ok', 'url' => '/x']], $mixed['sources']);

        $sources = [];
        for ($i = 1; $i <= 7; $i++) {
            $sources[] = ['label' => 'Link ' . $i, 'url' => '/p/' . $i];
        }
        $capped = $this->assistant($this->gateway())->ask(
            new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1'),
            'staff', 'Summarize the order status.', ['sources' => $sources], 'staff-1',
        );
        self::assertCount(5, $capped['sources']);
    }

    public function testQuestionAndContextBoundsAreEnforced(): void
    {
        $service = $this->assistant($this->gateway());
        $scope = new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1');

        try {
            $service->ask($scope, 'shopper', 'x', [], 'guest');
            self::fail('short questions must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('between 3 and 1000', $exception->getMessage());
        }

        try {
            $service->ask($scope, 'staff', 'Summarize this.', ['blob' => str_repeat('x', AssistantService::MAX_CONTEXT_BYTES)], 'staff-1');
            self::fail('oversized context must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('too large', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $service->ask($scope, 'other', 'Summarize this.', [], 'staff-1');
    }
}

/** CacheInterface whose get/set always throw, for the swallowed arms. */
final class ThrowingCache implements \Siro\Core\Cache\CacheInterface
{
    public function boot(string $basePath): void
    {
    }

    public function reset(): void
    {
    }

    public function resetRequestState(): void
    {
    }

    public function requestStatus(): array
    {
        return [];
    }

    public function get(string $key): mixed
    {
        throw new \RuntimeException('cache down');
    }

    public function set(string $key, mixed $value, int $ttl = 60): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function remember(string $key, int $ttl, callable $callback): mixed
    {
        throw new \RuntimeException('cache down');
    }

    public function forget(string $key): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function has(string $key): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function flush(string $prefix = ''): int
    {
        throw new \RuntimeException('cache down');
    }

    public function flushQueryBuilderTable(string $table): int
    {
        throw new \RuntimeException('cache down');
    }
}
