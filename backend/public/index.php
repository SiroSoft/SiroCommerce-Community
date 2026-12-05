<?php

declare(strict_types=1);

use Siro\Core\App;

define('BASE_PATH', dirname(__DIR__));

// Set the boundary headers before boot so configuration and unhandled errors
// cannot bypass the security contract enforced by route middleware.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");

// The OpenAPI contract is a static file in public/. Web servers with a
// static-file rule serve it directly, but a front-controller-only setup
// (php -S with this router, some container images) would 404 it — and the
// admin API reference renders exactly this file. Serve it here so the
// contract is reachable in every deployment shape. It is the same public
// document the repository ships; it contains no secrets.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH) === '/openapi.json'
    && is_file(__DIR__ . '/openapi.json')
) {
    $specOrigins = array_filter(array_map('trim', explode(',', (string) (getenv('CORS_ALLOWED_ORIGINS') ?: '*'))));
    $specOrigin = isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
    $specAllowOrigin = in_array('*', $specOrigins, true) ? '*' : (in_array($specOrigin, $specOrigins, true) ? $specOrigin : '');
    if ($specAllowOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $specAllowOrigin);
    }
    header('Vary: Origin');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    readfile(__DIR__ . '/openapi.json');
    exit;
}

// Browser preflight lives outside route middleware: the router answers
// OPTIONS from group middleware only, so the front controller short-circuits
// preflight here with CORS headers. Actual responses get CORS from the
// route-level 'cors' group in routes/api.php.
$preflightOrigins = array_filter(array_map('trim', explode(',', (string) (getenv('CORS_ALLOWED_ORIGINS') ?: '*'))));
$preflightOrigin = isset($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
// Unmatched routes (e.g. an extension that is not installed) never reach the
// route-level CORS middleware, so their 404 reached browsers as an opaque
// CORS failure instead of a readable error. Emit the allow-origin header up
// front; Response::send() re-emits it via header() (replace) when middleware
// also sets it, so no duplicate header is produced.
if ($preflightOrigin !== '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'OPTIONS') {
    $earlyAllowOrigin = in_array('*', $preflightOrigins, true) ? '*' : (in_array($preflightOrigin, $preflightOrigins, true) ? $preflightOrigin : '');
    if ($earlyAllowOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $earlyAllowOrigin);
        header('Vary: Origin');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    $allowOrigin = in_array('*', $preflightOrigins, true) ? '*' : (in_array($preflightOrigin, $preflightOrigins, true) ? $preflightOrigin : '');
    if ($allowOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $allowOrigin);
        // Never advertise credentials for the wildcard: browsers reject the
        // combination and it would imply ambient cookies are readable.
        header('Access-Control-Allow-Credentials: ' . ($allowOrigin === '*' ? 'false' : 'true'));
    }
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET,POST,PUT,PATCH,DELETE,OPTIONS');
    $requestedHeaders = isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']) && is_string($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']) ? $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] : '';
    // X-Cart-Token: the storefront sends the cart access token when the
    // loyalty burn form reserves points for an unclaimed cart (PLATFORM-BUG-4:
    // without it the browser blocks the burn POST at the preflight).
    $safeHeaders = ['Content-Type', 'Authorization', 'X-Requested-With', 'X-Request-Id', 'X-Store-Id', 'X-Channel-Id', 'X-Locale', 'X-Currency', 'X-Cart-Token', 'X-Order-Token', 'X-Session-Id', 'X-Siro-FE', 'X-Correlation-Id', 'X-Causation-Id', 'X-Siro-Trace-Id', 'Idempotency-Key'];
    $echoHeaders = [];
    foreach (array_filter(array_map('trim', explode(',', $requestedHeaders))) as $requestedHeader) {
        foreach ($safeHeaders as $safeHeader) {
            if (strcasecmp($requestedHeader, $safeHeader) === 0) { $echoHeaders[] = $safeHeader; break; }
        }
    }
    header('Access-Control-Allow-Headers: ' . implode(',', $echoHeaders === [] ? $safeHeaders : array_values(array_unique($echoHeaders))));
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

require BASE_PATH . '/vendor/autoload.php';

$app = new App(BASE_PATH);

\Siro\Core\Router::setMiddlewareAliases([
    'auth' => \App\Middleware\AuthMiddleware::class,
    'throttle' => \App\Middleware\SecureThrottleMiddleware::class,
    'cors' => \Siro\Core\Middleware\CorsMiddleware::class,
    'json' => \Siro\Core\Middleware\JsonMiddleware::class,
    'cap' => \App\Middleware\CapabilityMiddleware::class,
    'correlation' => \App\Middleware\CorrelationIdMiddleware::class,
    'production-boundary' => \App\Middleware\ProductionBoundaryMiddleware::class,
]);

$app->boot();

// Storage disk: Siro\Core\Storage is never booted by the framework, so
// without this every Storage::put() lands in a cwd-relative path (php -S
// puts it under public/, FrankenPHP under /app) and the /storage/ URLs the
// app returns 404. SIRO_BASE_PATH pins the disk to this backend, and
// Storage::boot() reads STORAGE_PATH (default storage/app; set
// storage/public in .env so files land where the public/storage symlink
// serves them — see backend/.env.example).
if (!defined('SIRO_BASE_PATH')) define('SIRO_BASE_PATH', BASE_PATH);
\Siro\Core\Storage::boot();

(new \App\Providers\CommerceServiceProvider())->register($app);
$app->loadRoutes(BASE_PATH . '/routes/api.php');
$app->run();
