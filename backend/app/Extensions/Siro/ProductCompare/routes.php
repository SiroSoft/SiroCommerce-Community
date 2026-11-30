<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/product-compare/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public is unauthenticated and
 * throttled. Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\ProductCompare\ProductCompareController;

require_once __DIR__ . '/src/ProductCompareService.php';
require_once __DIR__ . '/src/ProductCompareController.php';

return [
    ['GET', 'admin/settings', [ProductCompareController::class, 'settings'], ['cap:product-compare:manage', 'throttle:60,1']],
    ['GET', 'admin/stats', [ProductCompareController::class, 'stats'], ['cap:product-compare:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [ProductCompareController::class, 'update'], ['cap:product-compare:manage', 'throttle:20,1']],
    ['GET', 'public', [ProductCompareController::class, 'publicSettings'], ['throttle:120,1']],
];
