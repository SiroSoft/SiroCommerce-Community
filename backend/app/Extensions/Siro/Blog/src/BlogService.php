<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Blog;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Blog & content scoped by store/channel.
 *
 * Posts carry a category, tags, a draft/published/scheduled state, a
 * cover image, SEO meta and a rich-text body that is sanitized against
 * an allowlist on save (and again on the storefront at render time).
 * A post is live when the blog is enabled, its status is published or
 * scheduled, and `published_at` is not in the future — scheduled posts
 * therefore go live by time comparison on read, with no cron job.
 *
 * This is pure internal logic: no provider calls, no fake transport.
 * It is deliberately separate from the core admin `posts` table, which
 * is unscoped and has no storefront contract, SEO or scheduling.
 */
final class BlogService
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_SCHEDULED = 'scheduled';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_SCHEDULED];

    public const MAX_BODY_BYTES = 200_000;
    public const MAX_TAGS = 20;

    /** Column widths from the migration; slugs (incl. collision suffix) must fit. */
    public const POST_SLUG_MAX = 191;
    public const CATEGORY_SLUG_MAX = 160;

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, title, description, '
        . 'posts_per_page, created_at, updated_at';

    private const CATEGORY_COLUMNS = 'id, store_id, channel_id, slug, name, description, sort, '
        . 'created_at, updated_at';

    private const POST_COLUMNS = 'id, store_id, channel_id, slug, title, excerpt, body, '
        . 'cover_image_url, category_id, tags_json, status, published_at, author_name, '
        . 'seo_title, seo_description, seo_keywords, og_image_url, canonical_url, featured, '
        . 'created_at, updated_at';

    /** @var array<string, list<string>> tag => allowed attributes */
    private const ALLOWED_TAGS = [
        'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [],
        'u' => [], 's' => [], 'sub' => [], 'sup' => [], 'small' => [],
        'a' => ['href', 'title'],
        'ul' => [], 'ol' => ['start'], 'li' => [],
        'blockquote' => [], 'h2' => [], 'h3' => [], 'h4' => [],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'figure' => [], 'figcaption' => [],
        'code' => [], 'pre' => [], 'hr' => [],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [],
        'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    ];

    /** Tags removed together with their content (never unwrapped). */
    private const DROP_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input',
        'button', 'textarea', 'select', 'option', 'link', 'meta', 'title',
        'head', 'noscript', 'svg', 'math', 'video', 'audio', 'source',
        'canvas', 'template',
    ];

    // -- settings ----------------------------------------------------------------

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, false),
            'title' => $this->stringField($data, 'title', $current, 'Blog', 128),
            'description' => $this->stringField($data, 'description', $current, '', 512),
            'posts_per_page' => $this->postsPerPageField($data, $current),
        ];
        if ($values['title'] === '') {
            $values['title'] = 'Blog';
        }
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_blog_settings SET enabled = ?, title = ?, description = ?, '
                . 'posts_per_page = ?, updated_at = ? WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Blog settings could not be saved');
            }
            $stmt->execute([
                $values['enabled'] ? 1 : 0, $values['title'], $values['description'],
                $values['posts_per_page'], $now, $scope->storeId, $scope->channelId,
            ]);
        } else {
            try {
                Database::table('ext_blog_settings')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'title' => $values['title'],
                    'description' => $values['description'],
                    'posts_per_page' => $values['posts_per_page'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Blog settings could not be saved', 0, $exception);
                }
                return $this->saveSettings($scope, $data);
            }
        }
        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Blog settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $counts = [self::STATUS_DRAFT => 0, self::STATUS_PUBLISHED => 0, self::STATUS_SCHEDULED => 0];
        $stmt = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM ext_blog_posts '
            . 'WHERE store_id = ? AND channel_id = ? GROUP BY status'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $clean = $this->cleanRow($row);
                    $state = Arr::str($clean, 'status');
                    if (array_key_exists($state, $counts)) {
                        $counts[$state] = Arr::int($clean, 'total');
                    }
                }
            }
        }
        return [
            'enabled' => $settings['enabled'],
            'title' => $settings['title'],
            'posts' => array_sum($counts),
            'draft' => $counts[self::STATUS_DRAFT],
            'published' => $counts[self::STATUS_PUBLISHED],
            'scheduled' => $counts[self::STATUS_SCHEDULED],
            'live' => $this->liveCount($scope),
            'categories' => count($this->categories($scope)),
            'tags' => count($this->tags($scope)),
        ];
    }

    // -- categories ----------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function categories(CommerceScope $scope, bool $liveCountsOnly = false): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::CATEGORY_COLUMNS . ' FROM ext_blog_categories '
            . 'WHERE store_id = ? AND channel_id = ? ORDER BY sort ASC, name ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $categories = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $categories[] = $this->presentCategory($scope, $this->cleanRow($row), $liveCountsOnly);
            }
        }
        return $categories;
    }

    /**
     * Create a category, or update the one identified by id. Without an
     * id an explicit slug must be free in the scope (422 on conflict);
     * an auto-generated slug gets a numeric suffix instead.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveCategory(CommerceScope $scope, array $data): array
    {
        $id = is_string($data['id'] ?? null) ? trim($data['id']) : '';
        $current = $id !== '' ? $this->findCategoryById($scope, $id) : null;
        if ($id !== '' && $current === null) {
            throw new \InvalidArgumentException('Category not found');
        }
        $name = $this->stringField($data, 'name', $current, '', 160);
        if ($name === '') {
            throw new \InvalidArgumentException('name is required for a category');
        }
        $slugInput = is_string($data['slug'] ?? null) ? trim($data['slug']) : '';
        $slugBase = $slugInput !== ''
            ? $this->normalizeSlug($slugInput, self::CATEGORY_SLUG_MAX)
            : ($current !== null ? Arr::str($current, 'slug') : self::slugify($name));
        if ($current === null && $slugInput === '') {
            $slugBase = self::slugify($name);
        }
        if ($slugBase === '') {
            throw new \InvalidArgumentException('slug must contain letters or digits');
        }
        if ($current === null && $slugInput !== '') {
            // An explicit slug that another category owns is a conflict,
            // never a silent overwrite of that category. Editing goes
            // through the id, which the admin always sends.
            $existing = $this->findCategoryBySlug($scope, $slugBase);
            if ($existing !== null) {
                throw new \InvalidArgumentException(
                    'slug is already in use by another category: ' . $slugBase
                );
            }
        }
        $slug = $this->uniqueCategorySlug($scope, $slugBase, $current !== null ? Arr::str($current, 'id') : null);
        $values = [
            'slug' => $slug,
            'name' => $name,
            'description' => $this->stringField($data, 'description', $current, '', 512),
            'sort' => $this->sortField($data, $current),
        ];
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_blog_categories SET slug = ?, name = ?, description = ?, sort = ?, '
                . 'updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Category could not be saved');
            }
            $attempt = 0;
            while (true) {
                try {
                    $stmt->execute([
                        $values['slug'], $values['name'], $values['description'], $values['sort'],
                        $now, $scope->storeId, $scope->channelId, Arr::str($current, 'id'),
                    ]);
                    break;
                } catch (\Throwable $exception) {
                    if (!$this->isDuplicateKey($exception) || ++$attempt >= 5) {
                        throw new \RuntimeException('Category could not be saved', 0, $exception);
                    }
                    $values['slug'] = $this->uniqueCategorySlug(
                        $scope,
                        $values['slug'],
                        Arr::str($current, 'id')
                    );
                }
            }
            $savedId = Arr::str($current, 'id');
        } else {
            // Check-then-insert can race a concurrent create of the same
            // slug; the unique index is the arbiter. Auto slugs retry
            // with the next suffix, explicit slugs surface the conflict.
            $savedId = Ids::new();
            $attempt = 0;
            while (true) {
                try {
                    Database::table('ext_blog_categories')->insert([
                        'id' => $savedId,
                        'store_id' => $scope->storeId,
                        'channel_id' => $scope->channelId,
                        'slug' => $values['slug'],
                        'name' => $values['name'],
                        'description' => $values['description'],
                        'sort' => $values['sort'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    break;
                } catch (\Throwable $exception) {
                    if (!$this->isDuplicateKey($exception)) {
                        throw new \RuntimeException('Category could not be saved', 0, $exception);
                    }
                    if ($slugInput !== '') {
                        throw new \InvalidArgumentException(
                            'slug is already in use by another category: ' . $slugBase,
                            0,
                            $exception
                        );
                    }
                    if (++$attempt >= 5) {
                        throw new \RuntimeException('Category could not be saved', 0, $exception);
                    }
                    $savedId = Ids::new();
                    $values['slug'] = $this->uniqueCategorySlug($scope, $slugBase, null);
                }
            }
        }
        $saved = $this->findCategoryById($scope, $savedId);
        if ($saved === null) {
            throw new \RuntimeException('Category could not be saved');
        }
        return $this->presentCategory($scope, $saved, false);
    }

    /** @return array{slug: string, deleted: bool, posts_uncategorized: int} */
    public function deleteCategory(CommerceScope $scope, string $slugOrId): array
    {
        $category = $this->findCategoryBySlug($scope, $this->normalizeSlug($slugOrId, self::CATEGORY_SLUG_MAX))
            ?? $this->findCategoryById($scope, trim($slugOrId));
        if ($category === null) {
            return ['slug' => $this->normalizeSlug($slugOrId, self::CATEGORY_SLUG_MAX), 'deleted' => false, 'posts_uncategorized' => 0];
        }
        $uncategorize = Database::connection()->prepare(
            'UPDATE ext_blog_posts SET category_id = NULL, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND category_id = ?'
        );
        $posts = 0;
        if ($uncategorize instanceof \PDOStatement) {
            $uncategorize->execute([date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, Arr::str($category, 'id')]);
            $posts = $uncategorize->rowCount();
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_blog_categories WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        $deleted = false;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, Arr::str($category, 'id')]);
            $deleted = $stmt->rowCount() > 0;
        }
        return ['slug' => Arr::str($category, 'slug'), 'deleted' => $deleted, 'posts_uncategorized' => $posts];
    }

    // -- tags ----------------------------------------------------------------------

    /**
     * Tags are stored on each post (`tags_json`); the tag list is the
     * scoped aggregate with post counts.
     *
     * @return list<array{name: string, slug: string, posts: int}>
     */
    public function tags(CommerceScope $scope, bool $liveOnly = false): array
    {
        $sql = 'SELECT tags_json FROM ext_blog_posts WHERE store_id = ? AND channel_id = ?'
            . ($liveOnly ? ' AND ' . $this->liveClause() : '');
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $params = [$scope->storeId, $scope->channelId];
        if ($liveOnly) {
            $params[] = date('Y-m-d H:i:s');
        }
        $stmt->execute($params);
        /** @var array<string, array{name: string, slug: string, posts: int}> $bySlug */
        $bySlug = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($this->decodeTags($this->cleanRow($row)['tags_json'] ?? null) as $tag) {
                $slug = $tag['slug'];
                if (!isset($bySlug[$slug])) {
                    $bySlug[$slug] = ['name' => $tag['name'], 'slug' => $slug, 'posts' => 0];
                }
                $bySlug[$slug]['posts']++;
            }
        }
        $tags = array_values($bySlug);
        usort($tags, static fn (array $a, array $b): int => ($b['posts'] <=> $a['posts']) ?: strcmp($a['slug'], $b['slug']));
        return $tags;
    }

    /** @return array{slug: string, deleted: bool, posts_updated: int} */
    public function deleteTag(CommerceScope $scope, string $slug): array
    {
        $slug = $this->normalizeSlug($slug);
        if ($slug === '') {
            throw new \InvalidArgumentException('tag slug is required');
        }
        $stmt = Database::connection()->prepare(
            'SELECT id, tags_json FROM ext_blog_posts WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return ['slug' => $slug, 'deleted' => false, 'posts_updated' => 0];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $updated = 0;
        $now = date('Y-m-d H:i:s');
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = $this->cleanRow($row);
            $tags = $this->decodeTags($clean['tags_json'] ?? null);
            $kept = array_values(array_filter($tags, static fn (array $tag): bool => $tag['slug'] !== $slug));
            if (count($kept) === count($tags)) {
                continue;
            }
            $update = Database::connection()->prepare(
                'UPDATE ext_blog_posts SET tags_json = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if ($update instanceof \PDOStatement) {
                $update->execute([
                    json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $now, $scope->storeId, $scope->channelId, Arr::str($clean, 'id'),
                ]);
                $updated += $update->rowCount() > 0 ? 1 : 0;
            }
        }
        return ['slug' => $slug, 'deleted' => $updated > 0, 'posts_updated' => $updated];
    }

    // -- posts (admin) ---------------------------------------------------------------

    /**
     * @return array{posts: list<array<string, mixed>>, total: int, page: int, per_page: int, pages: int}
     */
    public function adminPosts(
        CommerceScope $scope,
        ?string $status = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 20,
    ): array {
        [$where, $params] = $this->postFilters($scope, $status, $search, null, null, false);
        return $this->paginatePosts($scope, $where, $params, $page, $perPage, true);
    }

    /** @return array<string, mixed>|null */
    public function adminPost(CommerceScope $scope, string $id): ?array
    {
        $row = $this->findPostById($scope, trim($id));
        return $row !== null ? $this->presentPost($scope, $row, true) : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createPost(CommerceScope $scope, array $data): array
    {
        $values = $this->postValues($scope, $data, null);
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        // Slug uniqueness is check-then-insert; a concurrent create can
        // win the unique index between the check and the insert. Retry
        // with the next free suffix instead of failing the save.
        $attempt = 0;
        while (true) {
            try {
                Database::table('ext_blog_posts')->insert(array_merge($values, [
                    'id' => $id,
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
                break;
            } catch (\Throwable $exception) {
                if (!$this->isDuplicateKey($exception) || ++$attempt >= 5) {
                    throw new \RuntimeException('Post could not be saved', 0, $exception);
                }
                $id = Ids::new();
                $values['slug'] = $this->uniquePostSlug($scope, Arr::str($values, 'slug'), null);
            }
        }
        $saved = $this->findPostById($scope, $id);
        if ($saved === null) {
            throw new \RuntimeException('Post could not be saved');
        }
        return $this->presentPost($scope, $saved, true);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updatePost(CommerceScope $scope, string $id, array $data): array
    {
        $current = $this->findPostById($scope, trim($id));
        if ($current === null) {
            throw new \InvalidArgumentException('Post not found');
        }
        $values = $this->postValues($scope, $data, $current);
        $stmt = Database::connection()->prepare(
            'UPDATE ext_blog_posts SET slug = ?, title = ?, excerpt = ?, body = ?, '
            . 'cover_image_url = ?, category_id = ?, tags_json = ?, status = ?, published_at = ?, '
            . 'author_name = ?, seo_title = ?, seo_description = ?, seo_keywords = ?, '
            . 'og_image_url = ?, canonical_url = ?, featured = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Post could not be saved');
        }
        $attempt = 0;
        while (true) {
            try {
                $stmt->execute([
                    $values['slug'], $values['title'], $values['excerpt'], $values['body'],
                    $values['cover_image_url'], $values['category_id'], $values['tags_json'],
                    $values['status'], $values['published_at'], $values['author_name'],
                    $values['seo_title'], $values['seo_description'], $values['seo_keywords'],
                    $values['og_image_url'], $values['canonical_url'], $values['featured'],
                    date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, Arr::str($current, 'id'),
                ]);
                break;
            } catch (\Throwable $exception) {
                // Concurrent slug claim between check and update: take
                // the next free suffix and retry (see createPost).
                if (!$this->isDuplicateKey($exception) || ++$attempt >= 5) {
                    throw new \RuntimeException('Post could not be saved', 0, $exception);
                }
                $values['slug'] = $this->uniquePostSlug(
                    $scope,
                    Arr::str($values, 'slug'),
                    Arr::str($current, 'id')
                );
            }
        }
        $saved = $this->findPostById($scope, Arr::str($current, 'id'));
        if ($saved === null) {
            throw new \RuntimeException('Post could not be saved');
        }
        return $this->presentPost($scope, $saved, true);
    }

    /** @return array{id: string, deleted: bool} */
    public function deletePost(CommerceScope $scope, string $id): array
    {
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_blog_posts WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        $deleted = false;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, trim($id)]);
            $deleted = $stmt->rowCount() > 0;
        }
        return ['id' => trim($id), 'deleted' => $deleted];
    }

    // -- posts (public) ----------------------------------------------------------------

    /**
     * @return array{enabled: bool, title: string, description: string, posts: list<array<string, mixed>>, categories: list<array<string, mixed>>, tags: list<array{name: string, slug: string, posts: int}>, total: int, page: int, per_page: int, pages: int}
     */
    public function publicPosts(
        CommerceScope $scope,
        ?string $categorySlug = null,
        ?string $tagSlug = null,
        ?string $search = null,
        int $page = 1,
        ?int $perPage = null,
    ): array {
        $settings = $this->settings($scope);
        $enabled = ($settings['enabled'] ?? false) === true;
        $pageSize = $perPage !== null && $perPage > 0
            ? max(1, min(50, $perPage))
            : max(1, min(50, Arr::int($settings, 'posts_per_page', 12)));
        if (!$enabled) {
            return [
                'enabled' => false,
                'title' => Arr::str($settings, 'title', 'Blog'),
                'description' => Arr::str($settings, 'description'),
                'posts' => [],
                'categories' => [],
                'tags' => [],
                'total' => 0,
                'page' => 1,
                'per_page' => $pageSize,
                'pages' => 0,
            ];
        }
        [$where, $params] = $this->postFilters($scope, null, $search, $categorySlug, $tagSlug, true);
        $result = $this->paginatePosts($scope, $where, $params, $page, $pageSize, false);
        return [
            'enabled' => true,
            'title' => Arr::str($settings, 'title', 'Blog'),
            'description' => Arr::str($settings, 'description'),
            'posts' => $result['posts'],
            'categories' => $this->categories($scope, true),
            'tags' => $this->tags($scope, true),
            'total' => $result['total'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'pages' => $result['pages'],
        ];
    }

    /** @return array{post: array<string, mixed>, related: list<array<string, mixed>>}|null */
    public function publicPost(CommerceScope $scope, string $slug, int $relatedLimit = 4): ?array
    {
        $settings = $this->settings($scope);
        if (($settings['enabled'] ?? false) !== true) {
            return null;
        }
        $row = $this->findPostBySlug($scope, $this->normalizeSlug($slug));
        if ($row === null || !$this->isLive($row)) {
            return null;
        }
        return [
            'post' => $this->presentPost($scope, $row, false),
            'related' => $this->relatedPosts($scope, $row, max(0, min(12, $relatedLimit))),
        ];
    }

    /** @return array{enabled: bool, categories: list<array<string, mixed>>} */
    public function publicCategories(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $enabled = ($settings['enabled'] ?? false) === true;
        return [
            'enabled' => $enabled,
            'categories' => $enabled ? $this->categories($scope, true) : [],
        ];
    }

    /**
     * RSS 2.0 for the latest live posts. `$siteUrl` (validated http(s)
     * origin supplied by the storefront) makes item links absolute;
     * without it links stay root-relative.
     */
    public function rss(CommerceScope $scope, string $siteUrl = '', int $limit = 20): string
    {
        $settings = $this->settings($scope);
        $enabled = ($settings['enabled'] ?? false) === true;
        $base = $this->validSiteUrl($siteUrl);
        $title = Arr::str($settings, 'title', 'Blog');
        $description = Arr::str($settings, 'description');
        $channelLink = $base . '/blog';
        $items = '';
        if ($enabled) {
            [$where, $params] = $this->postFilters($scope, null, null, null, null, true);
            $result = $this->paginatePosts($scope, $where, $params, 1, max(1, min(50, $limit)), false);
            foreach ($result['posts'] as $post) {
                $link = $base . '/blog/' . Arr::str($post, 'slug');
                $published = Arr::str($post, 'published_at');
                $pubDate = $published !== '' ? date(DATE_RSS, (int) strtotime($published)) : date(DATE_RSS);
                $items .= '<item>'
                    . '<title>' . $this->xml(Arr::str($post, 'title')) . '</title>'
                    . '<link>' . $this->xml($link) . '</link>'
                    // A root-relative link is not a permalink; claiming
                    // isPermaLink="true" makes readers resolve it wrong.
                    . '<guid isPermaLink="' . ($base !== '' ? 'true' : 'false') . '">'
                    . $this->xml($link) . '</guid>'
                    . '<pubDate>' . $this->xml($pubDate) . '</pubDate>'
                    . '<description>' . $this->xml(Arr::str($post, 'excerpt')) . '</description>';
                $category = $post['category'] ?? null;
                if (is_array($category)) {
                    $categoryName = Arr::str($this->cleanRow($category), 'name');
                    if ($categoryName !== '') {
                        $items .= '<category>' . $this->xml($categoryName) . '</category>';
                    }
                }
                $items .= '</item>';
            }
        }
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rss version="2.0"><channel>'
            . '<title>' . $this->xml($title) . '</title>'
            . '<link>' . $this->xml($channelLink) . '</link>'
            . '<description>' . $this->xml($description !== '' ? $description : $title) . '</description>'
            . '<lastBuildDate>' . $this->xml(date(DATE_RSS)) . '</lastBuildDate>'
            . $items
            . '</channel></rss>';
    }

    // -- sanitization / slugs (public for tests + reuse) ------------------------------

    /**
     * Allowlist HTML sanitizer for post bodies. Unknown tags are
     * unwrapped (text kept); dangerous tags are dropped with their
     * content; only allowlisted attributes survive, and href/src must
     * be http(s), root-relative, fragment or mailto (links only).
     */
    public static function sanitizeHtml(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        if (!class_exists(\DOMDocument::class)) {
            return self::sanitizeHtmlFallback($html);
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="siro-blog-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return self::sanitizeHtmlFallback($html);
        }
        $root = $document->getElementById('siro-blog-root');
        if (!$root instanceof \DOMElement) {
            return self::sanitizeHtmlFallback($html);
        }
        self::sanitizeNode($root);
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= (string) $document->saveHTML($child);
        }
        return trim($out);
    }

    public static function slugify(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $transliterated = null;
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $transliterated = preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        if (!is_string($transliterated) || $transliterated === '') {
            $transliterated = $value;
        }
        $transliterated = strtr($transliterated, [
            'đ' => 'd', 'Đ' => 'D', 'ø' => 'o', 'Ø' => 'O', 'æ' => 'ae', 'Æ' => 'AE',
            'œ' => 'oe', 'Œ' => 'OE', 'ß' => 'ss', 'ł' => 'l', 'Ł' => 'L',
        ]);
        $slug = strtolower($transliterated);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if (strlen($slug) > 160) {
            $slug = rtrim(substr($slug, 0, 160), '-');
        }
        return $slug;
    }

    // -- internals ----------------------------------------------------------------------

    private static function sanitizeNode(\DOMNode $node): void
    {
        /** @var list<\DOMNode> $children */
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP_TAGS, true)) {
                $node->removeChild($child);
                continue;
            }
            if (!array_key_exists($tag, self::ALLOWED_TAGS)) {
                self::sanitizeNode($child);
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            $allowed = self::ALLOWED_TAGS[$tag];
            /** @var list<string> $remove */
            $remove = [];
            foreach ($child->attributes as $attribute) {
                $name = strtolower($attribute->name);
                if (!in_array($name, $allowed, true)) {
                    $remove[] = $attribute->name;
                    continue;
                }
                if ($name === 'href' || $name === 'src') {
                    $trimmed = trim($attribute->value);
                    if (!self::isSafeUrl($trimmed, $name === 'href')) {
                        $remove[] = $attribute->name;
                    } elseif ($trimmed !== $attribute->value) {
                        $child->setAttribute($attribute->name, $trimmed);
                    }
                }
                if (in_array($name, ['width', 'height', 'colspan', 'rowspan', 'start'], true)
                    && preg_match('/^\d{1,5}$/', trim($attribute->value)) !== 1) {
                    $remove[] = $attribute->name;
                }
            }
            foreach ($remove as $name) {
                $child->removeAttribute($name);
            }
            if ($tag === 'a' && $child->hasAttribute('href')) {
                $child->setAttribute('rel', 'noopener noreferrer');
            }
            if ($tag === 'img' && !$child->hasAttribute('src')) {
                $node->removeChild($child);
                continue;
            }
            self::sanitizeNode($child);
        }
    }

    /**
     * DOM-less fallback with the same allowlist contract as the DOM
     * path: dangerous tags drop with their content, unknown tags
     * unwrap, and every attribute is rebuilt from the allowlist —
     * unquoted/entity-encoded javascript: URLs, style attributes and
     * event handlers never survive. Attribute values are entity-decoded
     * before the URL check and re-escaped on output.
     */
    private static function sanitizeHtmlFallback(string $html): string
    {
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? '';
        foreach (self::DROP_TAGS as $tag) {
            $html = preg_replace(
                '#<' . $tag . '\b[^>]*>.*?</' . $tag . '\s*>#is',
                '',
                $html
            ) ?? '';
            $html = preg_replace('#</?' . $tag . '\b[^>]*/?>#i', '', $html) ?? '';
        }
        $out = preg_replace_callback(
            '#<(/?)([a-zA-Z][a-zA-Z0-9]*)((?:\s+[^<>]*?)?)\s*(/?)>#',
            static function (array $match): string {
                $closing = $match[1] === '/';
                $tag = strtolower($match[2]);
                if (!array_key_exists($tag, self::ALLOWED_TAGS)) {
                    return '';
                }
                if ($closing) {
                    return '</' . $tag . '>';
                }
                $attrs = self::fallbackAttributes($tag, $match[3]);
                if ($tag === 'img' && !str_contains($attrs, ' src="')) {
                    return '';
                }
                return '<' . $tag . $attrs . '>';
            },
            $html
        ) ?? '';
        return trim($out);
    }

    /** Rebuild one tag's attributes from the allowlist (fallback path). */
    private static function fallbackAttributes(string $tag, string $source): string
    {
        $allowed = self::ALLOWED_TAGS[$tag];
        $out = '';
        $hasHref = false;
        if (preg_match_all(
            '/([a-zA-Z_:][a-zA-Z0-9_.:-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/',
            $source,
            $matches,
            PREG_SET_ORDER
        ) === false) {
            return '';
        }
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            if (!in_array($name, $allowed, true)) {
                continue;
            }
            $raw = $match[2] ?? $match[3] ?? $match[4] ?? '';
            $value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($name === 'href' || $name === 'src') {
                $value = trim($value);
                if (!self::isSafeUrl($value, $name === 'href')) {
                    continue;
                }
                $hasHref = $hasHref || $name === 'href';
            }
            if (in_array($name, ['width', 'height', 'colspan', 'rowspan', 'start'], true)
                && preg_match('/^\d{1,5}$/', trim($value)) !== 1) {
                continue;
            }
            $out .= ' ' . $name . '="'
                . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        }
        if ($tag === 'a' && $hasHref) {
            $out .= ' rel="noopener noreferrer"';
        }
        return $out;
    }

    private static function isSafeUrl(string $url, bool $isLink): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return true;
        }
        if ($isLink && (str_starts_with($url, '#') || preg_match('/^mailto:[^@\s]+@[^@\s]+$/i', $url) === 1)) {
            return true;
        }
        return preg_match('~^https?://[^\s<>"\']+$~i', $url) === 1;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function postValues(CommerceScope $scope, array $data, ?array $current): array
    {
        $title = $this->stringField($data, 'title', $current, '', 255);
        if ($title === '') {
            throw new \InvalidArgumentException('title is required for a post');
        }
        $status = $this->statusField($data, $current);
        $publishedAt = $this->publishedAtField($data, $current, $status);
        $slugInput = is_string($data['slug'] ?? null) ? trim($data['slug']) : '';
        if ($slugInput !== '') {
            $slugBase = $this->normalizeSlug($slugInput);
        } elseif ($current !== null && !array_key_exists('slug', $data)) {
            $slugBase = Arr::str($current, 'slug');
        } else {
            $slugBase = self::slugify($title);
        }
        if ($slugBase === '') {
            throw new \InvalidArgumentException('slug must contain letters or digits');
        }
        $slug = $this->uniquePostSlug($scope, $slugBase, $current !== null ? Arr::str($current, 'id') : null);
        $body = $this->bodyField($data, $current);
        $excerpt = $this->excerptField($data, $current, $body);
        return [
            'slug' => $slug,
            'title' => $title,
            'excerpt' => $excerpt,
            'body' => $body,
            'cover_image_url' => $this->urlField($data, 'cover_image_url', $current),
            'category_id' => $this->categoryIdField($scope, $data, $current),
            'tags_json' => json_encode(
                $this->tagsField($data, $current),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
            'status' => $status,
            'published_at' => $publishedAt,
            'author_name' => $this->stringField($data, 'author_name', $current, '', 128),
            'seo_title' => $this->stringField($data, 'seo_title', $current, '', 255),
            'seo_description' => $this->stringField($data, 'seo_description', $current, '', 512),
            'seo_keywords' => $this->stringField($data, 'seo_keywords', $current, '', 512),
            'og_image_url' => $this->urlField($data, 'og_image_url', $current),
            'canonical_url' => $this->urlField($data, 'canonical_url', $current),
            'featured' => $this->boolField($data, 'featured', $current, false) ? 1 : 0,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function statusField(array $data, ?array $current): string
    {
        if (!array_key_exists('status', $data) || $data['status'] === null) {
            return $current !== null ? Arr::str($current, 'status', self::STATUS_DRAFT) : self::STATUS_DRAFT;
        }
        $value = $data['status'];
        if (!is_string($value) || !in_array(strtolower(trim($value)), self::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
        }
        return strtolower(trim($value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function publishedAtField(array $data, ?array $current, string $status): ?string
    {
        $value = null;
        if (array_key_exists('published_at', $data)) {
            $raw = $data['published_at'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $value = null;
            } elseif (is_string($raw)) {
                $timestamp = strtotime(trim($raw));
                if ($timestamp === false) {
                    throw new \InvalidArgumentException('published_at must be a valid date/time');
                }
                $value = date('Y-m-d H:i:s', $timestamp);
            } else {
                throw new \InvalidArgumentException('published_at must be a date/time string');
            }
        } elseif ($current !== null) {
            $existing = $current['published_at'] ?? null;
            $value = is_string($existing) && $existing !== '' ? $existing : null;
        }
        if ($status === self::STATUS_SCHEDULED && $value === null) {
            throw new \InvalidArgumentException('published_at is required for a scheduled post');
        }
        if ($status === self::STATUS_PUBLISHED && $value === null) {
            $value = date('Y-m-d H:i:s');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function bodyField(array $data, ?array $current): string
    {
        if (!array_key_exists('body', $data) || $data['body'] === null) {
            return $current !== null ? Arr::str($current, 'body') : '';
        }
        $value = $data['body'];
        if (!is_string($value)) {
            throw new \InvalidArgumentException('body must be a string');
        }
        if (strlen($value) > self::MAX_BODY_BYTES) {
            throw new \InvalidArgumentException('body must be at most ' . self::MAX_BODY_BYTES . ' bytes');
        }
        return self::sanitizeHtml($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function excerptField(array $data, ?array $current, string $body): string
    {
        if (array_key_exists('excerpt', $data) && $data['excerpt'] !== null) {
            $value = $data['excerpt'];
            if (!is_string($value)) {
                throw new \InvalidArgumentException('excerpt must be a string');
            }
            $excerpt = trim(strip_tags($this->stripControlChars($value)));
            if (mb_strlen($excerpt) > 512) {
                throw new \InvalidArgumentException('excerpt must be at most 512 characters');
            }
            if ($excerpt !== '') {
                return $excerpt;
            }
        } elseif ($current !== null && Arr::str($current, 'excerpt') !== '') {
            return Arr::str($current, 'excerpt');
        }
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
        if (mb_strlen($text) <= 240) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, 240)) . '…';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function categoryIdField(CommerceScope $scope, array $data, ?array $current): ?string
    {
        $slug = null;
        if (array_key_exists('category_slug', $data)) {
            $raw = $data['category_slug'];
            $slug = is_string($raw) && trim($raw) !== '' ? $this->normalizeSlug($raw, self::CATEGORY_SLUG_MAX) : '';
        } elseif (array_key_exists('category_id', $data)) {
            $raw = $data['category_id'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                return null;
            }
            if (!is_string($raw)) {
                throw new \InvalidArgumentException('category_id must be a string');
            }
            $category = $this->findCategoryById($scope, trim($raw));
            if ($category === null) {
                throw new \InvalidArgumentException('Category not found');
            }
            return Arr::str($category, 'id');
        } else {
            $existing = $current['category_id'] ?? null;
            return is_string($existing) && $existing !== '' ? $existing : null;
        }
        if ($slug === '') {
            return null;
        }
        $category = $this->findCategoryBySlug($scope, $slug);
        if ($category === null) {
            throw new \InvalidArgumentException('Category not found: ' . $slug);
        }
        return Arr::str($category, 'id');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     * @return list<array{name: string, slug: string}>
     */
    private function tagsField(array $data, ?array $current): array
    {
        if (!array_key_exists('tags', $data) || $data['tags'] === null) {
            return $current !== null ? $this->decodeTags($current['tags_json'] ?? null) : [];
        }
        $raw = $data['tags'];
        if (is_string($raw)) {
            $raw = array_map('trim', explode(',', $raw));
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('tags must be a list of strings');
        }
        /** @var array<string, array{name: string, slug: string}> $bySlug */
        $bySlug = [];
        foreach ($raw as $entry) {
            $name = '';
            if (is_string($entry)) {
                $name = trim(strip_tags($this->stripControlChars($entry)));
            } elseif (is_array($entry) && is_string($entry['name'] ?? null)) {
                $name = trim(strip_tags($this->stripControlChars($entry['name'])));
            }
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > 64) {
                throw new \InvalidArgumentException('each tag must be at most 64 characters');
            }
            $slug = self::slugify($name);
            if ($slug === '') {
                continue;
            }
            $bySlug[$slug] ??= ['name' => $name, 'slug' => $slug];
        }
        $tags = array_values($bySlug);
        if (count($tags) > self::MAX_TAGS) {
            throw new \InvalidArgumentException('a post may have at most ' . self::MAX_TAGS . ' tags');
        }
        return $tags;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function urlField(array $data, string $field, ?array $current): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? Arr::str($current, $field) : '';
        }
        $value = $data[$field];
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a URL string');
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 1024 || !self::isSafeUrl($value, false)) {
            throw new \InvalidArgumentException($field . ' must be an http(s) or root-relative URL');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function stringField(array $data, string $field, ?array $current, string $default, int $max): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? Arr::str($current, $field, $default) : $default;
        }
        $value = $data[$field];
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim(strip_tags($this->stripControlChars($value)));
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException($field . ' must be at most ' . $max . ' characters');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $field, ?array $current, bool $default): bool
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? $this->boolValue($current[$field] ?? null) : $default;
        }
        $value = $data[$field];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false'], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException($field . ' must be a boolean (true/false)');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function sortField(array $data, ?array $current): int
    {
        if (!array_key_exists('sort', $data) || $data['sort'] === null) {
            return $current !== null ? Arr::int($current, 'sort') : 0;
        }
        $value = $data['sort'];
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException('sort must be an integer');
        }
        return max(-1000, min(1000, (int) $value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function postsPerPageField(array $data, ?array $current): int
    {
        if (!array_key_exists('posts_per_page', $data) || $data['posts_per_page'] === null) {
            return $current !== null ? Arr::int($current, 'posts_per_page', 12) : 12;
        }
        $value = $data['posts_per_page'];
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException('posts_per_page must be an integer');
        }
        $perPage = (int) $value;
        if ($perPage < 1 || $perPage > 50) {
            throw new \InvalidArgumentException('posts_per_page must be between 1 and 50');
        }
        return $perPage;
    }

    private function normalizeSlug(string $slug, int $max = self::POST_SLUG_MAX): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if (strlen($slug) > $max) {
            $slug = rtrim(substr($slug, 0, $max), '-');
        }
        return $slug;
    }

    /**
     * First free slug for $base within the scope, suffixing -2, -3, …
     * The base is truncated so base+suffix always fits the column —
     * a 191-char explicit slug colliding must not overflow to 193.
     *
     * @param callable(string): (array<string, mixed>|null) $find
     */
    private function uniqueSlug(callable $find, string $base, ?string $excludeId, int $max): string
    {
        $base = $this->normalizeSlug($base, $max);
        $slug = $base;
        $suffix = 2;
        while (true) {
            $existing = $find($slug);
            if ($existing === null || ($excludeId !== null && Arr::str($existing, 'id') === $excludeId)) {
                return $slug;
            }
            $tail = '-' . $suffix;
            $slug = rtrim(substr($base, 0, $max - strlen($tail)), '-') . $tail;
            $suffix++;
        }
    }

    private function uniquePostSlug(CommerceScope $scope, string $base, ?string $excludeId): string
    {
        return $this->uniqueSlug(
            fn (string $slug): ?array => $this->findPostBySlug($scope, $slug),
            $base,
            $excludeId,
            self::POST_SLUG_MAX
        );
    }

    private function uniqueCategorySlug(CommerceScope $scope, string $base, ?string $excludeId): string
    {
        return $this->uniqueSlug(
            fn (string $slug): ?array => $this->findCategoryBySlug($scope, $slug),
            $base,
            $excludeId,
            self::CATEGORY_SLUG_MAX
        );
    }

    /** Unique-index violation across MySQL (1062/23000) and SQLite (19/23000). */
    private function isDuplicateKey(\Throwable $exception): bool
    {
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException) {
                $code = (string) $e->getCode();
                $driverRaw = is_array($e->errorInfo) ? ($e->errorInfo[1] ?? 0) : 0;
                $driverCode = is_int($driverRaw) ? $driverRaw : 0;
                if ($code === '23000' || $driverCode === 1062 || $driverCode === 19) {
                    return true;
                }
            }
            if (str_contains($e->getMessage(), 'Duplicate entry')
                || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                return true;
            }
        }
        return false;
    }

    private function liveClause(): string
    {
        return "status IN ('published', 'scheduled') AND published_at IS NOT NULL AND published_at <= ?";
    }

    /** @param array<string, mixed> $row */
    private function isLive(array $row): bool
    {
        $status = Arr::str($row, 'status');
        if (!in_array($status, [self::STATUS_PUBLISHED, self::STATUS_SCHEDULED], true)) {
            return false;
        }
        $publishedAt = $row['published_at'] ?? null;
        return is_string($publishedAt) && $publishedAt !== '' && $publishedAt <= date('Y-m-d H:i:s');
    }

    private function liveCount(CommerceScope $scope): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_blog_posts WHERE store_id = ? AND channel_id = ? AND ' . $this->liveClause()
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, date('Y-m-d H:i:s')]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{0: string, 1: list<mixed>} WHERE fragment (without WHERE) + params
     */
    private function postFilters(
        CommerceScope $scope,
        ?string $status,
        ?string $search,
        ?string $categorySlug,
        ?string $tagSlug,
        bool $liveOnly,
    ): array {
        $where = ['store_id = ?', 'channel_id = ?'];
        $params = [$scope->storeId, $scope->channelId];
        if ($liveOnly) {
            $where[] = $this->liveClause();
            $params[] = date('Y-m-d H:i:s');
        } elseif ($status !== null && $status !== '') {
            $normalized = strtolower(trim($status));
            if (!in_array($normalized, self::STATUSES, true)) {
                throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
            }
            $where[] = 'status = ?';
            $params[] = $normalized;
        }
        if ($categorySlug !== null && trim($categorySlug) !== '') {
            $category = $this->findCategoryBySlug($scope, $this->normalizeSlug($categorySlug, self::CATEGORY_SLUG_MAX));
            // Unknown category: match nothing rather than everything.
            $where[] = 'category_id = ?';
            $params[] = $category !== null ? Arr::str($category, 'id') : '';
        }
        if ($tagSlug !== null && trim($tagSlug) !== '') {
            $where[] = "tags_json LIKE ? ESCAPE '!'";
            $params[] = '%"slug":"' . $this->escapeLike($this->normalizeSlug($tagSlug)) . '"%';
        }
        if ($search !== null && trim($search) !== '') {
            $term = '%' . $this->escapeLike(mb_substr(trim($search), 0, 120)) . '%';
            $where[] = "(title LIKE ? ESCAPE '!' OR excerpt LIKE ? ESCAPE '!' "
                . "OR body LIKE ? ESCAPE '!' OR tags_json LIKE ? ESCAPE '!')";
            array_push($params, $term, $term, $term, $term);
        }
        return [implode(' AND ', $where), $params];
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * @param list<mixed> $params
     * @return array{posts: list<array<string, mixed>>, total: int, page: int, per_page: int, pages: int}
     */
    private function paginatePosts(
        CommerceScope $scope,
        string $where,
        array $params,
        int $page,
        int $perPage,
        bool $admin,
    ): array {
        $perPage = max(1, min(50, $perPage));
        $page = max(1, $page);
        $count = Database::connection()->prepare('SELECT COUNT(*) FROM ext_blog_posts WHERE ' . $where);
        $total = 0;
        if ($count instanceof \PDOStatement) {
            $count->execute($params);
            $total = (int) $count->fetchColumn();
        }
        $pages = $total > 0 ? (int) ceil($total / $perPage) : 0;
        if ($pages > 0 && $page > $pages) {
            $page = $pages;
        }
        $order = $admin
            ? 'updated_at DESC, created_at DESC'
            : 'featured DESC, published_at DESC, created_at DESC';
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::POST_COLUMNS . ' FROM ext_blog_posts WHERE ' . $where
            . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?'
        );
        $posts = [];
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute(array_merge($params, [$perPage, ($page - 1) * $perPage]));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $posts[] = $this->presentPost($scope, $this->cleanRow($row), $admin);
                }
            }
        }
        return ['posts' => $posts, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'pages' => $pages];
    }

    /**
     * Same-category posts first, then posts sharing a tag, newest first.
     *
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private function relatedPosts(CommerceScope $scope, array $row, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }
        [$where, $params] = $this->postFilters($scope, null, null, null, null, true);
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::POST_COLUMNS . ' FROM ext_blog_posts WHERE ' . $where
            . ' AND id <> ? ORDER BY published_at DESC, created_at DESC LIMIT 100'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute(array_merge($params, [Arr::str($row, 'id')]));
        $categoryId = $row['category_id'] ?? null;
        $tagSlugs = array_column($this->decodeTags($row['tags_json'] ?? null), 'slug');
        /** @var list<array{score: int, post: array<string, mixed>}> $scored */
        $scored = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $clean = $this->cleanRow($candidate);
            $score = 0;
            if (is_string($categoryId) && $categoryId !== '' && ($clean['category_id'] ?? null) === $categoryId) {
                $score += 2;
            }
            foreach ($this->decodeTags($clean['tags_json'] ?? null) as $tag) {
                if (in_array($tag['slug'], $tagSlugs, true)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scored[] = ['score' => $score, 'post' => $this->presentPost($scope, $clean, false)];
            }
        }
        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_map(
            static fn (array $entry): array => $entry['post'],
            array_slice($scored, 0, $limit)
        );
    }

    // -- presenters ------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'title' => 'Blog',
            'description' => '',
            'posts_per_page' => 12,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'title' => Arr::str($row, 'title', 'Blog'),
            'description' => Arr::str($row, 'description'),
            'posts_per_page' => Arr::int($row, 'posts_per_page', 12),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentCategory(CommerceScope $scope, array $row, bool $liveCountsOnly): array
    {
        $sql = 'SELECT COUNT(*) FROM ext_blog_posts WHERE store_id = ? AND channel_id = ? AND category_id = ?'
            . ($liveCountsOnly ? ' AND ' . $this->liveClause() : '');
        $stmt = Database::connection()->prepare($sql);
        $posts = 0;
        if ($stmt instanceof \PDOStatement) {
            $params = [$scope->storeId, $scope->channelId, Arr::str($row, 'id')];
            if ($liveCountsOnly) {
                $params[] = date('Y-m-d H:i:s');
            }
            $stmt->execute($params);
            $posts = (int) $stmt->fetchColumn();
        }
        return [
            'id' => Arr::str($row, 'id'),
            'slug' => Arr::str($row, 'slug'),
            'name' => Arr::str($row, 'name'),
            'description' => Arr::str($row, 'description'),
            'sort' => Arr::int($row, 'sort'),
            'posts' => $posts,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentPost(CommerceScope $scope, array $row, bool $admin): array
    {
        $category = null;
        $categoryId = $row['category_id'] ?? null;
        if (is_string($categoryId) && $categoryId !== '') {
            $found = $this->findCategoryById($scope, $categoryId);
            if ($found !== null) {
                $category = [
                    'id' => Arr::str($found, 'id'),
                    'slug' => Arr::str($found, 'slug'),
                    'name' => Arr::str($found, 'name'),
                ];
            }
        }
        $title = Arr::str($row, 'title');
        $excerpt = Arr::str($row, 'excerpt');
        $body = Arr::str($row, 'body');
        $words = str_word_count(trim(strip_tags($body)));
        $post = [
            'id' => Arr::str($row, 'id'),
            'slug' => Arr::str($row, 'slug'),
            'title' => $title,
            'excerpt' => $excerpt,
            'body' => $body,
            'cover_image_url' => Arr::str($row, 'cover_image_url'),
            'category' => $category,
            'tags' => $this->decodeTags($row['tags_json'] ?? null),
            'status' => Arr::str($row, 'status', self::STATUS_DRAFT),
            'is_live' => $this->isLive($row),
            'published_at' => is_string($row['published_at'] ?? null) ? $row['published_at'] : null,
            'author_name' => Arr::str($row, 'author_name'),
            'featured' => $this->boolValue($row['featured'] ?? null),
            'reading_minutes' => max(1, (int) ceil($words / 200)),
            'seo' => [
                'title' => Arr::str($row, 'seo_title') !== '' ? Arr::str($row, 'seo_title') : $title,
                'description' => Arr::str($row, 'seo_description') !== '' ? Arr::str($row, 'seo_description') : $excerpt,
                'keywords' => Arr::str($row, 'seo_keywords'),
                'og_image_url' => Arr::str($row, 'og_image_url') !== ''
                    ? Arr::str($row, 'og_image_url')
                    : Arr::str($row, 'cover_image_url'),
                'canonical_url' => Arr::str($row, 'canonical_url'),
            ],
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
        if ($admin) {
            $post['seo_title'] = Arr::str($row, 'seo_title');
            $post['seo_description'] = Arr::str($row, 'seo_description');
            $post['seo_keywords'] = Arr::str($row, 'seo_keywords');
            $post['og_image_url'] = Arr::str($row, 'og_image_url');
            $post['canonical_url'] = Arr::str($row, 'canonical_url');
            $post['category_id'] = is_string($categoryId) && $categoryId !== '' ? $categoryId : null;
        }
        return $post;
    }

    // -- row lookups ---------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_blog_settings WHERE store_id = ? AND channel_id = ?',
            [$scope->storeId, $scope->channelId]
        );
    }

    /** @return array<string, mixed>|null */
    private function findCategoryById(CommerceScope $scope, string $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::CATEGORY_COLUMNS . ' FROM ext_blog_categories '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?',
            [$scope->storeId, $scope->channelId, $id]
        );
    }

    /** @return array<string, mixed>|null */
    private function findCategoryBySlug(CommerceScope $scope, string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }
        return $this->fetchOne(
            'SELECT ' . self::CATEGORY_COLUMNS . ' FROM ext_blog_categories '
            . 'WHERE store_id = ? AND channel_id = ? AND slug = ?',
            [$scope->storeId, $scope->channelId, $slug]
        );
    }

    /** @return array<string, mixed>|null */
    private function findPostById(CommerceScope $scope, string $id): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::POST_COLUMNS . ' FROM ext_blog_posts '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?',
            [$scope->storeId, $scope->channelId, $id]
        );
    }

    /** @return array<string, mixed>|null */
    private function findPostBySlug(CommerceScope $scope, string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }
        return $this->fetchOne(
            'SELECT ' . self::POST_COLUMNS . ' FROM ext_blog_posts '
            . 'WHERE store_id = ? AND channel_id = ? AND slug = ?',
            [$scope->storeId, $scope->channelId, $slug]
        );
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $params): ?array
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private function cleanRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /** @return list<array{name: string, slug: string}> */
    private function decodeTags(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return [];
        }
        $tags = [];
        foreach ($decoded as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null) && is_string($entry['slug'] ?? null)) {
                $tags[] = ['name' => $entry['name'], 'slug' => $entry['slug']];
            }
        }
        return $tags;
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    private function validSiteUrl(string $siteUrl): string
    {
        $siteUrl = rtrim(trim($siteUrl), '/');
        if ($siteUrl === '' || preg_match('~^https?://[A-Za-z0-9.-]+(?::\d+)?$~', $siteUrl) !== 1) {
            return '';
        }
        return $siteUrl;
    }

    private function xml(string $value): string
    {
        // Strip characters XML 1.0 forbids outright (most C0 controls);
        // escaping alone leaves them in and the whole feed stops
        // parsing in strict readers.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Remove C0/DEL control characters from merchant plain-text fields. */
    private function stripControlChars(string $value): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
    }
}
