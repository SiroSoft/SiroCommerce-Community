<?php

declare(strict_types=1);

namespace App\Modules\Extension\Application;

use App\Contracts\ExtensionInterface;
use App\Extension\ExtensionRegistry;
use App\Middleware\ExtensionIdempotencyMiddleware;
use App\Middleware\OptionalAuthMiddleware;
use App\Models\Extension;

/**
 * Route mounting (spec RULE-E4): enabled extensions serve under
 * /api/ext/<vendor>/<name>/… with the mandatory middleware stack.
 * Best effort: a broken extension is skipped with a log, core routes live on.
 */
final class ExtensionRouteLoader
{
    /**
     * Mounted routes keyed by router instance: routes/api.php is re-required
     * per request (php -S) and per test, each with a fresh Router, so a
     * process-global set would wrongly skip mounting on later boots. WeakMap
     * avoids spl_object_id reuse after a router is garbage collected.
     * @var \WeakMap<object, array<string, true>>|null
     */
    private static ?\WeakMap $mounted = null;

    /**
     * @param object $router Siro\Core\Router
     * @param array<int, mixed> $fe Base frontend middleware stack
     */
    public static function mount(object $router, array $fe): void
    {
        if (!method_exists($router, 'group')) return;
        try {
            $ids = self::enabledIds();
        } catch (\Throwable $e) {
            error_log('[extensions] route mount skipped: ' . $e->getMessage());
            return;
        }
        foreach ($ids as $id) {
            try {
                self::mountOne($router, $fe, $id);
            } catch (\Throwable $e) {
                error_log('[extensions] route mount failed for ' . $id . ': ' . $e->getMessage());
            }
        }
    }

    private static function mountOne(object $router, array $fe, string $id): void
    {
        $extension = ExtensionRegistry::extension($id);
        $class = $extension !== null ? get_class($extension) : self::classFor($id);
        if ($class === null) return;
        $file = self::routesFile($class);
        if ($file === null) return;
        /** @var mixed $rows */
        $rows = require $file;
        if (!is_array($rows)) return;
        $prefix = '/api/ext/' . $id;
        foreach ($rows as $row) {
            $route = self::parseRow($row);
            if ($route === null) continue;
            [$method, $path, $handler, $middleware] = $route;
            $full = $prefix . '/' . ltrim($path, '/');
            $key = strtoupper($method) . ' ' . $full;
            $mounted = self::$mounted ??= new \WeakMap();
            $routerRoutes = $mounted[$router] ?? [];
            if (isset($routerRoutes[$key])) {
                throw new \RuntimeException('Extension route collision: ' . $key);
            }
            $routerRoutes[$key] = true;
            $mounted[$router] = $routerRoutes;
            $stack = self::middleware($fe, $middleware, $method, $path);
            $router->group($prefix, $stack, static function ($group) use ($method, $path, $handler): void {
                $routeMethod = strtolower($method);
                $group->{$routeMethod}('/' . ltrim($path, '/'), $handler);
            });
        }
    }

    /**
     * @param mixed $row
     * @return array{0: string, 1: string, 2: mixed, 3: list<string>}|null
     */
    private static function parseRow(mixed $row): ?array
    {
        if (!is_array($row) || count($row) < 3) return null;
        [$method, $path, $handler] = [$row[0], $row[1], $row[2]];
        $middleware = $row[3] ?? ['auth', 'throttle:60,1'];
        if (!is_string($method) || !in_array(strtoupper($method), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) return null;
        if (!is_string($path) || $path === '' || str_starts_with($path, '/') || str_contains($path, '..')) return null;
        if (!is_array($handler) || count($handler) !== 2 || !is_string($handler[0]) || !is_string($handler[1])) return null;
        if (!class_exists($handler[0]) || !method_exists($handler[0], $handler[1])) return null;
        if (!is_array($middleware)) return null;
        foreach ($middleware as $item) if (!is_string($item)) return null;
        /** @var list<string> $middleware */
        return [strtoupper($method), $path, $handler, $middleware];
    }

    /**
     * @param array<int, mixed> $fe
     * @param list<string> $middleware
     * @return array<int, mixed>
     */
    private static function middleware(array $fe, array $middleware, string $method, string $path = ''): array
    {
        $stack = $fe;
        foreach ($middleware as $item) {
            if ($item === 'auth') {
                $stack[] = 'auth';
            } elseif (str_starts_with($item, 'auth:')) {
                // Role gate, e.g. 'auth:owner' — the auth middleware already
                // supports role params (core routes use 'auth:owner'); the
                // loader used to silently drop such tokens, leaving the
                // route unauthenticated. Pass the token through verbatim.
                $stack[] = $item;
            } elseif ($item === 'optional-auth') {
                // Guest-capable route that attaches the user when a valid
                // Bearer token is present but never rejects anonymous guests.
                // The controller must still verify ownership/tokens itself.
                $stack[] = OptionalAuthMiddleware::class;
            } elseif (str_starts_with($item, 'cap:')) {
                $stack[] = 'auth';
                $stack[] = $item;
            } elseif ($item === 'public') {
                // Intentionally public route (anonymous guests, e.g. a
                // subscribe endpoint): no auth middleware is added.
                // Accepted by ExtensionQualityGate::routeAuth() as the
                // explicit alternative to auth/cap. Never combine with
                // 'auth'/'cap:' — auth would win and the marker would lie.
            } elseif ($item === 'webhook') {
                // Declarative marker for a provider webhook endpoint
                // (Shopify/Square/...). The exemption itself is decided
                // by isProviderWebhook() below, not by this token alone,
                // so the token cannot open an arbitrary mutation route.
            } elseif (str_starts_with($item, 'throttle:')) {
                $stack[] = $item;
            }
        }
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && !self::isProviderWebhook($method, $path, $middleware)) {
            $stack[] = ExtensionIdempotencyMiddleware::class;
        }
        return $stack;
    }

    /**
     * Provider webhook endpoints are exempt from the client
     * Idempotency-Key requirement: providers (Square, Razorpay, Stripe,
     * Adyen, Shopify, Shippo, ...) never send that header, so requiring
     * it 422s every real delivery. The exemption is deliberately narrow
     * and pattern-based rather than per-plugin, so a new provider plugin
     * that follows the convention works without a core change:
     *
     *  - POST only (every provider delivery is a POST);
     *  - the extension-relative path is exactly `webhook` or under
     *    `webhook/…` (e.g. `webhook/{provider}`,
     *    `webhook/{store_id}/{channel_id}`, `webhook/status`) — a route
     *    that merely contains the word, e.g. `admin/register-webhooks`,
     *    does not match;
     *  - the route is declared `public` and carries no auth/cap:/
     *    optional-auth token (a provider cannot authenticate as a user;
     *    an authenticated route is a client route and keeps the key).
     *
     * The handler MUST still verify the provider signature and dedupe
     * replays by provider event id — that is the webhook's idempotency
     * contract, enforced by each provider service and its tests. Every
     * other extension mutation keeps ExtensionIdempotencyMiddleware.
     *
     * @param list<string> $middleware
     */
    private static function isProviderWebhook(string $method, string $path, array $middleware): bool
    {
        if (strtoupper($method) !== 'POST') return false;
        if (preg_match('#^webhook(/|$)#', $path) !== 1) return false;
        if (!in_array('public', $middleware, true)) return false;
        foreach ($middleware as $item) {
            if ($item === 'auth' || $item === 'optional-auth'
                || str_starts_with($item, 'auth:') || str_starts_with($item, 'cap:')) {
                return false;
            }
        }
        return true;
    }

    /** @return class-string<ExtensionInterface>|null */
    private static function classFor(string $id): ?string
    {
        foreach (ExtensionDiscovery::classes(self::basePath()) as $class) {
            try {
                $extension = new $class();
                if ($extension::id() === $id) return $class;
            } catch (\Throwable) {
                continue;
            }
        }
        return null;
    }

    /** @param class-string $class */
    private static function routesFile(string $class): ?string
    {
        try {
            $file = (new \ReflectionClass($class))->getFileName();
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($file)) return null;
        $candidate = dirname($file) . DIRECTORY_SEPARATOR . 'routes.php';
        if (is_file($candidate)) return $candidate;
        $nested = dirname($file) . DIRECTORY_SEPARATOR . basename(dirname($file)) . DIRECTORY_SEPARATOR . 'routes.php';
        return is_file($nested) ? $nested : null;
    }

    /** @return list<string> */
    private static function enabledIds(): array
    {
        $rows = Extension::query()->where('state', 'enabled')->get();
        $ids = [];
        foreach ($rows as $row) {
            $data = $row instanceof \Siro\Core\Model ? $row->toArray() : (array) $row;
            if (is_string($data['id'] ?? null)) $ids[] = $data['id'];
        }
        return $ids;
    }

    private static function basePath(): string
    {
        return defined('BASE_PATH') && is_string(BASE_PATH) ? BASE_PATH : (string) getcwd();
    }
}
