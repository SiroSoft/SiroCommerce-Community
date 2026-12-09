<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/square-payments/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* and webhook are
 * unauthenticated and throttled (the webhook is signature-verified in the
 * service, guest payments verify order number + email). Mutations also
 * get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\SquarePayments\SquarePaymentsController;

require_once __DIR__ . '/src/SquarePaymentsService.php';
require_once __DIR__ . '/src/SquarePaymentsController.php';

return [
    ['GET', 'admin/settings', [SquarePaymentsController::class, 'settings'], ['cap:square-payments:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [SquarePaymentsController::class, 'update'], ['cap:square-payments:manage', 'throttle:20,1']],
    ['GET', 'admin/payments', [SquarePaymentsController::class, 'payments'], ['cap:square-payments:manage', 'throttle:60,1']],
    ['POST', 'admin/payments/{id}/capture', [SquarePaymentsController::class, 'capture'], ['cap:square-payments:manage', 'throttle:20,1']],
    ['POST', 'admin/payments/{id}/refund', [SquarePaymentsController::class, 'refund'], ['cap:square-payments:manage', 'throttle:20,1']],
    ['POST', 'admin/payments/{id}/void', [SquarePaymentsController::class, 'void'], ['cap:square-payments:manage', 'throttle:20,1']],
    ['GET', 'public', [SquarePaymentsController::class, 'publicSettings'], ['throttle:120,1']],
    ['POST', 'public/eligibility', [SquarePaymentsController::class, 'eligibility'], ['public', 'throttle:60,1']],
    ['POST', 'public/payments', [SquarePaymentsController::class, 'createPayment'], ['public', 'throttle:20,1']],
    ['POST', 'webhook', [SquarePaymentsController::class, 'webhook'], ['public', 'webhook', 'throttle:120,1']],
];
