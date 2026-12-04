<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SkeletonCategoryController;
use App\Models\Category;
use App\Support\Ids;
use App\Support\Skeleton;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** SkeletonCategoryController — admin-console category CRUD (string PKs, numeric console ids). */
final class SkeletonCategoryControllerTest extends TestCase
{
    private SkeletonCategoryController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new SkeletonCategoryController();
    }

    private function req(array $body = [], array $params = [], array $query = []): Request
    {
        $request = new Request('POST', '/console/categories', $query, [], $body);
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

    private function seedCategory(string $name, int $sort = 0, ?string $parentId = null): Category
    {
        return Category::create([
            'id' => Ids::new(),
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)),
            'sort' => $sort,
            'sort_order' => $sort,
            'parent_id' => $parentId,
            'is_active' => 1,
        ]);
    }

    public function testIndexListsSearchesAndPaginates(): void
    {
        $this->seedCategory('Books', 2);
        $this->seedCategory('Games', 1);
        $this->seedCategory('Bookshelf', 3);

        $all = $this->controller->index($this->req([], [], []));
        self::assertSame(200, $all->statusCode());
        self::assertSame(3, (int) ($all->payload()['meta']['total'] ?? 0));
        // Ordered by sort asc: Games first.
        self::assertSame('Games', self::data($all)[0]['name']);

        $search = $this->controller->index($this->req([], [], ['search' => 'Book']));
        self::assertSame(2, (int) ($search->payload()['meta']['total'] ?? 0));

        $q = $this->controller->index($this->req([], [], ['q' => 'Games']));
        self::assertSame(1, (int) ($q->payload()['meta']['total'] ?? 0));

        $page = $this->controller->index($this->req([], [], ['per_page' => 2, 'page' => 2]));
        self::assertSame(1, count(self::data($page)));
    }

    public function testShowByNumericAndRawIdAndMissing(): void
    {
        $cat = $this->seedCategory('Books');
        $id = (string) $cat->getAttribute('id');
        $num = (string) Skeleton::num($id);

        $byNum = $this->controller->show($this->req([], ['id' => $num]));
        self::assertSame(200, $byNum->statusCode());
        self::assertSame('Books', self::data($byNum)['name']);
        self::assertSame((int) $num, self::data($byNum)['id']);

        $byRaw = $this->controller->show($this->req([], ['id' => $id]));
        self::assertSame(200, $byRaw->statusCode());

        $missing = $this->controller->show($this->req([], ['id' => '42424242']));
        self::assertSame(404, $missing->statusCode());

        $found = SkeletonCategoryController::find($num);
        self::assertIsArray($found);
        self::assertSame('Books', $found['name']);
        self::assertNull(SkeletonCategoryController::find('42424242'));
    }

    public function testStoreHappyParentAndGuards(): void
    {
        $parent = $this->seedCategory('Parent');

        $created = $this->controller->store($this->req([
            'name' => 'Child', 'parent_id' => Skeleton::num((string) $parent->getAttribute('id')),
            'description' => 'A child', 'color' => '#123456', 'icon' => 'star',
            'sort_order' => 5, 'is_active' => false,
        ]));
        self::assertSame(201, $created->statusCode());
        $data = self::data($created);
        self::assertSame('child', $data['slug']);
        self::assertSame('A child', $data['description']);
        self::assertSame('#123456', $data['color']);
        self::assertSame(5, $data['sort_order']);
        self::assertFalse($data['is_active']);
        self::assertSame(Skeleton::num((string) $parent->getAttribute('id')), $data['parent_id']);

        // Duplicate slug → 422.
        $dupe = $this->controller->store($this->req(['name' => 'Child']));
        self::assertSame(422, $dupe->statusCode());

        // Unknown parent → 422.
        $badParent = $this->controller->store($this->req(['name' => 'Orphan', 'parent_id' => 42424242]));
        self::assertSame(422, $badParent->statusCode());
        self::assertStringContainsString('Parent category not found', (string) $badParent->payload()['message']);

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
        $parent = $this->seedCategory('Parent');
        $child = $this->seedCategory('Child', 1, (string) $parent->getAttribute('id'));
        $other = $this->seedCategory('Other');
        $id = (string) $child->getAttribute('id');
        $num = (string) Skeleton::num($id);

        $updated = $this->controller->update($this->req([
            'name' => 'Renamed', 'description' => 'New desc', 'color' => '#abcdef',
            'icon' => 'moon', 'sort_order' => 9, 'is_active' => false,
        ], ['id' => $num]));
        self::assertSame(200, $updated->statusCode());
        $data = self::data($updated);
        self::assertSame('Renamed', $data['name']);
        self::assertSame('New desc', $data['description']);
        self::assertSame('#abcdef', $data['color']);
        self::assertSame(9, $data['sort_order']);
        self::assertFalse($data['is_active']);

        // Slug taken by another category → 422.
        $taken = $this->controller->update($this->req(['slug' => 'other'], ['id' => $num]));
        self::assertSame(422, $taken->statusCode());

        // Self-parent is rejected; clearing the parent works.
        $selfParent = $this->controller->update($this->req(['parent_id' => Skeleton::num($id)], ['id' => $num]));
        self::assertSame(422, $selfParent->statusCode());
        $cleared = $this->controller->update($this->req(['parent_id' => null], ['id' => $num]));
        self::assertSame(200, $cleared->statusCode());
        self::assertNull(self::data($cleared)['parent_id']);

        // Unknown parent → 422; unknown category → 404.
        $badParent = $this->controller->update($this->req(['parent_id' => 42424242], ['id' => $num]));
        self::assertSame(422, $badParent->statusCode());
        $missing = $this->controller->update($this->req(['name' => 'x'], ['id' => '42424242']));
        self::assertSame(404, $missing->statusCode());
        self::assertSame(200, $this->controller->update($this->req([], ['id' => $num]))->statusCode());
        // Raw string id also resolves.
        self::assertSame(200, $this->controller->update($this->req(['name' => 'Renamed 2'], ['id' => $id]))->statusCode());
        self::assertSame('Renamed 2', self::data($this->controller->show($this->req([], ['id' => $num])))['name']);
        self::assertSame($other->getAttribute('id'), Category::find((string) $other->getAttribute('id'))->getAttribute('id'));
    }

    public function testDestroyHappyAndMissing(): void
    {
        $cat = $this->seedCategory('To Delete');
        $id = (string) $cat->getAttribute('id');
        $deleted = $this->controller->destroy($this->req([], ['id' => (string) Skeleton::num($id)]));
        self::assertSame(204, $deleted->statusCode());
        self::assertNull(Category::find($id));

        $missing = $this->controller->destroy($this->req([], ['id' => '42424242']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testRowMappingEdgeCases(): void
    {
        $row = SkeletonCategoryController::row([
            'id' => 'abc', 'name' => 'N', 'slug' => 'n', 'color' => '', 'icon' => '',
            'parent_id' => '', 'sort' => 3, 'is_active' => 0,
        ]);
        self::assertSame(Skeleton::num('abc'), $row['id']);
        self::assertNull($row['color']);
        self::assertNull($row['icon']);
        self::assertNull($row['parent_id']);
        self::assertSame(3, $row['sort_order']);
        self::assertFalse($row['is_active']);
    }

    // ------------------------------------------------------------ gap top-up (clover-11)

    public function testUpdateWithFreeSlug(): void
    {
        $cat = $this->seedCategory('Books');
        $num = (string) Skeleton::num((string) $cat->getAttribute('id'));
        $updated = $this->controller->update($this->req(['slug' => 'fresh-slug'], ['id' => $num]));
        self::assertSame(200, $updated->statusCode());
        self::assertSame('fresh-slug', self::data($updated)['slug']);
    }
}
