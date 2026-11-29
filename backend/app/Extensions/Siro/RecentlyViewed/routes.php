<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/recently-viewed/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public is unauthenticated and
 * throttled. Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\RecentlyViewed\RecentlyViewedController;

require_once __DIR__ . '/src/RecentlyViewedService.php';
require_once __DIR__ . '/src/RecentlyViewedController.php';

return [
    ['GET', 'admin/settings', [RecentlyViewedController::class, 'settings'], ['cap:recently-viewed:manage', 'throttle:60,1']],
    ['GET', 'admin/stats', [RecentlyViewedController::class, 'stats'], ['cap:recently-viewed:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [RecentlyViewedController::class, 'update'], ['cap:recently-viewed:manage', 'throttle:20,1']],
    ['GET', 'public', [RecentlyViewedController::class, 'publicSettings'], ['throttle:120,1']],
];
