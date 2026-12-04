<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SearchSeoController;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Covers the SearchSeoController branches left uncovered after round 2:
 * updateRewrite path/type branches, listTerms, updateSynonym, and the
 * sitemap-settings read/update paths.
 */
final class SearchSeoControllerTest extends TestCase
{
    private SearchSeoController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new SearchSeoController();
    }

    private function req(string $method, array $body = [], array $query = [], array $params = []): Request
    {
        $request = new Request($method, '/seo', $query, [], $body);
        if ($params !== []) $request->setParams($params);
        return $request;
    }

    private function seedRewrite(string $id, string $path = '/old-path', string $target = '/target'): void
    {
        Database::table('url_rewrites')->insert([
            'id' => $id, 'request_path' => $path, 'target_path' => $target, 'redirect_type' => 301,
            'store_id' => 'default', 'channel_id' => 'web',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedSynonym(string $id, string $term = 'shoes', array $syns = ['sneakers']): void
    {
        Database::table('search_synonyms')->insert([
            'id' => $id, 'term' => $term, 'synonyms' => json_encode($syns, JSON_THROW_ON_ERROR),
            'store_id' => 'default', 'channel_id' => 'web',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------ rewrites

    public function testUpdateRewriteChangesRequestPath(): void
    {
        $id = Ids::new();
        $this->seedRewrite($id);
        $response = $this->controller->updateRewrite($this->req('POST', ['request_path' => '/new-path'], [], ['id' => $id]));
        self::assertSame(200, $response->statusCode());
        $row = Database::select('SELECT request_path FROM url_rewrites WHERE id = ?', [$id]);
        self::assertSame('/new-path', $row[0]['request_path']);
    }

    public function testUpdateRewriteRejectsInvalidRequestPath(): void
    {
        $id = Ids::new();
        $this->seedRewrite($id);
        $response = $this->controller->updateRewrite($this->req('POST', ['request_path' => 'no-slash'], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateRewriteChangesRedirectType(): void
    {
        $id = Ids::new();
        $this->seedRewrite($id);
        $response = $this->controller->updateRewrite($this->req('POST', ['redirect_type' => 302], [], ['id' => $id]));
        self::assertSame(200, $response->statusCode());
        $row = Database::select('SELECT redirect_type FROM url_rewrites WHERE id = ?', [$id]);
        self::assertSame(302, (int) $row[0]['redirect_type']);
    }

    public function testUpdateRewriteRejectsInvalidRedirectType(): void
    {
        $id = Ids::new();
        $this->seedRewrite($id);
        $response = $this->controller->updateRewrite($this->req('POST', ['redirect_type' => 307], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateRewriteRejectsInvalidTargetPath(): void
    {
        $id = Ids::new();
        $this->seedRewrite($id);
        $response = $this->controller->updateRewrite($this->req('POST', ['target_path' => 'not-a-path'], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateRewriteRejectsEmptyPatch(): void
    {
        $id = Ids::new();
        $this->seedRewrite($id);
        $response = $this->controller->updateRewrite($this->req('POST', [], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('No changes', (string) json_encode($response->payload()));
    }

    public function testUpdateRewriteMissingRowReturns404(): void
    {
        $response = $this->controller->updateRewrite($this->req('POST', ['request_path' => '/x'], [], ['id' => Ids::new()]));
        self::assertSame(404, $response->statusCode());
    }

    // ------------------------------------------------------------ terms

    public function testListTermsFiltersAndSortsByMisses(): void
    {
        Database::table('search_terms')->insert([
            'id' => Ids::new(), 'term' => 'shoes', 'hits' => 10, 'misses' => 1, 'results_avg' => 5,
            'store_id' => 'default', 'channel_id' => 'web', 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('search_terms')->insert([
            'id' => Ids::new(), 'term' => 'boots', 'hits' => 2, 'misses' => 9, 'results_avg' => 1,
            'store_id' => 'default', 'channel_id' => 'web', 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $byMisses = $this->controller->listTerms($this->req('GET', [], ['sort' => 'misses']));
        self::assertSame(200, $byMisses->statusCode());
        $payload = $byMisses->payload();
        self::assertSame(2, $payload['data']['meta']['total']);
        self::assertSame('boots', $payload['data']['data'][0]['term']);

        $filtered = $this->controller->listTerms($this->req('GET', [], ['q' => 'sho']));
        self::assertSame(1, $filtered->payload()['data']['meta']['total']);
        self::assertSame('shoes', $filtered->payload()['data']['data'][0]['term']);
    }

    // ------------------------------------------------------------ synonyms

    public function testUpdateSynonymChangesTermAndSynonyms(): void
    {
        $id = Ids::new();
        $this->seedSynonym($id);
        $response = $this->controller->updateSynonym($this->req('POST', ['term' => 'boots', 'synonyms' => ['footwear', 'kicks']], [], ['id' => $id]));
        self::assertSame(200, $response->statusCode());
        $row = Database::select('SELECT term, synonyms FROM search_synonyms WHERE id = ?', [$id]);
        self::assertSame('boots', $row[0]['term']);
        self::assertSame(['footwear', 'kicks'], json_decode((string) $row[0]['synonyms'], true));
    }

    public function testUpdateSynonymRejectsInvalidTerm(): void
    {
        $id = Ids::new();
        $this->seedSynonym($id);
        $response = $this->controller->updateSynonym($this->req('POST', ['term' => 'BAD TERM!'], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateSynonymRejectsTooManySynonyms(): void
    {
        $id = Ids::new();
        $this->seedSynonym($id);
        $response = $this->controller->updateSynonym($this->req('POST', ['synonyms' => array_fill(0, 11, 'x')], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateSynonymRejectsNonStringSynonym(): void
    {
        $id = Ids::new();
        $this->seedSynonym($id);
        $response = $this->controller->updateSynonym($this->req('POST', ['synonyms' => [42]], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateSynonymRejectsInvalidSynonymChars(): void
    {
        $id = Ids::new();
        $this->seedSynonym($id);
        $response = $this->controller->updateSynonym($this->req('POST', ['synonyms' => ['ok', 'BAD!']], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateSynonymRejectsEmptyPatch(): void
    {
        $id = Ids::new();
        $this->seedSynonym($id);
        $response = $this->controller->updateSynonym($this->req('POST', [], [], ['id' => $id]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateSynonymMissingRowReturns404(): void
    {
        $response = $this->controller->updateSynonym($this->req('POST', ['term' => 'x'], [], ['id' => Ids::new()]));
        self::assertSame(404, $response->statusCode());
    }

    // ------------------------------------------------------------ sitemaps

    public function testGetSitemapsReturnsStoredSettings(): void
    {
        Database::table('sitemap_settings')->insert([
            'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web',
            'settings_json' => json_encode(['products' => ['frequency' => 'hourly', 'priority' => 0.9]], JSON_THROW_ON_ERROR),
            'version' => 3, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $response = $this->controller->getSitemaps($this->req('GET'));
        self::assertSame(200, $response->statusCode());
        $payload = $response->payload();
        self::assertSame(3, $payload['data']['version']);
        self::assertSame('hourly', $payload['data']['settings']['products']['frequency']);
    }

    public function testGetSitemapsFallsBackToDefaultsOnNonArraySettings(): void
    {
        Database::table('sitemap_settings')->insert([
            'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web',
            'settings_json' => '"just-a-string"',
            'version' => 1, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $response = $this->controller->getSitemaps($this->req('GET'));
        self::assertSame(200, $response->statusCode());
        self::assertSame('daily', $response->payload()['data']['settings']['products']['frequency']);
    }

    public function testUpdateSitemapsBumpsVersionOnSecondSave(): void
    {
        $first = $this->controller->updateSitemaps($this->req('POST', ['products' => ['frequency' => 'daily', 'priority' => 0.8]]));
        self::assertSame(200, $first->statusCode());
        $second = $this->controller->updateSitemaps($this->req('POST', ['products' => ['frequency' => 'weekly', 'priority' => 0.5]]));
        self::assertSame(200, $second->statusCode());

        $row = Database::select('SELECT version, settings_json FROM sitemap_settings');
        self::assertCount(1, $row);
        self::assertSame(2, (int) $row[0]['version']);
        self::assertSame('weekly', json_decode((string) $row[0]['settings_json'], true)['products']['frequency']);

        $read = $this->controller->getSitemaps($this->req('GET'));
        self::assertSame(2, $read->payload()['data']['version']);
    }

    public function testUpdateSitemapsRejectsInvalidFrequencyAndPriority(): void
    {
        $badFreq = $this->controller->updateSitemaps($this->req('POST', ['products' => ['frequency' => 'sometimes', 'priority' => 0.5]]));
        self::assertSame(422, $badFreq->statusCode());
        $badPrio = $this->controller->updateSitemaps($this->req('POST', ['products' => ['frequency' => 'daily', 'priority' => 2]]));
        self::assertSame(422, $badPrio->statusCode());
    }
}
