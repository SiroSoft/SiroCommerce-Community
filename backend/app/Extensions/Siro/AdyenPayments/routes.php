<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/adyen-payments/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* and webhook are
 * unauthenticated and throttled (webhooks are HMAC-signature-verified in
 * the service, session creation/status verify order number + email).
 * Mutations also get Idempotency-Key enforcement from the loader;
 * the webhook route declares the 'webhook' token so real Adyen
 * deliveries (no Idempotency-Key header) are exempt — HMAC signature
 * verification + ext_adyen_events dedupe guard it instead.
 */

use App\Extensions\Siro\AdyenPayments\AdyenController;

require_once __DIR__ . '/src/AdyenService.php';
require_once __DIR__ . '/src/AdyenController.php';

return [
    ['GET', 'admin/settings', [AdyenController::class, 'settings'], ['cap:adyen:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [AdyenController::class, 'update'], ['cap:adyen:manage', 'throttle:20,1']],
    ['GET', 'admin/sessions', [AdyenController::class, 'sessions'], ['cap:adyen:manage', 'throttle:60,1']],
    ['GET', 'public', [AdyenController::class, 'publicSettings'], ['throttle:120,1']],
    ['POST', 'public/eligibility', [AdyenController::class, 'eligibility'], ['public', 'throttle:60,1']],
    ['POST', 'public/sessions', [AdyenController::class, 'createSession'], ['public', 'throttle:20,1']],
    ['POST', 'public/status', [AdyenController::class, 'sessionStatus'], ['public', 'throttle:60,1']],
    ['POST', 'webhook', [AdyenController::class, 'webhook'], ['public', 'webhook', 'throttle:120,1']],
];
