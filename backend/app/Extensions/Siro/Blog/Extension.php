<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Blog;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/BlogService.php';
require_once __DIR__ . '/src/BlogController.php';

/**
 * Free Siro extension: blog & content. Merchants write scoped posts
 * (categories, tags, draft/published/scheduled, cover, SEO meta,
 * sanitized rich-text body) in the admin; the storefront reads the
 * public list/detail/category/search/related contract plus an RSS
 * feed, and a footer slot links to /blog while the blog is enabled.
 * Pure internal logic — no provider, no fake transport.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/blog';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_title' => 'Blog',
        'default_posts_per_page' => 12,
    ];

    public static function id(): string
    {
        return self::EXTENSION_ID;
    }

    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return [
            'id' => self::id(),
            'version' => self::VERSION,
            'requires' => ['core' => self::compatibleCore(), 'commerce' => self::compatibleCommerce()],
            'capabilities' => ['blog:read', 'blog:manage'],
            'permissions' => ['blog:manage'],
            'migrations' => ['migrations/20261206200001_create_ext_blog.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Blog', 'section' => 'Content'],
                'storefront' => ['footer'],
            ],
            'admin' => [
                'label' => 'Blog',
                'section' => 'Content',
                'panels' => [
                    ['key' => 'posts', 'title' => 'Blog posts', 'type' => 'table', 'endpoint' => 'admin/posts', 'permission' => 'blog:manage'],
                    ['key' => 'categories', 'title' => 'Blog categories', 'type' => 'table', 'endpoint' => 'admin/categories', 'permission' => 'blog:manage'],
                    ['key' => 'tags', 'title' => 'Blog tags', 'type' => 'table', 'endpoint' => 'admin/tags', 'permission' => 'blog:manage'],
                    ['key' => 'settings', 'title' => 'Blog settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'blog:manage'],
                    ['key' => 'status', 'title' => 'Blog status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'blog:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, int|string|bool> */
    public function config(): array
    {
        return self::CONFIG;
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return [];
    }

    public function boot(): void
    {
        // No listeners: scheduled posts go live by time comparison on read.
    }

    public function shutdown(): void
    {
    }
}
