<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SkeletonPostController;
use App\Models\Post;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** SkeletonPostController — admin-console post CRUD. */
final class SkeletonPostControllerTest extends TestCase
{
    private SkeletonPostController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new SkeletonPostController();
    }

    private function req(array $body = [], array $params = [], array $query = []): Request
    {
        $request = new Request('POST', '/console/posts', $query, [], $body);
        if ($params !== []) {
            $request->setParams($params);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    private function seedPost(string $title, string $status = 'draft', ?string $slug = null): Post
    {
        return Post::create([
            'title' => $title,
            'slug' => $slug ?? strtolower(str_replace(' ', '-', $title)),
            'status' => $status,
        ]);
    }

    public function testIndexListsSearchesFiltersAndPaginates(): void
    {
        $this->seedPost('Hello World', 'published');
        $this->seedPost('Hello Again', 'published');
        $this->seedPost('Draft Notes', 'draft');

        $all = $this->controller->index($this->req([], [], []));
        self::assertSame(200, $all->statusCode());
        self::assertSame(3, (int) ($all->payload()['meta']['total'] ?? 0));

        $search = $this->controller->index($this->req([], [], ['search' => 'Hello']));
        self::assertSame(2, (int) ($search->payload()['meta']['total'] ?? 0));

        $q = $this->controller->index($this->req([], [], ['q' => 'Notes']));
        self::assertSame(1, (int) ($q->payload()['meta']['total'] ?? 0));

        $draft = $this->controller->index($this->req([], [], ['status' => 'draft']));
        self::assertSame(1, (int) ($draft->payload()['meta']['total'] ?? 0));

        $page = $this->controller->index($this->req([], [], ['per_page' => 2, 'page' => 2]));
        self::assertSame(1, count(self::data($page)));
        self::assertSame(2, (int) ($page->payload()['meta']['last_page'] ?? 0));
    }

    public function testShowHappyAndMissing(): void
    {
        $post = $this->seedPost('Hello World', 'published');
        $ok = $this->controller->show($this->req([], ['id' => (string) $post->getAttribute('id')]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame('Hello World', self::data($ok)['title']);
        self::assertSame('hello-world', self::data($ok)['slug']);
        self::assertNull(self::data($ok)['image']);
        self::assertFalse(self::data($ok)['featured']);

        $missing = $this->controller->show($this->req([], ['id' => '999999']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testStoreHappyDefaultsAndGuards(): void
    {
        $created = $this->controller->store($this->req([
            'title' => 'My First Post', 'content' => 'Body', 'status' => 'published',
            'cover_image' => 'https://cdn.example.com/cover.jpg', 'featured' => true,
            'author_name' => 'Ada',
        ]));
        self::assertSame(201, $created->statusCode());
        $data = self::data($created);
        self::assertSame('my-first-post', $data['slug']);
        self::assertSame('published', $data['status']);
        self::assertNotNull($data['published_at']);
        self::assertSame('https://cdn.example.com/cover.jpg', $data['image']);
        self::assertTrue($data['featured']);
        self::assertSame('Ada', $data['author_name']);

        // Duplicate slug → 422.
        $dupe = $this->controller->store($this->req(['title' => 'My First Post']));
        self::assertSame(422, $dupe->statusCode());
        self::assertStringContainsString('Slug already taken', (string) $dupe->payload()['message']);

        // Unknown status falls back to draft; explicit slug wins over the title.
        $fallback = $this->controller->store($this->req(['title' => 'Second', 'slug' => 'custom-slug', 'status' => 'weird']));
        self::assertSame(201, $fallback->statusCode());
        self::assertSame('custom-slug', self::data($fallback)['slug']);
        self::assertSame('draft', self::data($fallback)['status']);
        self::assertNull(self::data($fallback)['published_at']);

        // Whitespace-only title: the validator rejects it before the
        // controller's own empty-title check, so that 422 arm is
        // unreachable through validation.
        try {
            $this->controller->store($this->req(['title' => '   ']));
            self::fail('Expected ValidationException for a blank title');
        } catch (\Siro\Core\ValidationException $e) {
            self::assertSame('Validation failed', $e->getMessage());
        }
    }

    public function testUpdateHappyAndGuards(): void
    {
        $post = $this->seedPost('Old Title', 'draft');
        $other = $this->seedPost('Other', 'draft', 'other-slug');
        $id = (string) $post->getAttribute('id');

        $updated = $this->controller->update($this->req([
            'title' => 'New Title', 'excerpt' => 'Short', 'status' => 'published',
            'cover_image' => 'https://cdn.example.com/new.jpg', 'featured' => true,
            'category_id' => 7,
        ], ['id' => $id]));
        self::assertSame(200, $updated->statusCode());
        $data = self::data($updated);
        self::assertSame('New Title', $data['title']);
        self::assertSame('Short', $data['excerpt']);
        self::assertSame('published', $data['status']);
        self::assertNotNull($data['published_at']);
        self::assertSame('https://cdn.example.com/new.jpg', $data['image']);
        self::assertTrue($data['featured']);
        self::assertSame(7, $data['category_id']);

        // Slug taken by another post → 422; own slug is fine.
        $taken = $this->controller->update($this->req(['slug' => 'other-slug'], ['id' => $id]));
        self::assertSame(422, $taken->statusCode());
        $own = $this->controller->update($this->req(['slug' => 'hello-world'], ['id' => (string) $other->getAttribute('id')]));
        // 'other' post keeps its own slug when re-set to a free one.
        self::assertSame(200, $own->statusCode());

        // Empty patch still returns 200 with the current row.
        $noop = $this->controller->update($this->req([], ['id' => $id]));
        self::assertSame(200, $noop->statusCode());
        self::assertSame('New Title', self::data($noop)['title']);

        // Invalid status is ignored; clearing the category works.
        $ignored = $this->controller->update($this->req(['status' => 'weird', 'category_id' => null], ['id' => $id]));
        self::assertSame(200, $ignored->statusCode());
        self::assertSame('published', self::data($ignored)['status']);
        self::assertNull(self::data($ignored)['category_id']);

        $missing = $this->controller->update($this->req(['title' => 'x'], ['id' => '999999']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testDestroyHappyAndMissing(): void
    {
        $post = $this->seedPost('To Delete');
        $id = (string) $post->getAttribute('id');
        $deleted = $this->controller->destroy($this->req([], ['id' => $id]));
        self::assertSame(204, $deleted->statusCode());
        self::assertNull(Post::find((int) $id));

        $missing = $this->controller->destroy($this->req([], ['id' => '999999']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testRowMappingEdgeCases(): void
    {
        $row = SkeletonPostController::row([
            'id' => '5', 'title' => 'T', 'slug' => 't', 'featured' => 1,
            'category_id' => '', 'image' => '', 'published_at' => '',
            'created_at' => null, 'updated_at' => null,
        ]);
        self::assertSame(5, $row['id']);
        self::assertTrue($row['featured']);
        self::assertNull($row['category_id']);
        self::assertNull($row['image']);
        self::assertNull($row['published_at']);
    }
}
