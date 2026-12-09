<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/razorpay-payments/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* and webhook are
 * unauthenticated and throttled (webhooks and checkout verification are
 * HMAC-signature-verified in the service, order creation verifies order
 * number + email). Mutations also get Idempotency-Key enforcement from
 * the loader.
 */

use App\Extensions\Siro\RazorpayPayments\RazorpayController;

require_once __DIR__ . '/src/RazorpayService.php';
require_once __DIR__ . '/src/RazorpayController.php';

return [
    ['GET', 'admin/settings', [RazorpayController::class, 'settings'], ['cap:razorpay:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [RazorpayController::class, 'update'], ['cap:razorpay:manage', 'throttle:20,1']],
    ['GET', 'admin/orders', [RazorpayController::class, 'orders'], ['cap:razorpay:manage', 'throttle:60,1']],
    ['GET', 'public', [RazorpayController::class, 'publicSettings'], ['throttle:120,1']],
    ['POST', 'public/eligibility', [RazorpayController::class, 'eligibility'], ['public', 'throttle:60,1']],
    ['POST', 'public/orders', [RazorpayController::class, 'createOrder'], ['public', 'throttle:20,1']],
    ['POST', 'public/verify', [RazorpayController::class, 'verify'], ['public', 'throttle:60,1']],
    ['POST', 'webhook', [RazorpayController::class, 'webhook'], ['public', 'webhook', 'throttle:120,1']],
];
