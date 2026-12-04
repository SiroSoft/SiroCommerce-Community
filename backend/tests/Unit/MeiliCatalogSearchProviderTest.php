<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Search\Infrastructure\MeiliCatalogSearchProvider;
use Siro\Core\HttpResponse;
use Tests\TestCase;

/** MeiliCatalogSearchProvider — closure injection + real curl send(). */
final class MeiliCatalogSearchProviderTest extends TestCase
{
    private function provider(?\Closure $request = null, ?string $baseUrl = 'http://127.0.0.1:18951', ?string $apiKey = 'key'): MeiliCatalogSearchProvider
    {
        return new MeiliCatalogSearchProvider($request, $baseUrl, $apiKey);
    }

    public function testMissingBaseOrKeyReturnsNull(): void
    {
        $provider = new MeiliCatalogSearchProvider(null, '', '');
        self::assertNull($provider->search('widget', [], 10, 0));
        $noKey = new MeiliCatalogSearchProvider(null, 'http://127.0.0.1:18951', '');
        self::assertNull($noKey->search('widget', [], 10, 0));
    }

    public function testInvalidBaseUrlAndSchemeReturnNull(): void
    {
        $badUrl = new MeiliCatalogSearchProvider(null, 'not a url', 'key');
        self::assertNull($badUrl->search('widget', [], 10, 0));
        $ftp = new MeiliCatalogSearchProvider(null, 'ftp://127.0.0.1:18951', 'key');
        self::assertNull($ftp->search('widget', [], 10, 0));
    }

    public function testNonHttpResponseReturnsNull(): void
    {
        $provider = $this->provider(static fn (): ?HttpResponse => null);
        self::assertNull($provider->search('widget', [], 10, 0));
    }

    public function testNon2xxReturnsNull(): void
    {
        $provider = $this->provider(static fn (): HttpResponse => new HttpResponse(500, '{"message":"boom"}', ''));
        self::assertNull($provider->search('widget', [], 10, 0));
    }

    public function testMalformedBodyReturnsNull(): void
    {
        $raw = $this->provider(static fn (): HttpResponse => new HttpResponse(200, 'not-json', ''));
        self::assertNull($raw->search('widget', [], 10, 0));
        $noHits = $this->provider(static fn (): HttpResponse => new HttpResponse(200, '{"hits":"nope"}', ''));
        self::assertNull($noHits->search('widget', [], 10, 0));
    }

    public function testHitsMappingAndTotal(): void
    {
        $provider = $this->provider(static fn (): HttpResponse => new HttpResponse(200, json_encode([
            'hits' => [
                ['id' => 'p-1'], ['id' => 7], ['id' => ''], ['no-id' => true], 'plain-string',
            ],
            'estimatedTotalHits' => 99,
        ]), ''));
        $result = $provider->search('widget', [], 10, 0);
        self::assertSame(['p-1', '7'], $result['ids']);
        self::assertSame(99, (int) $result['total']);
    }

    public function testTotalFallsBackToHitCount(): void
    {
        $noTotal = $this->provider(static fn (): HttpResponse => new HttpResponse(200, json_encode([
            'hits' => [['id' => 'p-1'], ['id' => 'p-2']],
        ]), ''));
        $result = $noTotal->search('widget', [], 10, 0);
        self::assertSame(2, (int) $result['total']);

        $nonNumeric = $this->provider(static fn (): HttpResponse => new HttpResponse(200, json_encode([
            'hits' => [['id' => 'p-1']],
            'estimatedTotalHits' => 'many',
        ]), ''));
        self::assertSame(1, (int) $nonNumeric->search('widget', [], 10, 0)['total']);
    }

    public function testTransportThrowReturnsNull(): void
    {
        $provider = $this->provider(static function (): HttpResponse {
            throw new \RuntimeException('transport down');
        });
        self::assertNull($provider->search('widget', [], 10, 0));
    }

    // ------------------------------------------------------------ real send()

    /**
     * Throwaway php -S server answering the Meili search path with a fixed
     * hits payload. Returns [process, port].
     *
     * @return array{0: resource, 1: int}
     */
    private function startSearchServer(): array
    {
        $dir = sys_get_temp_dir() . '/siro-meili-search-' . getmypid();
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $router = $dir . '/router.php';
        file_put_contents($router, <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode(['hits' => [['id' => 'p-1'], ['id' => 'p-2']], 'estimatedTotalHits' => 2]);
PHP);
        foreach ([18951, 18952, 18953, 18954, 18955] as $port) {
            $proc = proc_open(
                ['php8.3', '-S', '127.0.0.1:' . $port, $router],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
            );
            if (!is_resource($proc)) continue;
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline) {
                $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
                $body = @file_get_contents('http://127.0.0.1:' . $port . '/indexes/siro_products/search', false, $context);
                if (is_string($body) && str_contains($body, 'estimatedTotalHits')) {
                    return [$proc, $port];
                }
                usleep(100000);
            }
            proc_terminate($proc);
            proc_close($proc);
        }
        self::fail('Meili search stub server did not become ready');
    }

    public function testSendViaCurlAgainstLocalServer(): void
    {
        [$proc, $port] = $this->startSearchServer();
        try {
            $provider = new MeiliCatalogSearchProvider(null, 'http://127.0.0.1:' . $port, 'key');
            $result = $provider->search('widget', [], 10, 0);
            self::assertSame(['p-1', 'p-2'], $result['ids']);
            self::assertSame(2, (int) $result['total']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    public function testSendConnectionRefusedReturnsNull(): void
    {
        // Nothing listens on port 9; curl_exec fails and the outer catch
        // maps the transport failure to null.
        $provider = new MeiliCatalogSearchProvider(null, 'http://127.0.0.1:9', 'key', 0.2);
        self::assertNull($provider->search('widget', [], 10, 0));
    }
}
