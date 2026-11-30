<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Ai\Application\AiSuggestionService;
use App\Modules\Ai\Application\AssistantService;
use App\Modules\Ai\Application\QuestionLanguageDetector;
use App\Modules\Ai\Contracts\AiAuditWriter;
use App\Modules\Ai\Contracts\AiCostLedger;
use App\Modules\Ai\Contracts\AiSuggestionGateway;
use App\Modules\Ai\Contracts\AiSuggestionRequest;
use App\Modules\Ai\Contracts\AiSuggestionResult;
use App\Support\CommerceScope;
use PHPUnit\Framework\TestCase;
use Siro\Core\Cache;
use Siro\Core\Cache\CacheInterface;

final class AssistantLanguageBudgetTest extends TestCase
{
    public function testDetectorIdentifiesSupportedLanguagesWithoutAnotherModelCall(): void
    {
        $detector = new QuestionLanguageDetector();
        $languages = ['en', 'vi', 'ja', 'de', 'zh'];

        self::assertSame('en', $detector->detect('What is the price?', $languages));
        self::assertSame('vi', $detector->detect('Giá bao nhiêu?', $languages));
        self::assertSame('vi', $detector->detect('gia bao nhieu', $languages));
        self::assertSame('de', $detector->detect('Was kostet das?', $languages));
        self::assertSame('ja', $detector->detect('この商品の価格はいくらですか？', $languages));
        self::assertSame('zh', $detector->detect('这个商品的价格是多少？', $languages));
        self::assertNull($detector->detect('Bonjour, quel est le prix ?', $languages));
    }

    public function testDetectedEnglishQuestionSkipsTranslationEvenWhenScopeIsVietnamese(): void
    {
        $calls = new \ArrayObject();
        /** @var AiCostLedger&object{reserved: list<int>} $ledger */
        $ledger = $this->ledger();
        $assistant = $this->assistant($calls, $ledger);

        $result = $assistant->ask(
            new CommerceScope('store-1', 'web', 'vi', 'VND', 'tenant-1'),
            'shopper',
            'What is the price?',
            [],
            'guest',
        );

        self::assertSame('available', $result['status']);
        self::assertCount(1, $calls);
        self::assertSame('assistant.shopper', $calls[0]->task);
        self::assertSame(25, $calls[0]->maxCostMinor);
        self::assertSame([25], $ledger->reserved);
    }

    public function testTranslationCallsCarryBudgetAndRepeatedTextUsesCache(): void
    {
        $cache = new ArrayCache();
        Cache::setInstance($cache);
        try {
            $calls = new \ArrayObject();
            /** @var AiCostLedger&object{reserved: list<int>} $ledger */
            $ledger = $this->ledger();
            $assistant = $this->assistant($calls, $ledger);
            $scope = new CommerceScope('store-1', 'web', 'en', 'USD', 'tenant-1');

            $first = $assistant->ask($scope, 'shopper', 'Giá bao nhiêu?', [], 'guest');
            self::assertSame('available', $first['status']);
            self::assertCount(3, $calls);
            self::assertSame(AssistantService::TRANSLATE_IN_TASK, $calls[0]->task);
            self::assertSame(10, $calls[0]->maxCostMinor);
            self::assertSame('assistant.shopper', $calls[1]->task);
            self::assertSame(25, $calls[1]->maxCostMinor);
            self::assertSame(AssistantService::TRANSLATE_OUT_TASK, $calls[2]->task);
            self::assertSame(10, $calls[2]->maxCostMinor);
            self::assertSame([10, 25, 10], $ledger->reserved);

            $second = $assistant->ask($scope, 'shopper', 'Giá bao nhiêu?', [], 'guest');
            self::assertSame('available', $second['status']);
            self::assertCount(4, $calls);
            self::assertSame('assistant.shopper', $calls[3]->task);
            self::assertSame([10, 25, 10, 25], $ledger->reserved);
        } finally {
            Cache::setInstance(null);
        }
    }

    private function assistant(\ArrayObject $calls, AiCostLedger $ledger): AssistantService
    {
        $gateway = new class($calls) implements AiSuggestionGateway {
            public function __construct(private readonly \ArrayObject $calls)
            {
            }

            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                $this->calls->append($request);
                $suggestion = $request->task === AssistantService::TRANSLATE_IN_TASK
                    ? ['text' => 'What is the price?']
                    : ($request->task === AssistantService::TRANSLATE_OUT_TASK ? ['text' => 'Giá bao nhiêu?'] : ['answer' => 'Grounded answer']);

                return new AiSuggestionResult('available', $suggestion);
            }
        };
        $audit = new class implements AiAuditWriter {
            public function record(string $tenantId, string $actorId, string $task, string $status, array $metadata = []): void
            {
            }
        };

        return new AssistantService(new AiSuggestionService($gateway, $ledger, $audit));
    }

    /** @return AiCostLedger&object{reserved: list<int>} */
    private function ledger(): AiCostLedger
    {
        return new class implements AiCostLedger {
            /** @var list<int> */
            public array $reserved = [];

            public function remainingMinor(string $tenantId): int
            {
                return 1000;
            }

            public function reserveMinor(string $tenantId, int $amountMinor): bool
            {
                $this->reserved[] = $amountMinor;

                return true;
            }
        };
    }
}

final class ArrayCache implements CacheInterface
{
    /** @var array<string, mixed> */
    private array $values = [];

    public function boot(string $basePath): void
    {
    }

    public function reset(): void
    {
        $this->values = [];
    }

    public function resetRequestState(): void
    {
    }

    public function requestStatus(): array
    {
        return ['status' => 'MISS'];
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl = 60): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    public function remember(string $key, int $ttl, callable $callback): mixed
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        $value = $callback();
        $this->values[$key] = $value;

        return $value;
    }

    public function forget(string $key): bool
    {
        unset($this->values[$key]);

        return true;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function flush(string $prefix = ''): int
    {
        if ($prefix === '') {
            $count = count($this->values);
            $this->values = [];

            return $count;
        }
        $count = 0;
        foreach (array_keys($this->values) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->values[$key]);
                $count++;
            }
        }

        return $count;
    }

    public function flushQueryBuilderTable(string $table): int
    {
        return $this->flush('qb:' . $table . ':');
    }
}
