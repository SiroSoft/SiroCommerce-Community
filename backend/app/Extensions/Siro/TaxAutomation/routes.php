<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/tax-automation/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/calculate is guest-safe
 * (no credentials, never records sales) and throttled. Mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * its cap:/public marker on the same line (QIT route-auth check).
 */

use App\Extensions\Siro\TaxAutomation\TaxAutomationController;

require_once __DIR__ . '/src/EuVatEngine.php';
require_once __DIR__ . '/src/TaxAutomationTransport.php';
require_once __DIR__ . '/src/FakeTaxTransport.php';
require_once __DIR__ . '/src/TaxAutomationService.php';
require_once __DIR__ . '/src/TaxAutomationController.php';

return [
    ['POST', 'public/calculate', [TaxAutomationController::class, 'publicCalculate'], ['throttle:60,1', 'public']],
    ['GET', 'admin/settings', [TaxAutomationController::class, 'settings'], ['cap:tax-automation:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [TaxAutomationController::class, 'updateSettings'], ['cap:tax-automation:manage', 'throttle:20,1']],
    ['GET', 'admin/rates', [TaxAutomationController::class, 'rates'], ['cap:tax-automation:manage', 'throttle:60,1']],
    ['POST', 'admin/rates', [TaxAutomationController::class, 'saveRate'], ['cap:tax-automation:manage', 'throttle:20,1']],
    ['DELETE', 'admin/rates/{id}', [TaxAutomationController::class, 'deleteRate'], ['cap:tax-automation:manage', 'throttle:20,1']],
    ['POST', 'admin/calculate', [TaxAutomationController::class, 'calculate'], ['cap:tax-automation:manage', 'throttle:60,1']],
    ['GET', 'admin/oss', [TaxAutomationController::class, 'oss'], ['cap:tax-automation:manage', 'throttle:60,1']],
];
