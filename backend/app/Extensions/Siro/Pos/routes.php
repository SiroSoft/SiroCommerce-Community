<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/pos/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * Every route is admin-only (cap:pos:manage, held by owner/admin via
 * RULE-E7); there is no public/storefront surface. Mutations also get
 * Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\Pos\PosController;

require_once __DIR__ . '/src/PosService.php';
require_once __DIR__ . '/src/PosController.php';

return [
    ['GET', 'admin/settings', [PosController::class, 'settings'], ['cap:pos:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [PosController::class, 'updateSettings'], ['cap:pos:manage', 'throttle:20,1']],
    ['GET', 'admin/products', [PosController::class, 'products'], ['cap:pos:manage', 'throttle:120,1']],
    ['GET', 'admin/customers', [PosController::class, 'customers'], ['cap:pos:manage', 'throttle:60,1']],
    ['POST', 'admin/sales', [PosController::class, 'createSale'], ['cap:pos:manage', 'throttle:60,1']],
    ['GET', 'admin/transactions', [PosController::class, 'transactions'], ['cap:pos:manage', 'throttle:60,1']],
    ['GET', 'admin/transactions/{id}', [PosController::class, 'transaction'], ['cap:pos:manage', 'throttle:60,1']],
    ['GET', 'admin/summary', [PosController::class, 'summary'], ['cap:pos:manage', 'throttle:60,1']],
    ['GET', 'admin/barcodes', [PosController::class, 'barcodes'], ['cap:pos:manage', 'throttle:60,1']],
    ['PUT', 'admin/barcodes', [PosController::class, 'saveBarcode'], ['cap:pos:manage', 'throttle:20,1']],
    ['POST', 'admin/barcodes/delete', [PosController::class, 'deleteBarcode'], ['cap:pos:manage', 'throttle:20,1']],
];
