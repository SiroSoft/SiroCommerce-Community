<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/customer-wallet/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * Customer routes require auth and always resolve the wallet from the
 * signed-in user (no customer_id parameter). Admin money routes
 * require the manifest permission plus an Idempotency-Key header
 * (enforced in the controller). `public` only on the read-only
 * settings endpoint, never combined with auth/cap:.
 */

use App\Extensions\Siro\CustomerWallet\CustomerWalletController;

require_once __DIR__ . '/src/CustomerWalletService.php';
require_once __DIR__ . '/src/CustomerWalletController.php';

return [
    ['GET', 'wallet', [CustomerWalletController::class, 'myWallet'], ['auth', 'throttle:60,1']],
    ['GET', 'settings/public', [CustomerWalletController::class, 'publicSettings'], ['public', 'throttle:60,1']],
    ['GET', 'selection', [CustomerWalletController::class, 'selection'], ['auth', 'throttle:60,1']],
    ['POST', 'select', [CustomerWalletController::class, 'select'], ['auth', 'throttle:20,1']],
    ['POST', 'release', [CustomerWalletController::class, 'release'], ['auth', 'throttle:20,1']],
    ['POST', 'topup', [CustomerWalletController::class, 'topup'], ['auth', 'throttle:10,1']],
    ['GET', 'admin/settings', [CustomerWalletController::class, 'settings'], ['cap:customer-wallet:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [CustomerWalletController::class, 'updateSettings'], ['cap:customer-wallet:manage', 'throttle:20,1']],
    ['GET', 'admin/overview', [CustomerWalletController::class, 'overview'], ['cap:customer-wallet:manage', 'throttle:60,1']],
    ['GET', 'admin/wallets', [CustomerWalletController::class, 'wallets'], ['cap:customer-wallet:manage', 'throttle:60,1']],
    ['GET', 'admin/wallets/{id}', [CustomerWalletController::class, 'wallet'], ['cap:customer-wallet:manage', 'throttle:60,1']],
    ['POST', 'admin/credit', [CustomerWalletController::class, 'credit'], ['cap:customer-wallet:manage', 'throttle:20,1']],
    ['POST', 'admin/adjust', [CustomerWalletController::class, 'adjust'], ['cap:customer-wallet:manage', 'throttle:20,1']],
];
