<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/market-pricing/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is the storefront
 * read contract (enabled markets + resolved prices, no writes).
 * Mutations also get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\MarketPricing\MarketPricingController;

require_once __DIR__ . '/src/MarketPricingService.php';
require_once __DIR__ . '/src/MarketPricingController.php';

return [
    ['GET', 'admin/settings', [MarketPricingController::class, 'settings'], ['cap:market-pricing:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [MarketPricingController::class, 'update'], ['cap:market-pricing:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [MarketPricingController::class, 'status'], ['cap:market-pricing:manage', 'throttle:60,1']],
    ['GET', 'admin/markets', [MarketPricingController::class, 'markets'], ['cap:market-pricing:manage', 'throttle:60,1']],
    ['PUT', 'admin/markets', [MarketPricingController::class, 'saveMarket'], ['cap:market-pricing:manage', 'throttle:20,1']],
    ['POST', 'admin/markets/delete', [MarketPricingController::class, 'deleteMarket'], ['cap:market-pricing:manage', 'throttle:20,1']],
    ['GET', 'admin/prices', [MarketPricingController::class, 'prices'], ['cap:market-pricing:manage', 'throttle:60,1']],
    ['PUT', 'admin/prices', [MarketPricingController::class, 'savePrice'], ['cap:market-pricing:manage', 'throttle:60,1']],
    ['POST', 'admin/prices/delete', [MarketPricingController::class, 'deletePrice'], ['cap:market-pricing:manage', 'throttle:20,1']],
    ['GET', 'public/markets', [MarketPricingController::class, 'publicMarkets'], ['public', 'throttle:120,1']],
    ['POST', 'public/prices', [MarketPricingController::class, 'publicPrices'], ['public', 'throttle:120,1']],
];
