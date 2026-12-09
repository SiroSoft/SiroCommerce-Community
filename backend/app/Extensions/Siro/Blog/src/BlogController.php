<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Blog;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class BlogController extends Controller
{
    public function __construct(private readonly BlogService $service = new BlogService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Blog settings');
    }

    public function updateSettings(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'title' => 'nullable|string|max:128',
            'description' => 'nullable|string|max:512',
            'posts_per_page' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveSettings($scope, $data), 'Blog settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Blog status');
    }

    public function adminPosts(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $result = $this->service->adminPosts(
                $scope,
                $this->queryString($request, 'status'),
                $this->queryString($request, 'search'),
                $this->queryInt($request, 'page', 1),
                $this->queryInt($request, 'per_page', 20),
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(
            $result + ['table' => $this->postsTable($result['posts'])],
            'Blog posts'
        );
    }

    public function createPost(Request $request): Response
    {
        $data = $this->postInput($request);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->createPost($scope, $data), 'Post created', 201);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function adminPost(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $post = $this->service->adminPost($scope, $this->routeParam($request, 'id'));
        if ($post === null) {
            return $this->error('Post not found', 404);
        }
        return $this->success($post, 'Blog post');
    }

    public function updatePost(Request $request): Response
    {
        $data = $this->postInput($request);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success(
                $this->service->updatePost($scope, $this->routeParam($request, 'id'), $data),
                'Post saved'
            );
        } catch (\InvalidArgumentException $exception) {
            $status = $exception->getMessage() === 'Post not found' ? 404 : 422;
            return $this->error($exception->getMessage(), $status);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deletePost(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success(
            $this->service->deletePost($scope, $this->routeParam($request, 'id')),
            'Post deleted'
        );
    }

    public function adminCategories(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $categories = $this->service->categories($scope);
        return $this->success(
            ['categories' => $categories, 'table' => $this->categoriesTable($categories)],
            'Blog categories'
        );
    }

    public function saveCategory(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'id' => 'nullable|string|max:64',
            'slug' => 'nullable|string|max:160',
            'name' => 'nullable|string|max:160',
            'description' => 'nullable|string|max:512',
            'sort' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveCategory($scope, $data), 'Category saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deleteCategory(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'slug' => 'nullable|string|max:160',
            'id' => 'nullable|string|max:64',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        if ($slug === '' && $id === '') {
            return $this->error('slug or id is required', 422);
        }
        return $this->success(
            $this->service->deleteCategory($scope, $slug !== '' ? $slug : $id),
            'Category deleted'
        );
    }

    public function adminTags(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $tags = $this->service->tags($scope);
        return $this->success(
            ['tags' => $tags, 'table' => $this->tagsTable($tags)],
            'Blog tags'
        );
    }

    public function deleteTag(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['slug' => 'required|string|max:160']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
            return $this->success($this->service->deleteTag($scope, $slug), 'Tag deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function publicPosts(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $perPage = $this->queryString($request, 'per_page');
        return $this->success(
            $this->service->publicPosts(
                $scope,
                $this->queryString($request, 'category'),
                $this->queryString($request, 'tag'),
                $this->queryString($request, 'search'),
                $this->queryInt($request, 'page', 1),
                $perPage !== null && is_numeric($perPage) ? (int) $perPage : null,
            ),
            'Blog posts'
        );
    }

    public function publicPost(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $result = $this->service->publicPost($scope, $this->routeParam($request, 'slug'));
        if ($result === null) {
            return $this->error('Post not found', 404);
        }
        return $this->success($result, 'Blog post');
    }

    public function publicCategories(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        return $this->success($this->service->publicCategories($scope), 'Blog categories');
    }

    public function publicRss(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $siteUrl = $this->queryString($request, 'site_url') ?? '';
        return Response::raw(
            $this->service->rss($scope, $siteUrl),
            'application/rss+xml; charset=utf-8'
        )->header('Cache-Control', 'public, max-age=300');
    }

    /** @return array<string, mixed> */
    private function postInput(Request $request): array
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'slug' => 'nullable|string|max:191',
            'excerpt' => 'nullable|string',
            'body' => 'nullable|string',
            'cover_image_url' => 'nullable|string|max:1024',
            'category_id' => 'nullable|string|max:64',
            'category_slug' => 'nullable|string|max:160',
            'tags' => 'nullable|array',
            'status' => 'nullable|string|max:16',
            'published_at' => 'nullable|string|max:64',
            'author_name' => 'nullable|string|max:128',
            'seo_title' => 'nullable|string|max:255',
            'seo_description' => 'nullable|string|max:512',
            'seo_keywords' => 'nullable|string|max:512',
            'og_image_url' => 'nullable|string|max:1024',
            'canonical_url' => 'nullable|string|max:1024',
            'featured' => 'nullable',
        ]);
        return $data;
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    private function routeParam(Request $request, string $name): string
    {
        $value = $request->param($name);
        return is_string($value) ? $value : '';
    }

    private function queryString(Request $request, string $name): ?string
    {
        $value = $request->query($name);
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function queryInt(Request $request, string $name, int $default): int
    {
        $value = $request->query($name);
        return is_string($value) && is_numeric($value) ? (int) $value : $default;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'title', 'label' => 'Title'],
            ['key' => 'description', 'label' => 'Description'],
            ['key' => 'posts_per_page', 'label' => 'Posts per page'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'title' => $this->cell($settings['title'] ?? null),
            'description' => $this->cell($settings['description'] ?? null),
            'posts_per_page' => $this->cell($settings['posts_per_page'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'posts', 'label' => 'Posts'],
            ['key' => 'live', 'label' => 'Live'],
            ['key' => 'draft', 'label' => 'Draft'],
            ['key' => 'scheduled', 'label' => 'Scheduled'],
            ['key' => 'categories', 'label' => 'Categories'],
            ['key' => 'tags', 'label' => 'Tags'],
        ];
        $row = [
            'enabled' => ($status['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'posts' => $this->cell($status['posts'] ?? null),
            'live' => $this->cell($status['live'] ?? null),
            'draft' => $this->cell($status['draft'] ?? null),
            'scheduled' => $this->cell($status['scheduled'] ?? null),
            'categories' => $this->cell($status['categories'] ?? null),
            'tags' => $this->cell($status['tags'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param list<array<string, mixed>> $posts
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function postsTable(array $posts): array
    {
        $columns = [
            ['key' => 'title', 'label' => 'Title'],
            ['key' => 'slug', 'label' => 'Slug'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'category', 'label' => 'Category'],
            ['key' => 'published_at', 'label' => 'Published at'],
            ['key' => 'author_name', 'label' => 'Author'],
        ];
        $rows = [];
        foreach ($posts as $post) {
            $category = $post['category'] ?? null;
            $rows[] = [
                'title' => $this->cell($post['title'] ?? null),
                'slug' => $this->cell($post['slug'] ?? null),
                'status' => $this->cell($post['status'] ?? null),
                'category' => is_array($category) ? $this->cell($category['name'] ?? null) : '—',
                'published_at' => $this->cell($post['published_at'] ?? null),
                'author_name' => $this->cell($post['author_name'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $categories
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function categoriesTable(array $categories): array
    {
        $columns = [
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'slug', 'label' => 'Slug'],
            ['key' => 'posts', 'label' => 'Posts'],
            ['key' => 'sort', 'label' => 'Sort'],
        ];
        $rows = [];
        foreach ($categories as $category) {
            $rows[] = [
                'name' => $this->cell($category['name'] ?? null),
                'slug' => $this->cell($category['slug'] ?? null),
                'posts' => $this->cell($category['posts'] ?? null),
                'sort' => $this->cell($category['sort'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array{name: string, slug: string, posts: int}> $tags
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function tagsTable(array $tags): array
    {
        $columns = [
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'slug', 'label' => 'Slug'],
            ['key' => 'posts', 'label' => 'Posts'],
        ];
        $rows = [];
        foreach ($tags as $tag) {
            $rows[] = [
                'name' => $tag['name'],
                'slug' => $tag['slug'],
                'posts' => (string) $tag['posts'],
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
