<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/gdpr-requests/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * its auth marker on the same line (QIT route-auth check reads raw lines).
 */

use App\Extensions\Siro\GdprRequests\GdprRequestsController;

require_once __DIR__ . '/src/DuplicateRequestException.php';
require_once __DIR__ . '/src/GdprRequestsService.php';
require_once __DIR__ . '/src/GdprRequestsController.php';

return [
    // Signed-in shopper (session auth IS the verification, SPEC §3.4).
    ['POST', 'requests', [GdprRequestsController::class, 'submit'], ['auth', 'throttle:20,1']],
    ['GET', 'requests', [GdprRequestsController::class, 'list'], ['auth', 'throttle:60,1']],
    ['POST', 'requests/{id}/cancel', [GdprRequestsController::class, 'cancel'], ['auth', 'throttle:20,1']],
    ['POST', 'requests/{id}/confirm', [GdprRequestsController::class, 'confirm'], ['auth', 'throttle:20,1']],
    ['GET', 'requests/{id}/download', [GdprRequestsController::class, 'downloadMine'], ['auth', 'throttle:20,1']],
    // Guest (public token routes; the controller verifies ownership itself).
    ['POST', 'public/requests', [GdprRequestsController::class, 'submitGuest'], ['throttle:10,1', 'public']],
    ['GET', 'public/verify', [GdprRequestsController::class, 'verifyGuest'], ['throttle:20,1', 'public']],
    ['POST', 'public/resend-verify', [GdprRequestsController::class, 'resendVerify'], ['throttle:10,1', 'public']],
    ['POST', 'public/requests/{id}/cancel', [GdprRequestsController::class, 'cancelGuest'], ['throttle:10,1', 'public']],
    ['GET', 'public/download', [GdprRequestsController::class, 'downloadGuest'], ['throttle:20,1', 'public']],
    // Admin (cap: implies auth via the loader).
    ['GET', 'admin/overview', [GdprRequestsController::class, 'overview'], ['cap:gdpr-requests:manage', 'throttle:60,1']],
    ['GET', 'admin/requests', [GdprRequestsController::class, 'requests'], ['cap:gdpr-requests:manage', 'throttle:60,1']],
    ['GET', 'admin/requests/{id}', [GdprRequestsController::class, 'requestDetail'], ['cap:gdpr-requests:manage', 'throttle:60,1']],
    ['GET', 'admin/direct', [GdprRequestsController::class, 'direct'], ['cap:gdpr-requests:manage', 'throttle:60,1']],
    ['GET', 'admin/settings', [GdprRequestsController::class, 'settings'], ['cap:gdpr-requests:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [GdprRequestsController::class, 'updateSettings'], ['cap:gdpr-requests:manage', 'throttle:20,1']],
    ['POST', 'admin/requests/{id}/approve', [GdprRequestsController::class, 'approve'], ['cap:gdpr-requests:manage', 'throttle:20,1']],
    ['POST', 'admin/requests/{id}/reject', [GdprRequestsController::class, 'reject'], ['cap:gdpr-requests:manage', 'throttle:20,1']],
    ['POST', 'admin/requests/{id}/block', [GdprRequestsController::class, 'block'], ['cap:gdpr-requests:manage', 'throttle:20,1']],
    ['GET', 'admin/requests/{id}/dry-run', [GdprRequestsController::class, 'dryRun'], ['cap:gdpr-requests:manage', 'throttle:60,1']],
    ['POST', 'admin/requests/{id}/fulfil', [GdprRequestsController::class, 'fulfil'], ['cap:gdpr-requests:manage', 'throttle:20,1']],
    ['POST', 'admin/requests/{id}/close', [GdprRequestsController::class, 'close'], ['cap:gdpr-requests:manage', 'throttle:20,1']],
];
