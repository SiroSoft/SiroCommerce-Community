<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CmsController;
use App\Modules\Cms\Application\CmsService;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * CmsController: index/store/update/block/updateBlock/menu/preview/
 * revisions/diff/autosave/merge/publish/restore over the real store.
 * show() is already covered elsewhere.
 */
final class CmsControllerTest extends TestCase
{
    private CmsController $controller;

    /** @var array<string, string> */
    private array $scopeHeaders = [
        'X-Store-Id' => 'default', 'X-Channel-Id' => 'default',
        'X-Locale' => 'en', 'X-Currency' => 'VND',
    ];

    /** @var array<string, string> */
    private array $owner = ['id' => 'actor-1', 'role' => 'owner'];

    /** @var array<string, string> */
    private array $viewer = ['id' => 'actor-2', 'role' => 'viewer'];

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $this->controller = new CmsController(Container::getInstance()->make(CmsService::class));
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers @param array<string, mixed> $params @param array<string, mixed>|null $user */
    private function req(array $body = [], array $headers = [], array $params = [], ?array $user = null): Request
    {
        $request = new Request('POST', '/cms', [], $headers, $body);
        if ($params !== []) {
            $request->setParams($params);
        }
        if ($user !== null) {
            $request->setUser($user);
        }
        return $request;
    }

    private function scoped(array $body = [], array $params = [], ?array $user = null, array $extraHeaders = []): Request
    {
        return $this->req($body, array_merge($this->scopeHeaders, $extraHeaders), $params, $user);
    }

    /** @return array<string, mixed> */
    private function createPage(string $slug = 'about-us', string $title = 'About Us'): array
    {
        $response = $this->controller->store($this->scoped(['slug' => $slug, 'title' => $title, 'body' => 'Hello']));
        self::assertSame(201, $response->statusCode(), (string) json_encode($response->payload()));
        return $response->payload()['data'];
    }

    /** @return array<int, array<string, mixed>> */
    private function revisionsOf(string $pageId): array
    {
        $response = $this->controller->revisions($this->scoped([], ['type' => 'page', 'id' => $pageId], $this->owner));
        self::assertSame(200, $response->statusCode());
        return $response->payload()['data'];
    }

    // ------------------------------------------------------------------ index

    public function testIndexListsPages(): void
    {
        $this->createPage();
        $response = $this->controller->index($this->scoped());
        self::assertSame(200, $response->statusCode());
        self::assertCount(1, $response->payload()['data']);
        self::assertSame('about-us', $response->payload()['data'][0]['slug']);
    }

    public function testIndexRejectsBadScope(): void
    {
        $response = $this->controller->index($this->req());
        self::assertSame(400, $response->statusCode());
    }

    public function testIndexForbiddenForViewer(): void
    {
        $response = $this->controller->index($this->scoped([], [], $this->viewer));
        self::assertSame(403, $response->statusCode());
    }

    // ------------------------------------------------------------------ store

    public function testStoreCreatesPage(): void
    {
        $page = $this->createPage('contact', 'Contact');
        self::assertSame('contact', $page['slug']);
        self::assertSame('draft', $page['status']);
        $rows = Database::select('SELECT slug, status FROM cms_pages WHERE id = ?', [$page['id']]);
        self::assertCount(1, $rows);
    }

    public function testStoreRejectsInvalidStatus(): void
    {
        $response = $this->controller->store($this->scoped(['slug' => 'x', 'title' => 'X', 'status' => 'bogus']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid page status', (string) json_encode($response->payload()));
    }

    public function testStoreRejectsBadScope(): void
    {
        $response = $this->controller->store($this->req(['slug' => 'x', 'title' => 'X']));
        self::assertSame(400, $response->statusCode());
    }

    public function testStoreForbiddenForViewer(): void
    {
        $response = $this->controller->store($this->scoped(['slug' => 'x', 'title' => 'X'], [], $this->viewer));
        self::assertSame(403, $response->statusCode());
    }

    // ----------------------------------------------------------------- update

    public function testUpdateUpdatesPage(): void
    {
        $page = $this->createPage();
        $response = $this->controller->update($this->scoped(['title' => 'About Us 2'], ['id' => $page['id']], $this->owner));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('About Us 2', $response->payload()['data']['title']);
        self::assertSame(2, (int) $response->payload()['data']['version']);
    }

    public function testUpdateReturns404ForMissing(): void
    {
        $response = $this->controller->update($this->scoped(['title' => 'X'], ['id' => 'no-such-page'], $this->owner));
        self::assertSame(404, $response->statusCode());
    }

    public function testUpdateRejectsInvalidStatus(): void
    {
        $page = $this->createPage();
        $response = $this->controller->update($this->scoped(['status' => 'bogus'], ['id' => $page['id']], $this->owner));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateToPublishedSetsPublishedAt(): void
    {
        $page = $this->createPage();
        $response = $this->controller->update($this->scoped(['status' => 'published'], ['id' => $page['id']], $this->owner));
        self::assertSame(200, $response->statusCode());
        self::assertNotNull($response->payload()['data']['published_at']);
    }

    // ------------------------------------------------------------------ block

    public function testBlockAddsBlock(): void
    {
        $page = $this->createPage();
        $response = $this->controller->block($this->scoped(['type' => 'text', 'content' => 'Hi'], ['id' => $page['id']], $this->owner));
        self::assertSame(201, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('text', $response->payload()['data']['type']);
        $rows = Database::select('SELECT id FROM cms_blocks WHERE page_id = ?', [$page['id']]);
        self::assertCount(1, $rows);
    }

    public function testBlockReturns404ForMissingPage(): void
    {
        $response = $this->controller->block($this->scoped(['type' => 'text', 'content' => 'Hi'], ['id' => 'no-such-page'], $this->owner));
        self::assertSame(404, $response->statusCode());
    }

    public function testBlockRejectsInvalidStatus(): void
    {
        $page = $this->createPage();
        $response = $this->controller->block($this->scoped(['type' => 'text', 'content' => 'Hi', 'status' => 'bogus'], ['id' => $page['id']], $this->owner));
        self::assertSame(422, $response->statusCode());
    }

    public function testBlockRejectsInvalidType(): void
    {
        $page = $this->createPage();
        $response = $this->controller->block($this->scoped(['type' => 'bogus', 'content' => 'Hi'], ['id' => $page['id']], $this->owner));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Unsupported block type', (string) json_encode($response->payload()));
    }

    public function testUpdateBlockUpdates(): void
    {
        $page = $this->createPage();
        $block = $this->controller->block($this->scoped(['type' => 'text', 'content' => 'Hi'], ['id' => $page['id']], $this->owner))->payload()['data'];
        $response = $this->controller->updateBlock($this->scoped(['content' => 'Hello again'], ['id' => $block['id']], $this->owner));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('Hello again', $response->payload()['data']['content']);
    }

    public function testUpdateBlockReturns404(): void
    {
        $response = $this->controller->updateBlock($this->scoped(['content' => 'Hi'], ['id' => 'no-such-block'], $this->owner));
        self::assertSame(404, $response->statusCode());
    }

    // ------------------------------------------------------------------- menu

    public function testMenuReturns404ForMissing(): void
    {
        $response = $this->controller->menu($this->scoped([], ['key' => 'no-such-menu']));
        self::assertSame(404, $response->statusCode());
    }

    public function testMenuReturnsPublishedMenu(): void
    {
        Database::connection()->prepare('INSERT INTO cms_menus (id, key, locale, status, version) VALUES (?, ?, ?, ?, ?)')->execute(['menu-1', 'main', 'en', 'published', 1]);
        Database::connection()->prepare('INSERT INTO cms_menu_items (id, menu_id, label, target, target_type, parent_id, sort, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute(['item-1', 'menu-1', 'Home', '/', 'path', null, 0, 'published']);
        $response = $this->controller->menu($this->scoped([], ['key' => 'main']));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertCount(1, $response->payload()['data']['items']);
        self::assertSame('Home', $response->payload()['data']['items'][0]['label']);
    }

    // ---------------------------------------------------------------- preview

    public function testPreviewReturnsPage(): void
    {
        $page = $this->createPage();
        $response = $this->controller->preview($this->scoped([], ['id' => $page['id']], $this->owner));
        self::assertSame(200, $response->statusCode());
        self::assertSame('about-us', $response->payload()['data']['slug']);
    }

    public function testPreviewReturns404(): void
    {
        $response = $this->controller->preview($this->scoped([], ['id' => 'no-such-page'], $this->owner));
        self::assertSame(404, $response->statusCode());
    }

    // ------------------------------------------------------- revisions and diff

    public function testRevisionsListsRevisions(): void
    {
        $page = $this->createPage();
        $this->controller->update($this->scoped(['title' => 'About Us 2'], ['id' => $page['id']], $this->owner));
        $revisions = $this->revisionsOf($page['id']);
        self::assertCount(2, $revisions);
        self::assertSame(2, (int) $revisions[0]['version']);
        self::assertSame(1, (int) $revisions[1]['version']);
    }

    public function testDiffShowsChanges(): void
    {
        $page = $this->createPage();
        $this->controller->update($this->scoped(['title' => 'About Us 2'], ['id' => $page['id']], $this->owner));
        $revisions = $this->revisionsOf($page['id']);
        $response = $this->controller->diff($this->scoped([], ['type' => 'page', 'id' => $page['id'], 'from' => $revisions[1]['id'], 'to' => $revisions[0]['id']], $this->owner));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        $fields = array_column($response->payload()['data']['changes'], 'field');
        self::assertContains('title', $fields);
    }

    public function testDiffRejectsUnknownRevision(): void
    {
        $page = $this->createPage();
        $response = $this->controller->diff($this->scoped([], ['type' => 'page', 'id' => $page['id'], 'from' => 'nope-1', 'to' => 'nope-2'], $this->owner));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('same commerce scope', (string) json_encode($response->payload()));
    }

    // --------------------------------------------------------------- autosave

    public function testAutosaveSucceeds(): void
    {
        $page = $this->createPage();
        $response = $this->controller->autosave($this->scoped(
            ['title' => 'Autosaved Title'], ['id' => $page['id']], $this->owner,
            ['Idempotency-Key' => 'autosave-1']
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame(2, (int) $response->payload()['data']['version']);
    }

    public function testAutosaveRejectsMissingKey(): void
    {
        $page = $this->createPage();
        $response = $this->controller->autosave($this->scoped(['title' => 'X'], ['id' => $page['id']], $this->owner));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) json_encode($response->payload()));
    }

    public function testAutosaveRejectsStaleVersion(): void
    {
        $page = $this->createPage();
        $response = $this->controller->autosave($this->scoped(
            ['title' => 'X', 'expected_version' => 99], ['id' => $page['id']], $this->owner,
            ['Idempotency-Key' => 'autosave-2']
        ));
        self::assertSame(409, $response->statusCode());
    }

    public function testAutosaveReturns404(): void
    {
        $response = $this->controller->autosave($this->scoped(
            ['title' => 'X'], ['id' => 'no-such-page'], $this->owner,
            ['Idempotency-Key' => 'autosave-3']
        ));
        self::assertSame(404, $response->statusCode());
    }

    // ------------------------------------------------------------------ merge

    public function testMergeRestoresRevision(): void
    {
        $page = $this->createPage();
        $this->controller->update($this->scoped(['title' => 'About Us 2'], ['id' => $page['id']], $this->owner));
        $revisions = $this->revisionsOf($page['id']);
        $response = $this->controller->merge($this->scoped(
            [], ['id' => $page['id'], 'revision' => $revisions[1]['id']], $this->owner,
            ['Idempotency-Key' => 'merge-1']
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('About Us', $response->payload()['data']['title']);
    }

    public function testMergeRejectsUnknownRevision(): void
    {
        $page = $this->createPage();
        $response = $this->controller->merge($this->scoped(
            [], ['id' => $page['id'], 'revision' => 'nope'], $this->owner,
            ['Idempotency-Key' => 'merge-2']
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('revision not found', (string) json_encode($response->payload()));
    }

    // ---------------------------------------------------------------- publish

    public function testPublishPublishesPage(): void
    {
        $page = $this->createPage();
        $response = $this->controller->publish($this->scoped(
            [], ['id' => $page['id']], $this->owner,
            ['Idempotency-Key' => 'publish-1']
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('published', $response->payload()['data']['status']);
        self::assertNotNull($response->payload()['data']['published_at']);
    }

    public function testPublishReturns404(): void
    {
        $response = $this->controller->publish($this->scoped(
            [], ['id' => 'no-such-page'], $this->owner,
            ['Idempotency-Key' => 'publish-2']
        ));
        self::assertSame(404, $response->statusCode());
    }

    public function testPublishRejectsMissingKey(): void
    {
        $page = $this->createPage();
        $response = $this->controller->publish($this->scoped([], ['id' => $page['id']], $this->owner));
        self::assertSame(422, $response->statusCode());
    }

    // ---------------------------------------------------------------- restore

    public function testRestoreRestoresRevision(): void
    {
        $page = $this->createPage();
        $this->controller->update($this->scoped(['title' => 'About Us 2'], ['id' => $page['id']], $this->owner));
        $revisions = $this->revisionsOf($page['id']);
        $response = $this->controller->restore($this->scoped(
            [], ['id' => $page['id'], 'revision' => $revisions[1]['id']], $this->owner,
            ['Idempotency-Key' => 'restore-1']
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('About Us', $response->payload()['data']['title']);
    }

    public function testRestoreRejectsUnknownRevision(): void
    {
        $page = $this->createPage();
        $response = $this->controller->restore($this->scoped(
            [], ['id' => $page['id'], 'revision' => 'nope'], $this->owner,
            ['Idempotency-Key' => 'restore-2']
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('revision not found', (string) json_encode($response->payload()));
    }
}
