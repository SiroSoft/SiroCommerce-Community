<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/returns-rma/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is guest-safe (the
 * controller verifies order number + email itself) and throttled.
 * Mutations also get Idempotency-Key enforcement from the loader. Every
 * mutating row carries its auth marker on the same line (QIT route-auth
 * check reads raw lines).
 */

use App\Extensions\Siro\ReturnsRma\ReturnsRmaController;

require_once __DIR__ . '/src/ReturnsRmaService.php';
require_once __DIR__ . '/src/ReturnsRmaController.php';

return [
    // Guest-safe shopper surface (order number + email verified in-handler).
    ['GET', 'public', [ReturnsRmaController::class, 'publicSettings'], ['throttle:120,1', 'public']],
    ['POST', 'public/requests', [ReturnsRmaController::class, 'create'], ['throttle:10,1', 'public']],
    ['POST', 'public/status', [ReturnsRmaController::class, 'status'], ['throttle:20,1', 'public']],
    // Admin (cap: implies auth via the loader).
    ['GET', 'admin/overview', [ReturnsRmaController::class, 'overview'], ['cap:returns-rma:manage', 'throttle:60,1']],
    ['GET', 'admin/requests', [ReturnsRmaController::class, 'requests'], ['cap:returns-rma:manage', 'throttle:60,1']],
    ['GET', 'admin/requests/{id}', [ReturnsRmaController::class, 'requestDetail'], ['cap:returns-rma:manage', 'throttle:60,1']],
    ['POST', 'admin/requests/{id}/transition', [ReturnsRmaController::class, 'transition'], ['cap:returns-rma:manage', 'throttle:20,1']],
    ['GET', 'admin/settings', [ReturnsRmaController::class, 'settings'], ['cap:returns-rma:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [ReturnsRmaController::class, 'updateSettings'], ['cap:returns-rma:manage', 'throttle:20,1']],
];
