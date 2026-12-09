<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/bnpl/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* and webhook/* are
 * unauthenticated and throttled (webhooks are signature-verified in the
 * service, sessions verify order number + email). Mutations also get
 * Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\Bnpl\BnplController;

require_once __DIR__ . '/src/BnplService.php';
require_once __DIR__ . '/src/BnplController.php';

return [
    ['GET', 'admin/settings', [BnplController::class, 'settings'], ['cap:bnpl:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [BnplController::class, 'update'], ['cap:bnpl:manage', 'throttle:20,1']],
    ['GET', 'admin/sessions', [BnplController::class, 'sessions'], ['cap:bnpl:manage', 'throttle:60,1']],
    ['GET', 'public', [BnplController::class, 'publicSettings'], ['throttle:120,1']],
    ['POST', 'public/eligibility', [BnplController::class, 'eligibility'], ['public', 'throttle:60,1']],
    ['POST', 'public/sessions', [BnplController::class, 'createSession'], ['public', 'throttle:20,1']],
    ['POST', 'webhook/{provider}', [BnplController::class, 'webhook'], ['public', 'webhook', 'throttle:120,1']],
];
