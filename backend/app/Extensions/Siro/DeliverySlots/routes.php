<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/delivery-slots/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is the storefront
 * contract (availability read + cart-bound slot hold). Mutations also
 * get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\DeliverySlots\DeliverySlotsController;

require_once __DIR__ . '/src/DeliverySlotsService.php';
require_once __DIR__ . '/src/DeliverySlotsController.php';

return [
    ['GET', 'admin/settings', [DeliverySlotsController::class, 'settings'], ['cap:delivery-slots:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [DeliverySlotsController::class, 'update'], ['cap:delivery-slots:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [DeliverySlotsController::class, 'status'], ['cap:delivery-slots:manage', 'throttle:60,1']],
    ['GET', 'admin/windows', [DeliverySlotsController::class, 'windows'], ['cap:delivery-slots:manage', 'throttle:60,1']],
    ['PUT', 'admin/windows', [DeliverySlotsController::class, 'saveWindow'], ['cap:delivery-slots:manage', 'throttle:20,1']],
    ['POST', 'admin/windows/delete', [DeliverySlotsController::class, 'deleteWindow'], ['cap:delivery-slots:manage', 'throttle:20,1']],
    ['GET', 'admin/blackouts', [DeliverySlotsController::class, 'blackouts'], ['cap:delivery-slots:manage', 'throttle:60,1']],
    ['PUT', 'admin/blackouts', [DeliverySlotsController::class, 'saveBlackout'], ['cap:delivery-slots:manage', 'throttle:20,1']],
    ['POST', 'admin/blackouts/delete', [DeliverySlotsController::class, 'deleteBlackout'], ['cap:delivery-slots:manage', 'throttle:20,1']],
    ['GET', 'admin/bookings', [DeliverySlotsController::class, 'bookings'], ['cap:delivery-slots:manage', 'throttle:60,1']],
    ['GET', 'public/availability', [DeliverySlotsController::class, 'availability'], ['public', 'throttle:120,1']],
    ['POST', 'public/select', [DeliverySlotsController::class, 'select'], ['public', 'throttle:60,1']],
    ['POST', 'public/release', [DeliverySlotsController::class, 'release'], ['public', 'throttle:60,1']],
    ['GET', 'public/selection', [DeliverySlotsController::class, 'selection'], ['public', 'throttle:120,1']],
];
