<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/accounting-sync/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * Every route is admin-only (manifest permission): accounting credentials
 * and financial records never reach the storefront. Mutations also get
 * Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\AccountingSync\AccountingSyncController;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/AccountingSyncService.php';
require_once __DIR__ . '/src/AccountingSyncController.php';

return [
    ['GET', 'admin/settings', [AccountingSyncController::class, 'settings'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [AccountingSyncController::class, 'update'], ['cap:accounting-sync:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [AccountingSyncController::class, 'status'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['GET', 'admin/records', [AccountingSyncController::class, 'records'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['GET', 'admin/log', [AccountingSyncController::class, 'log'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['POST', 'admin/sync', [AccountingSyncController::class, 'syncBatch'], ['cap:accounting-sync:manage', 'throttle:10,1']],
    ['POST', 'admin/sync-order', [AccountingSyncController::class, 'syncOrder'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['POST', 'admin/sync-customer', [AccountingSyncController::class, 'syncCustomer'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['POST', 'admin/sync-credit-note', [AccountingSyncController::class, 'syncCreditNote'], ['cap:accounting-sync:manage', 'throttle:60,1']],
    ['POST', 'admin/retry', [AccountingSyncController::class, 'retry'], ['cap:accounting-sync:manage', 'throttle:10,1']],
    ['POST', 'admin/refresh-token', [AccountingSyncController::class, 'refreshToken'], ['cap:accounting-sync:manage', 'throttle:10,1']],
];
