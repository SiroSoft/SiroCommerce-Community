<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/digital-downloads/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * cap:/public on the same line (QIT route-auth check reads raw lines).
 * 'public' is the deliberate opt-in for the guest lookup (order number +
 * email, throttled) and the signed-token download; it is never combined
 * with auth/cap:.
 */

use App\Extensions\Siro\DigitalDownloads\DigitalDownloadsController;

require_once __DIR__ . '/src/DigitalDownloadsService.php';
require_once __DIR__ . '/src/DigitalDownloadsController.php';

return [
    ['GET', 'download/{token}', [DigitalDownloadsController::class, 'download'], ['public', 'throttle:30,1']],
    ['POST', 'lookup', [DigitalDownloadsController::class, 'lookup'], ['public', 'throttle:20,1']],
    ['GET', 'admin/overview', [DigitalDownloadsController::class, 'overview'], ['cap:digital-downloads:manage', 'throttle:60,1']],
    ['GET', 'admin/assets', [DigitalDownloadsController::class, 'assets'], ['cap:digital-downloads:manage', 'throttle:60,1']],
    ['POST', 'admin/assets', [DigitalDownloadsController::class, 'createAsset'], ['cap:digital-downloads:manage', 'throttle:20,1']],
    ['PUT', 'admin/assets/{id}', [DigitalDownloadsController::class, 'updateAsset'], ['cap:digital-downloads:manage', 'throttle:20,1']],
    ['DELETE', 'admin/assets/{id}', [DigitalDownloadsController::class, 'deleteAsset'], ['cap:digital-downloads:manage', 'throttle:20,1']],
    ['GET', 'admin/entitlements', [DigitalDownloadsController::class, 'entitlements'], ['cap:digital-downloads:manage', 'throttle:60,1']],
    ['POST', 'admin/entitlements', [DigitalDownloadsController::class, 'grant'], ['cap:digital-downloads:manage', 'throttle:20,1']],
    ['POST', 'admin/entitlements/{id}/revoke', [DigitalDownloadsController::class, 'revoke'], ['cap:digital-downloads:manage', 'throttle:20,1']],
];
