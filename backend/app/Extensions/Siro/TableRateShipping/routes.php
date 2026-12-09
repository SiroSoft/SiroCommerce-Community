<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/table-rate-shipping/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is the storefront
 * contract (cart-bound rate list + rate selection). Mutations also get
 * Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\TableRateShipping\TableRateController;

require_once __DIR__ . '/src/TableRateService.php';
require_once __DIR__ . '/src/TableRateController.php';

return [
    ['GET', 'admin/status', [TableRateController::class, 'status'], ['cap:table-rate:manage', 'throttle:60,1']],
    ['GET', 'admin/zones', [TableRateController::class, 'zones'], ['cap:table-rate:manage', 'throttle:60,1']],
    ['PUT', 'admin/zones', [TableRateController::class, 'saveZone'], ['cap:table-rate:manage', 'throttle:20,1']],
    ['POST', 'admin/zones/delete', [TableRateController::class, 'deleteZone'], ['cap:table-rate:manage', 'throttle:20,1']],
    ['GET', 'admin/rates', [TableRateController::class, 'rates'], ['cap:table-rate:manage', 'throttle:60,1']],
    ['PUT', 'admin/rates', [TableRateController::class, 'saveRate'], ['cap:table-rate:manage', 'throttle:20,1']],
    ['POST', 'admin/rates/delete', [TableRateController::class, 'deleteRate'], ['cap:table-rate:manage', 'throttle:20,1']],
    ['POST', 'admin/preview', [TableRateController::class, 'preview'], ['cap:table-rate:manage', 'throttle:60,1']],
    ['GET', 'admin/export', [TableRateController::class, 'exportCsv'], ['cap:table-rate:manage', 'throttle:20,1']],
    ['POST', 'admin/import', [TableRateController::class, 'importCsv'], ['cap:table-rate:manage', 'throttle:20,1']],
    ['GET', 'public/rates', [TableRateController::class, 'publicRates'], ['public', 'throttle:120,1']],
    ['POST', 'public/select', [TableRateController::class, 'publicSelect'], ['public', 'throttle:60,1']],
];
