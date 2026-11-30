<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/gift-cards/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * cap: on the same line (QIT route-auth check reads raw lines).
 * 'public' is the deliberate opt-in for the guest PDP intent + cart/
 * order-status reads (token-gated by the cart access token / the order
 * guest token); it is never combined with auth/cap:.
 */

use App\Extensions\Siro\GiftCards\GiftCardsController;

require_once __DIR__ . '/src/GiftCardsService.php';
require_once __DIR__ . '/src/GiftCardsRateLimited.php';
require_once __DIR__ . '/src/GiftCardsController.php';

return [
    ['GET', 'product-status', [GiftCardsController::class, 'productStatus'], ['public', 'throttle:60,1']],
    ['POST', 'intents', [GiftCardsController::class, 'createIntent'], ['public', 'throttle:120,1']],
    ['PUT', 'intents', [GiftCardsController::class, 'updateIntent'], ['public', 'throttle:60,1']],
    ['DELETE', 'intents', [GiftCardsController::class, 'deleteIntent'], ['public', 'throttle:60,1']],
    ['GET', 'cart/{cart_id}', [GiftCardsController::class, 'cart'], ['public', 'throttle:60,1']],
    ['GET', 'my-gift-cards', [GiftCardsController::class, 'myGiftCards'], ['auth', 'throttle:60,1']],
    ['GET', 'my-gift-cards/{id}/balance', [GiftCardsController::class, 'cardBalance'], ['auth', 'throttle:60,1']],
    ['POST', 'my-gift-cards/{id}/resend', [GiftCardsController::class, 'resend'], ['auth', 'throttle:20,1']],
    ['GET', 'order-status', [GiftCardsController::class, 'orderStatus'], ['public', 'throttle:60,1']],
    ['GET', 'admin/overview', [GiftCardsController::class, 'overview'], ['cap:gift-cards:manage', 'throttle:60,1']],
    ['GET', 'admin/cards', [GiftCardsController::class, 'cards'], ['cap:gift-cards:manage', 'throttle:60,1']],
    ['GET', 'admin/deliveries', [GiftCardsController::class, 'deliveries'], ['cap:gift-cards:manage', 'throttle:60,1']],
    ['GET', 'admin/settings', [GiftCardsController::class, 'settings'], ['cap:gift-cards:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [GiftCardsController::class, 'updateSettings'], ['cap:gift-cards:manage', 'throttle:20,1']],
    ['POST', 'admin/cards/{id}/void', [GiftCardsController::class, 'voidCard'], ['cap:gift-cards:manage', 'throttle:20,1']],
    ['POST', 'admin/cards/{id}/reissue', [GiftCardsController::class, 'reissue'], ['cap:gift-cards:manage', 'throttle:20,1']],
    ['POST', 'admin/deliveries/{id}/resend', [GiftCardsController::class, 'resendDelivery'], ['cap:gift-cards:manage', 'throttle:20,1']],
];
