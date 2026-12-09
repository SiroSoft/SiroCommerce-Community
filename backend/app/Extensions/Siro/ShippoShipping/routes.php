<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/shippo-shipping/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is guest-safe (rates
 * only, no credentials) and throttled; webhook/* carries its scope in the
 * path and is shared-secret verified in the service. Mutations also get
 * Idempotency-Key enforcement from the loader. Every mutating row carries
 * its cap:/public marker on the same line (QIT route-auth check).
 */

use App\Extensions\Siro\ShippoShipping\ShippoController;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/ShippoTransport.php';
require_once __DIR__ . '/src/FakeShippoTransport.php';
require_once __DIR__ . '/src/HttpShippoTransport.php';
require_once __DIR__ . '/src/ShippoService.php';
require_once __DIR__ . '/src/ShippoController.php';

return [
    ['GET', 'public', [ShippoController::class, 'publicSettings'], ['throttle:120,1', 'public']],
    ['POST', 'public/quote', [ShippoController::class, 'publicQuote'], ['throttle:30,1', 'public']],
    ['POST', 'webhook/{store_id}/{channel_id}', [ShippoController::class, 'webhook'], ['throttle:120,1', 'public', 'webhook']],
    ['GET', 'admin/settings', [ShippoController::class, 'settings'], ['cap:shippo:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [ShippoController::class, 'updateSettings'], ['cap:shippo:manage', 'throttle:20,1']],
    ['POST', 'admin/test-quote', [ShippoController::class, 'testQuote'], ['cap:shippo:manage', 'throttle:30,1']],
    ['POST', 'admin/label', [ShippoController::class, 'purchaseLabel'], ['cap:shippo:manage', 'throttle:20,1']],
    ['POST', 'admin/label/refund', [ShippoController::class, 'refundLabel'], ['cap:shippo:manage', 'throttle:20,1']],
    ['POST', 'admin/label/cancel', [ShippoController::class, 'refundLabel'], ['cap:shippo:manage', 'throttle:20,1']],
    ['POST', 'admin/track', [ShippoController::class, 'track'], ['cap:shippo:manage', 'throttle:60,1']],
    ['GET', 'admin/shipments', [ShippoController::class, 'shipments'], ['cap:shippo:manage', 'throttle:60,1']],
];
