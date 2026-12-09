<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/bulk-product-import/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * Every route is admin-only (manifest permission); there is no public
 * surface. Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\BulkProductImport\BulkImportController;

require_once __DIR__ . '/src/BulkImportValues.php';
require_once __DIR__ . '/src/BulkImportReader.php';
require_once __DIR__ . '/src/BulkImportService.php';
require_once __DIR__ . '/src/BulkImportController.php';

return [
    ['GET', 'admin/status', [BulkImportController::class, 'status'], ['cap:bulk-product-import:manage', 'throttle:60,1']],
    ['GET', 'admin/template', [BulkImportController::class, 'template'], ['cap:bulk-product-import:manage', 'throttle:20,1']],
    ['POST', 'admin/preview', [BulkImportController::class, 'preview'], ['cap:bulk-product-import:manage', 'throttle:20,1']],
    ['POST', 'admin/validate', [BulkImportController::class, 'validateImport'], ['cap:bulk-product-import:manage', 'throttle:20,1']],
    ['POST', 'admin/jobs', [BulkImportController::class, 'createJob'], ['cap:bulk-product-import:manage', 'throttle:10,1']],
    ['GET', 'admin/jobs', [BulkImportController::class, 'jobs'], ['cap:bulk-product-import:manage', 'throttle:60,1']],
    ['GET', 'admin/jobs/{id}', [BulkImportController::class, 'job'], ['cap:bulk-product-import:manage', 'throttle:120,1']],
    ['POST', 'admin/jobs/{id}/process', [BulkImportController::class, 'processJob'], ['cap:bulk-product-import:manage', 'throttle:120,1']],
    ['POST', 'admin/jobs/{id}/cancel', [BulkImportController::class, 'cancelJob'], ['cap:bulk-product-import:manage', 'throttle:20,1']],
    ['POST', 'admin/jobs/{id}/delete', [BulkImportController::class, 'deleteJob'], ['cap:bulk-product-import:manage', 'throttle:20,1']],
    ['GET', 'admin/jobs/{id}/errors', [BulkImportController::class, 'errorReport'], ['cap:bulk-product-import:manage', 'throttle:20,1']],
];
