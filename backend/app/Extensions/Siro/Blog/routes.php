<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/blog/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is the storefront
 * read contract (live posts only, no writes). Mutations also get
 * Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\Blog\BlogController;

require_once __DIR__ . '/src/BlogService.php';
require_once __DIR__ . '/src/BlogController.php';

return [
    ['GET', 'admin/settings', [BlogController::class, 'settings'], ['cap:blog:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [BlogController::class, 'updateSettings'], ['cap:blog:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [BlogController::class, 'status'], ['cap:blog:manage', 'throttle:60,1']],
    ['GET', 'admin/posts', [BlogController::class, 'adminPosts'], ['cap:blog:manage', 'throttle:60,1']],
    ['POST', 'admin/posts', [BlogController::class, 'createPost'], ['cap:blog:manage', 'throttle:20,1']],
    ['GET', 'admin/posts/{id}', [BlogController::class, 'adminPost'], ['cap:blog:manage', 'throttle:60,1']],
    ['PUT', 'admin/posts/{id}', [BlogController::class, 'updatePost'], ['cap:blog:manage', 'throttle:20,1']],
    ['POST', 'admin/posts/{id}/delete', [BlogController::class, 'deletePost'], ['cap:blog:manage', 'throttle:20,1']],
    ['GET', 'admin/categories', [BlogController::class, 'adminCategories'], ['cap:blog:manage', 'throttle:60,1']],
    ['PUT', 'admin/categories', [BlogController::class, 'saveCategory'], ['cap:blog:manage', 'throttle:20,1']],
    ['POST', 'admin/categories/delete', [BlogController::class, 'deleteCategory'], ['cap:blog:manage', 'throttle:20,1']],
    ['GET', 'admin/tags', [BlogController::class, 'adminTags'], ['cap:blog:manage', 'throttle:60,1']],
    ['POST', 'admin/tags/delete', [BlogController::class, 'deleteTag'], ['cap:blog:manage', 'throttle:20,1']],
    ['GET', 'public/posts', [BlogController::class, 'publicPosts'], ['public', 'throttle:120,1']],
    ['GET', 'public/posts/{slug}', [BlogController::class, 'publicPost'], ['public', 'throttle:120,1']],
    ['GET', 'public/categories', [BlogController::class, 'publicCategories'], ['public', 'throttle:120,1']],
    ['GET', 'public/rss', [BlogController::class, 'publicRss'], ['public', 'throttle:60,1']],
];
