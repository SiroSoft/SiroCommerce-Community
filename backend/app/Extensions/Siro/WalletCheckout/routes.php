<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/wallet-checkout/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* and webhook are
 * unauthenticated and throttled (webhooks are Stripe-signature-verified in
 * the service, sessions verify order number + email). Mutations also get
 * Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\WalletCheckout\WalletCheckoutController;

require_once __DIR__ . '/src/WalletCheckoutService.php';
require_once __DIR__ . '/src/WalletCheckoutController.php';

return [
    ['GET', 'admin/settings', [WalletCheckoutController::class, 'settings'], ['cap:wallet-checkout:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [WalletCheckoutController::class, 'update'], ['cap:wallet-checkout:manage', 'throttle:20,1']],
    ['GET', 'admin/sessions', [WalletCheckoutController::class, 'sessions'], ['cap:wallet-checkout:manage', 'throttle:60,1']],
    ['GET', 'public', [WalletCheckoutController::class, 'publicSettings'], ['throttle:120,1']],
    ['POST', 'public/eligibility', [WalletCheckoutController::class, 'eligibility'], ['public', 'throttle:60,1']],
    ['POST', 'public/sessions', [WalletCheckoutController::class, 'createSession'], ['public', 'throttle:20,1']],
    ['POST', 'public/confirm', [WalletCheckoutController::class, 'confirmSession'], ['public', 'throttle:20,1']],
    ['GET', 'public/domain-association', [WalletCheckoutController::class, 'domainAssociation'], ['throttle:120,1']],
    ['POST', 'webhook', [WalletCheckoutController::class, 'webhook'], ['public', 'webhook', 'throttle:120,1']],
];
