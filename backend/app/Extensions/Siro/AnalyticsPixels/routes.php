<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/analytics-pixels/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public is unauthenticated and
 * throttled. Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\AnalyticsPixels\AnalyticsPixelsController;

require_once __DIR__ . '/src/AnalyticsPixelsService.php';
require_once __DIR__ . '/src/AnalyticsPixelsController.php';

return [
    ['GET', 'admin/settings', [AnalyticsPixelsController::class, 'settings'], ['cap:analytics-pixels:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [AnalyticsPixelsController::class, 'update'], ['cap:analytics-pixels:manage', 'throttle:20,1']],
    ['GET', 'public', [AnalyticsPixelsController::class, 'publicSettings'], ['throttle:120,1']],
];
