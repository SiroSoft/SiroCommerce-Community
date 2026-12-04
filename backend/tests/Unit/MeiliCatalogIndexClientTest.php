<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Search\Infrastructure\MeiliCatalogIndexClient;
use PHPUnit\Framework\TestCase;
use Siro\Core\HttpResponse;

/**
 * Meilisearch index client over an injected request closure (no network).
 * The real-curl path is covered by SearchIndexProductsCommand tests against
 * the local stub server.
 */
final class MeiliCatalogIndexClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $calls = [];

    private function client(?string $taskBody = null): MeiliCatalogIndexClient
    {
        $calls = &$this->calls;
        return new MeiliCatalogIndexClient('https://meili.example.test', 'key-1', static function (string $method, string $url, ?string $json, array $headers) use (&$calls, $taskBody): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'json' => $json, 'headers' => $headers];
            return new HttpResponse(202, $taskBody ?? '{"taskUid":42}', '');
        });
    }

    public function testDeleteCreateSettingsAndDocumentsHitExpectedPaths(): void
    {
        $client = $this->client();
        self::assertSame(202, $client->deleteIndex()->status());
        self::assertSame(202, $client->createIndex()->status());
        self::assertSame(202, $client->updateSettings(['searchableAttributes' => ['name']])->status());
        self::assertSame(202, $client->addDocuments([['id' => 'p-1', 'name' => 'Shirt']])->status());

        self::assertSame('DELETE', $this->calls[0]['method']);
        self::assertSame('https://meili.example.test/indexes/siro_products', $this->calls[0]['url']);
        self::assertSame('POST', $this->calls[1]['method']);
        self::assertSame('{"uid":"siro_products","primaryKey":"id"}', $this->calls[1]['json']);
        self::assertSame('PATCH', $this->calls[2]['method']);
        self::assertStringContainsString('/settings', (string) $this->calls[2]['url']);
        self::assertSame('POST', $this->calls[3]['method']);
        self::assertStringContainsString('/documents', (string) $this->calls[3]['url']);
        self::assertSame('Bearer key-1', $this->calls[0]['headers']['Authorization']);
        self::assertSame('application/json', $this->calls[0]['headers']['Content-Type']);
    }

    public function testBaseUrlTrailingSlashIsNormalized(): void
    {
        $calls = [];
        $client = new MeiliCatalogIndexClient('https://meili.example.test/', 'k', static function (string $method, string $url) use (&$calls): HttpResponse {
            $calls[] = $url;
            return new HttpResponse(200, '{}', '');
        });
        $client->deleteIndex();
        self::assertSame(['https://meili.example.test/indexes/siro_products'], $calls);
    }

    public function testWaitTaskReturnsWhenSucceeded(): void
    {
        $polls = 0;
        $client = new MeiliCatalogIndexClient('https://meili.example.test', 'k', static function () use (&$polls): HttpResponse {
            $polls++;
            return new HttpResponse(200, '{"taskUid":7,"status":"succeeded"}', '');
        });
        $client->waitTask(7, 5.0);
        self::assertSame(1, $polls);
    }

    public function testWaitTaskRetriesWhileEnqueuedThenSucceeds(): void
    {
        $polls = 0;
        $client = new MeiliCatalogIndexClient('https://meili.example.test', 'k', static function () use (&$polls): HttpResponse {
            $polls++;
            return new HttpResponse(200, $polls < 3 ? '{"status":"enqueued"}' : '{"status":"succeeded"}', '');
        });
        $client->waitTask(9, 5.0);
        self::assertSame(3, $polls);
    }

    public function testWaitTaskThrowsWithProviderErrorOnFailure(): void
    {
        $client = new MeiliCatalogIndexClient('https://meili.example.test', 'k', static fn (): HttpResponse => new HttpResponse(200, '{"status":"failed","error":{"message":"index corrupt"}}', ''));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Meilisearch task failed: index corrupt');
        $client->waitTask(3, 5.0);
    }

    public function testWaitTaskThrowsWithDefaultMessageWhenErrorHasNoMessage(): void
    {
        $client = new MeiliCatalogIndexClient('https://meili.example.test', 'k', static fn (): HttpResponse => new HttpResponse(200, '{"status":"canceled"}', ''));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Meilisearch task failed: task failed');
        $client->waitTask(3, 5.0);
    }

    public function testWaitTaskTimesOutWhenTaskNeverSettles(): void
    {
        $client = new MeiliCatalogIndexClient('https://meili.example.test', 'k', static fn (): HttpResponse => new HttpResponse(200, '{"status":"processing"}', ''));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Meilisearch task timed out');
        $client->waitTask(3, 1.0);
    }

    public function testWaitTaskIgnoresNon2xxPollResponses(): void
    {
        $polls = 0;
        $client = new MeiliCatalogIndexClient('https://meili.example.test', 'k', static function () use (&$polls): HttpResponse {
            $polls++;
            return $polls === 1
                ? new HttpResponse(503, 'busy', '')
                : new HttpResponse(200, '{"status":"succeeded"}', '');
        });
        $client->waitTask(5, 5.0);
        self::assertSame(2, $polls);
    }
}
