<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/email-marketing-sync/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; subscribe is the public
 * storefront opt-in contract (consent-gated in the service), the
 * unsubscribe webhook is shared-secret authenticated. Mutations also
 * get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\EmailMarketingSync\EmailMarketingSyncController;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/EmailMarketingSyncService.php';
require_once __DIR__ . '/src/EmailMarketingSyncController.php';

return [
    ['GET', 'admin/settings', [EmailMarketingSyncController::class, 'settings'], ['cap:email-marketing-sync:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [EmailMarketingSyncController::class, 'update'], ['cap:email-marketing-sync:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [EmailMarketingSyncController::class, 'status'], ['cap:email-marketing-sync:manage', 'throttle:60,1']],
    ['POST', 'admin/sync-subscribers', [EmailMarketingSyncController::class, 'syncSubscribers'], ['cap:email-marketing-sync:manage', 'throttle:10,1']],
    ['POST', 'admin/events', [EmailMarketingSyncController::class, 'trackEvent'], ['cap:email-marketing-sync:manage', 'throttle:120,1']],
    ['POST', 'admin/unsubscribe', [EmailMarketingSyncController::class, 'unsubscribe'], ['cap:email-marketing-sync:manage', 'throttle:60,1']],
    ['POST', 'subscribe', [EmailMarketingSyncController::class, 'subscribe'], ['public', 'throttle:30,1']],
    ['POST', 'webhook/unsubscribe', [EmailMarketingSyncController::class, 'unsubscribeWebhook'], ['public', 'webhook', 'throttle:60,1']],
];
