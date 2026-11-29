<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/review-requests/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * cap: on the same line (QIT route-auth check reads raw lines).
 */

use App\Extensions\Siro\ReviewRequests\ReviewRequestsController;

require_once __DIR__ . '/src/ReviewRequestsService.php';
require_once __DIR__ . '/src/ReviewRequestsController.php';

return [
    ['GET', 'admin/overview', [ReviewRequestsController::class, 'overview'], ['cap:review-requests:manage', 'throttle:60,1']],
    ['GET', 'admin/requests', [ReviewRequestsController::class, 'requests'], ['cap:review-requests:manage', 'throttle:60,1']],
    ['GET', 'admin/settings', [ReviewRequestsController::class, 'settings'], ['cap:review-requests:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [ReviewRequestsController::class, 'updateSettings'], ['cap:review-requests:manage', 'throttle:20,1']],
    ['POST', 'admin/requests/{id}/resend', [ReviewRequestsController::class, 'resend'], ['cap:review-requests:manage', 'throttle:20,1']],
];
