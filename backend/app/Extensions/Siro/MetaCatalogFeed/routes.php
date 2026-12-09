<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/meta-catalog-feed/.
 * admin/* requires the manifest permission. feed is public and
 * throttled: the channel fetcher cannot send auth headers, and the
 * document only republishes storefront data for scopes the merchant
 * explicitly enabled. Scope travels in query params
 * (store_id/channel_id/locale/currency/country).
 */

use App\Extensions\Siro\MetaCatalogFeed\MetaCatalogFeedController;

require_once __DIR__ . '/src/MetaCatalogFeedService.php';
require_once __DIR__ . '/src/MetaCatalogFeedController.php';

return [
    ['GET', 'admin/settings', [MetaCatalogFeedController::class, 'settings'], ['cap:meta-catalog-feed:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [MetaCatalogFeedController::class, 'update'], ['cap:meta-catalog-feed:manage', 'throttle:20,1']],
    ['GET', 'admin/diagnostics', [MetaCatalogFeedController::class, 'diagnostics'], ['cap:meta-catalog-feed:manage', 'throttle:30,1']],
    ['GET', 'admin/mappings', [MetaCatalogFeedController::class, 'mappings'], ['cap:meta-catalog-feed:manage', 'throttle:60,1']],
    ['PUT', 'admin/mappings', [MetaCatalogFeedController::class, 'updateMappings'], ['cap:meta-catalog-feed:manage', 'throttle:20,1']],
    ['GET', 'feed', [MetaCatalogFeedController::class, 'feed'], ['throttle:60,1']],
    ['GET', 'feed.xml', [MetaCatalogFeedController::class, 'feed'], ['throttle:60,1']],
];
