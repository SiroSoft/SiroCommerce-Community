<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/flat-rate-shipping/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public is unauthenticated and
 * throttled. Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\FlatRateShipping\FlatRateSettingsController;

require_once __DIR__ . '/src/FlatRateSettingsService.php';
require_once __DIR__ . '/src/FlatRateSettingsController.php';

return [
    ['GET', 'admin/settings', [FlatRateSettingsController::class, 'settings'], ['cap:flat-rate:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [FlatRateSettingsController::class, 'update'], ['cap:flat-rate:manage', 'throttle:20,1']],
    ['GET', 'public', [FlatRateSettingsController::class, 'publicSettings'], ['throttle:120,1']],
];
