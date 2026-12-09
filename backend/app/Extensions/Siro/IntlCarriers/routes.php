<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/intl-carriers/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is guest-safe (enabled
 * carriers only, no credentials) and throttled. Mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * its cap:/public marker on the same line (QIT route-auth check).
 */

use App\Extensions\Siro\IntlCarriers\IntlCarriersController;

require_once __DIR__ . '/src/CarrierTransport.php';
require_once __DIR__ . '/src/FakeCarrierTransport.php';
require_once __DIR__ . '/src/IntlCarriersService.php';
require_once __DIR__ . '/src/IntlCarriersController.php';

return [
    ['GET', 'public', [IntlCarriersController::class, 'publicSettings'], ['throttle:120,1', 'public']],
    ['POST', 'public/quote', [IntlCarriersController::class, 'publicQuote'], ['throttle:30,1', 'public']],
    ['GET', 'admin/settings', [IntlCarriersController::class, 'settings'], ['cap:intl-carriers:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [IntlCarriersController::class, 'updateSettings'], ['cap:intl-carriers:manage', 'throttle:20,1']],
    ['POST', 'admin/test-quote', [IntlCarriersController::class, 'testQuote'], ['cap:intl-carriers:manage', 'throttle:30,1']],
    ['POST', 'admin/track', [IntlCarriersController::class, 'track'], ['cap:intl-carriers:manage', 'throttle:60,1']],
    ['POST', 'admin/label', [IntlCarriersController::class, 'purchaseLabel'], ['cap:intl-carriers:manage', 'throttle:20,1']],
    ['POST', 'admin/label/cancel', [IntlCarriersController::class, 'cancelLabel'], ['cap:intl-carriers:manage', 'throttle:20,1']],
    ['GET', 'admin/shipments', [IntlCarriersController::class, 'shipments'], ['cap:intl-carriers:manage', 'throttle:60,1']],
];
