<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SkeletonTagController;
use App\Models\Tag;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** SkeletonTagController — admin-console tag CRUD. */
final class SkeletonTagControllerTest extends TestCase
{
    private SkeletonTagController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new SkeletonTagController();
    }

    private function req(array $body = [], array $params = [], array $query = []): Request
    {
        $request = new Request('POST', '/console/tags', $query, [], $body);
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

    private function seedTag(string $name, string $color = ''): Tag
    {
        return Tag::create([
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)),
            'color' => $color,
        ]);
    }

    public function testIndexListsSearchesAndPaginates(): void
    {
        $this->seedTag('Summer', '#f59e0b');
        $this->seedTag('Winter');
        $this->seedTag('Summer Sale');

        $all = $this->controller->index($this->req([], [], []));
        self::assertSame(200, $all->statusCode());
        self::assertSame(3, (int) ($all->payload()['meta']['total'] ?? 0));

        $search = $this->controller->index($this->req([], [], ['search' => 'Summer']));
        self::assertSame(2, (int) ($search->payload()['meta']['total'] ?? 0));

        $q = $this->controller->index($this->req([], [], ['q' => 'Winter']));
        self::assertSame(1, (int) ($q->payload()['meta']['total'] ?? 0));

        $page = $this->controller->index($this->req([], [], ['per_page' => 2, 'page' => 2]));
        self::assertSame(1, count(self::data($page)));
    }

    public function testShowHappyAndMissing(): void
    {
        $tag = $this->seedTag('Summer', '#f59e0b');
        $ok = $this->controller->show($this->req([], ['id' => (string) $tag->getAttribute('id')]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame('Summer', self::data($ok)['name']);
        self::assertSame('#f59e0b', self::data($ok)['color']);

        $missing = $this->controller->show($this->req([], ['id' => '999999']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testStoreHappyAndGuards(): void
    {
        $created = $this->controller->store($this->req(['name' => 'New Season', 'color' => '#22c55e']));
        self::assertSame(201, $created->statusCode());
        $data = self::data($created);
        self::assertSame('new-season', $data['slug']);
        self::assertSame('#22c55e', $data['color']);

        // No color → null in the row; duplicate slug → 422.
        $plain = $this->controller->store($this->req(['name' => 'Plain']));
        self::assertSame(201, $plain->statusCode());
        self::assertNull(self::data($plain)['color']);

        $dupe = $this->controller->store($this->req(['name' => 'New Season']));
        self::assertSame(422, $dupe->statusCode());

        // Blank name is rejected by the validator, so the controller's
        // own empty-name 422 arm is unreachable through validation.
        try {
            $this->controller->store($this->req(['name' => '   ']));
            self::fail('Expected ValidationException for a blank name');
        } catch (\Siro\Core\ValidationException $e) {
            self::assertSame('Validation failed', $e->getMessage());
        }
    }

    public function testUpdateHappyAndGuards(): void
    {
        $tag = $this->seedTag('Old', '#111111');
        $other = $this->seedTag('Other');
        $id = (string) $tag->getAttribute('id');

        $updated = $this->controller->update($this->req([
            'name' => 'New Name', 'color' => '#abcdef',
        ], ['id' => $id]));
        self::assertSame(200, $updated->statusCode());
        self::assertSame('New Name', self::data($updated)['name']);
        self::assertSame('#abcdef', self::data($updated)['color']);

        // Slug taken by another tag → 422; own slug is fine.
        $taken = $this->controller->update($this->req(['slug' => 'other'], ['id' => $id]));
        self::assertSame(422, $taken->statusCode());
        $own = $this->controller->update($this->req(['slug' => 'old'], ['id' => $id]));
        self::assertSame(200, $own->statusCode());

        // Empty patch still returns 200 with the current row.
        $noop = $this->controller->update($this->req([], ['id' => $id]));
        self::assertSame(200, $noop->statusCode());
        self::assertSame('New Name', self::data($noop)['name']);

        $missing = $this->controller->update($this->req(['name' => 'x'], ['id' => '999999']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testDestroyHappyAndMissing(): void
    {
        $tag = $this->seedTag('To Delete');
        $id = (string) $tag->getAttribute('id');
        $deleted = $this->controller->destroy($this->req([], ['id' => $id]));
        self::assertSame(204, $deleted->statusCode());
        self::assertNull(Tag::find((int) $id));

        $missing = $this->controller->destroy($this->req([], ['id' => '999999']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testRowMappingEdgeCases(): void
    {
        $row = SkeletonTagController::row([
            'id' => '4', 'name' => 'T', 'slug' => 't', 'color' => '',
        ]);
        self::assertSame(4, $row['id']);
        self::assertNull($row['color']);
    }
}
