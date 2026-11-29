<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/preorder-sales/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * cap: on the same line (QIT route-auth check reads raw lines).
 * 'public' is the deliberate opt-in for the guest PDP add + window/cart/
 * order-status reads (token-gated by the cart access token / the order
 * guest token); it is never combined with auth/cap:.
 */

use App\Extensions\Siro\PreorderSales\PreorderSalesController;

require_once __DIR__ . '/src/PreorderSalesService.php';
require_once __DIR__ . '/src/PreorderSalesController.php';

return [
    ['GET', 'windows', [PreorderSalesController::class, 'windows'], ['public', 'throttle:60,1']],
    ['POST', 'cart', [PreorderSalesController::class, 'addToCart'], ['public', 'throttle:20,1']],
    ['GET', 'cart/{cart_id}', [PreorderSalesController::class, 'cart'], ['public', 'throttle:60,1']],
    ['GET', 'my-preorders', [PreorderSalesController::class, 'myPreorders'], ['auth', 'throttle:60,1']],
    ['GET', 'order-status', [PreorderSalesController::class, 'orderStatus'], ['public', 'throttle:60,1']],
    ['GET', 'admin/overview', [PreorderSalesController::class, 'overview'], ['cap:preorder-sales:manage', 'throttle:60,1']],
    ['GET', 'admin/queue', [PreorderSalesController::class, 'queue'], ['cap:preorder-sales:manage', 'throttle:60,1']],
    ['GET', 'admin/windows', [PreorderSalesController::class, 'windowsAdmin'], ['cap:preorder-sales:manage', 'throttle:60,1']],
    ['GET', 'admin/date-history', [PreorderSalesController::class, 'dateHistory'], ['cap:preorder-sales:manage', 'throttle:60,1']],
    ['GET', 'admin/allocation-log', [PreorderSalesController::class, 'allocationLog'], ['cap:preorder-sales:manage', 'throttle:60,1']],
    ['GET', 'admin/settings', [PreorderSalesController::class, 'settings'], ['cap:preorder-sales:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [PreorderSalesController::class, 'updateSettings'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/windows', [PreorderSalesController::class, 'createWindow'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['PUT', 'admin/windows/{id}', [PreorderSalesController::class, 'updateWindow'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/windows/{id}/change-date-preview', [PreorderSalesController::class, 'changeDatePreview'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/windows/{id}/change-date', [PreorderSalesController::class, 'changeDate'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/windows/{id}/close', [PreorderSalesController::class, 'closeWindow'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/windows/{id}/reopen', [PreorderSalesController::class, 'reopenWindow'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/queue/{id}/allocate', [PreorderSalesController::class, 'allocate'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/queue/{id}/cancel', [PreorderSalesController::class, 'cancel'], ['cap:preorder-sales:manage', 'throttle:20,1']],
    ['POST', 'admin/run-allocation', [PreorderSalesController::class, 'runAllocation'], ['cap:preorder-sales:manage', 'throttle:20,1']],
];
