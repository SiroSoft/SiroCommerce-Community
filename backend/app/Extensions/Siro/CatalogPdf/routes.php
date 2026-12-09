<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/catalog-pdf/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * Admin-only: every route requires the manifest permission; there is no
 * public/storefront contract. Mutations also get Idempotency-Key
 * enforcement from the loader. Generate is throttled harder because it
 * renders a document synchronously.
 */

use App\Extensions\Siro\CatalogPdf\CatalogPdfController;

require_once __DIR__ . '/src/TrueTypeFont.php';
require_once __DIR__ . '/src/PdfDocument.php';
require_once __DIR__ . '/src/CatalogPdfService.php';
require_once __DIR__ . '/src/CatalogPdfController.php';

return [
    ['GET', 'admin/settings', [CatalogPdfController::class, 'settings'], ['cap:catalog-pdf:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [CatalogPdfController::class, 'update'], ['cap:catalog-pdf:manage', 'throttle:20,1']],
    ['GET', 'admin/options', [CatalogPdfController::class, 'options'], ['cap:catalog-pdf:manage', 'throttle:60,1']],
    ['GET', 'admin/status', [CatalogPdfController::class, 'status'], ['cap:catalog-pdf:manage', 'throttle:60,1']],
    ['GET', 'admin/generations', [CatalogPdfController::class, 'generations'], ['cap:catalog-pdf:manage', 'throttle:60,1']],
    ['POST', 'admin/generate', [CatalogPdfController::class, 'generate'], ['cap:catalog-pdf:manage', 'throttle:10,1']],
];
