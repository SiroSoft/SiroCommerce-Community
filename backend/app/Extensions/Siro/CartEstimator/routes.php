<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/cart-estimator/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission (cap: implies auth);
 * public is unauthenticated and throttled. Mutations also get
 * Idempotency-Key enforcement from the loader.
 *
 * There is no guest-mutation route: the plugin performs no guest mutation
 * (estimates are computed client-side against core endpoints).
 */

use App\Extensions\Siro\CartEstimator\CartEstimatorController;

require_once __DIR__ . '/src/CartEstimatorService.php';
require_once __DIR__ . '/src/CartEstimatorController.php';

return [
    ['GET', 'admin/settings', [CartEstimatorController::class, 'settings'], ['cap:cart-estimator:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [CartEstimatorController::class, 'update'], ['cap:cart-estimator:manage', 'throttle:20,1']],
    ['GET', 'public', [CartEstimatorController::class, 'publicSettings'], ['throttle:120,1']],
];
