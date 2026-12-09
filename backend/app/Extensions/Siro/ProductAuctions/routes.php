<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/product-auctions/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is the storefront
 * read contract (live/ended auctions only, bidders partially masked)
 * behind `optional-auth`: guests read anonymously, a signed-in viewer
 * is attached so is_winner/is_offered/is_highest_bidder/is_mine and
 * the winner's order_id are truthful on PDP/list/detail;
 * bidding and the winner/offer actions require a signed-in customer
 * (`auth`) and the bidder identity always comes from the session.
 * Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\ProductAuctions\ProductAuctionsController;

require_once __DIR__ . '/src/ProductAuctionsService.php';
require_once __DIR__ . '/src/ProductAuctionsController.php';

return [
    ['GET', 'admin/auctions', [ProductAuctionsController::class, 'adminAuctions'], ['cap:product-auctions:manage', 'throttle:60,1']],
    ['POST', 'admin/auctions', [ProductAuctionsController::class, 'saveAuction'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['POST', 'admin/auctions/{id}/publish', [ProductAuctionsController::class, 'publishAuction'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['POST', 'admin/auctions/{id}/cancel', [ProductAuctionsController::class, 'cancelAuction'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['POST', 'admin/auctions/{id}/close', [ProductAuctionsController::class, 'closeAuction'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['POST', 'admin/auctions/{id}/delete', [ProductAuctionsController::class, 'deleteAuction'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['POST', 'admin/auctions/{id}/reject-proof', [ProductAuctionsController::class, 'rejectProof'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['GET', 'admin/auctions/{id}/bids', [ProductAuctionsController::class, 'adminBids'], ['cap:product-auctions:manage', 'throttle:60,1']],
    ['GET', 'admin/products', [ProductAuctionsController::class, 'adminProducts'], ['cap:product-auctions:manage', 'throttle:60,1']],
    ['GET', 'admin/settings', [ProductAuctionsController::class, 'adminSettings'], ['cap:product-auctions:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [ProductAuctionsController::class, 'saveSettings'], ['cap:product-auctions:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [ProductAuctionsController::class, 'adminStatus'], ['cap:product-auctions:manage', 'throttle:60,1']],
    ['GET', 'public/status', [ProductAuctionsController::class, 'publicStatus'], ['optional-auth', 'throttle:120,1']],
    ['GET', 'public/auctions', [ProductAuctionsController::class, 'publicAuctions'], ['optional-auth', 'throttle:120,1']],
    ['GET', 'public/auctions/{id}', [ProductAuctionsController::class, 'publicAuction'], ['optional-auth', 'throttle:120,1']],
    ['POST', 'auctions/{id}/bid', [ProductAuctionsController::class, 'placeBid'], ['auth', 'throttle:30,1']],
    ['POST', 'auctions/{id}/accept-offer', [ProductAuctionsController::class, 'acceptOffer'], ['auth', 'throttle:20,1']],
    ['GET', 'mine', [ProductAuctionsController::class, 'mine'], ['auth', 'throttle:60,1']],
    ['POST', 'mine/notifications/read', [ProductAuctionsController::class, 'markNotificationsRead'], ['auth', 'throttle:20,1']],
];
