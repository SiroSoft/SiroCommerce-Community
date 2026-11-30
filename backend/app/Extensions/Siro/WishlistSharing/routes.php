<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/wishlist-sharing/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; owner routes use the signed-in
 * session (`auth`); the shared read + beacon are deliberately public
 * (`'public'` + throttle) — the 256-bit token is the credential. Mutations
 * get Idempotency-Key enforcement from the loader. Every mutating row
 * carries its auth marker on the same line (QIT route-auth check reads
 * raw lines).
 */

use App\Extensions\Siro\WishlistSharing\WishlistSharingController;

require_once __DIR__ . '/src/WishlistSharingService.php';
require_once __DIR__ . '/src/WishlistSharingController.php';

return [
    // Signed-in owner (session customer id IS the owner identity, SPEC §5.4).
    ['GET', 'mine', [WishlistSharingController::class, 'mine'], ['auth', 'throttle:60,1']],
    ['PUT', 'mine', [WishlistSharingController::class, 'updateMine'], ['auth', 'throttle:20,1']],
    ['POST', 'mine/regenerate', [WishlistSharingController::class, 'regenerate'], ['auth', 'throttle:20,1']],
    ['POST', 'mine/revoke', [WishlistSharingController::class, 'revoke'], ['auth', 'throttle:20,1']],
    // Public (token-gated, no oracle: every failure is the same 404).
    ['GET', 'shared/{token}', [WishlistSharingController::class, 'shared'], ['public', 'throttle:60,1']],
    ['POST', 'shared/{token}/converted', [WishlistSharingController::class, 'converted'], ['public', 'throttle:20,1']],
    // Admin (cap: implies auth via the loader).
    ['GET', 'admin/overview', [WishlistSharingController::class, 'overview'], ['cap:wishlist-sharing:manage', 'throttle:60,1']],
    ['GET', 'admin/shares', [WishlistSharingController::class, 'shares'], ['cap:wishlist-sharing:manage', 'throttle:60,1']],
    ['POST', 'admin/shares/{id}/revoke', [WishlistSharingController::class, 'revokeShare'], ['cap:wishlist-sharing:manage', 'throttle:20,1']],
    ['GET', 'admin/settings', [WishlistSharingController::class, 'settings'], ['cap:wishlist-sharing:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [WishlistSharingController::class, 'updateSettings'], ['cap:wishlist-sharing:manage', 'throttle:20,1']],
];
