<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/frequently-bought-together/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public is unauthenticated and
 * throttled. Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\FrequentlyBoughtTogether\FrequentlyBoughtTogetherController;

require_once __DIR__ . '/src/FrequentlyBoughtTogetherService.php';
require_once __DIR__ . '/src/FrequentlyBoughtTogetherController.php';

return [
    ['GET', 'admin/settings', [FrequentlyBoughtTogetherController::class, 'settings'], ['cap:fbt:manage', 'throttle:60,1']],
    ['GET', 'admin/stats', [FrequentlyBoughtTogetherController::class, 'stats'], ['cap:fbt:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [FrequentlyBoughtTogetherController::class, 'update'], ['cap:fbt:manage', 'throttle:20,1']],
    ['GET', 'public', [FrequentlyBoughtTogetherController::class, 'publicSettings'], ['throttle:120,1']],
];
