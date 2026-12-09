<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/hosted-search/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; search is the public
 * storefront contract (throttled, falls back to native search).
 * Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\HostedSearch\HostedSearchController;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/HostedSearchService.php';
require_once __DIR__ . '/src/HostedSearchController.php';

return [
    ['GET', 'admin/settings', [HostedSearchController::class, 'settings'], ['cap:hosted-search:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [HostedSearchController::class, 'update'], ['cap:hosted-search:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [HostedSearchController::class, 'status'], ['cap:hosted-search:manage', 'throttle:60,1']],
    ['POST', 'admin/reindex', [HostedSearchController::class, 'reindex'], ['cap:hosted-search:manage', 'throttle:10,1']],
    ['POST', 'admin/sync-product', [HostedSearchController::class, 'syncProduct'], ['cap:hosted-search:manage', 'throttle:60,1']],
    ['POST', 'admin/delete-product', [HostedSearchController::class, 'deleteProduct'], ['cap:hosted-search:manage', 'throttle:60,1']],
    ['GET', 'search', [HostedSearchController::class, 'search'], ['throttle:120,1']],
];
