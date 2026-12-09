<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/google-merchant-feed/.
 * admin/* requires the manifest permission. feed is public and
 * throttled: the channel fetcher cannot send auth headers, and the
 * document only republishes storefront data for scopes the merchant
 * explicitly enabled. Scope travels in query params
 * (store_id/channel_id/locale/currency/country).
 */

use App\Extensions\Siro\GoogleMerchantFeed\GoogleMerchantFeedController;

require_once __DIR__ . '/src/GoogleMerchantFeedService.php';
require_once __DIR__ . '/src/GoogleMerchantFeedController.php';

return [
    ['GET', 'admin/settings', [GoogleMerchantFeedController::class, 'settings'], ['cap:google-merchant-feed:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [GoogleMerchantFeedController::class, 'update'], ['cap:google-merchant-feed:manage', 'throttle:20,1']],
    ['GET', 'admin/diagnostics', [GoogleMerchantFeedController::class, 'diagnostics'], ['cap:google-merchant-feed:manage', 'throttle:30,1']],
    ['GET', 'admin/mappings', [GoogleMerchantFeedController::class, 'mappings'], ['cap:google-merchant-feed:manage', 'throttle:60,1']],
    ['PUT', 'admin/mappings', [GoogleMerchantFeedController::class, 'updateMappings'], ['cap:google-merchant-feed:manage', 'throttle:20,1']],
    ['GET', 'feed', [GoogleMerchantFeedController::class, 'feed'], ['throttle:60,1']],
    ['GET', 'feed.xml', [GoogleMerchantFeedController::class, 'feed'], ['throttle:60,1']],
];
