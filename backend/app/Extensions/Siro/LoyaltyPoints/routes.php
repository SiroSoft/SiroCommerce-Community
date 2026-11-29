<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/loyalty-points/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * Every mutating row carries cap:/auth on the same line (QIT route-auth
 * check reads raw lines). `public` only on the read-only settings
 * endpoint, never combined with auth/cap:. The admin overview is
 * owner-only (`auth:owner`): its ledger/account totals come from the core
 * loyalty tables, which carry no store/channel column, so the numbers are
 * global and must not be shown to store-scoped admins.
 */

use App\Extensions\Siro\LoyaltyPoints\LoyaltyPointsController;

require_once __DIR__ . '/src/LoyaltyPointsService.php';
require_once __DIR__ . '/src/LoyaltyPointsController.php';

return [
    ['GET', 'history', [LoyaltyPointsController::class, 'history'], ['auth', 'throttle:60,1']],
    ['GET', 'settings/public', [LoyaltyPointsController::class, 'publicSettings'], ['public', 'throttle:60,1']],
    ['POST', 'burn', [LoyaltyPointsController::class, 'burn'], ['auth', 'throttle:20,1']],
    ['POST', 'burn/void', [LoyaltyPointsController::class, 'voidBurn'], ['auth', 'throttle:20,1']],
    ['POST', 'consume', [LoyaltyPointsController::class, 'consume'], ['auth', 'throttle:20,1']],
    ['GET', 'admin/overview', [LoyaltyPointsController::class, 'overview'], ['auth:owner', 'throttle:60,1']],
    ['GET', 'admin/redemptions', [LoyaltyPointsController::class, 'redemptions'], ['cap:loyalty-points:manage', 'throttle:60,1']],
    ['GET', 'admin/settings', [LoyaltyPointsController::class, 'getSettings'], ['cap:loyalty-points:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [LoyaltyPointsController::class, 'updateSettings'], ['cap:loyalty-points:manage', 'throttle:20,1']],
];
