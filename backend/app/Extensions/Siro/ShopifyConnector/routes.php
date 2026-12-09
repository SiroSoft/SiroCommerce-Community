<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/shopify-connector/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission. The webhook route is
 * public + 'webhook' (Shopify cannot send auth or Idempotency-Key
 * headers; the handler verifies the HMAC signature and dedupes on
 * X-Shopify-Webhook-Id instead). Admin mutations get Idempotency-Key
 * enforcement from the loader.
 */

use App\Extensions\Siro\ShopifyConnector\ShopifyConnectorController;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/ChannelSync/ChannelStore.php';
require_once __DIR__ . '/src/ChannelSync/InventoryPolicy.php';
require_once __DIR__ . '/src/ChannelSync/Money.php';
require_once __DIR__ . '/src/Shopify/ShopifyApiException.php';
require_once __DIR__ . '/src/Shopify/ShopifyTransport.php';
require_once __DIR__ . '/src/Shopify/FakeShopifyTransport.php';
require_once __DIR__ . '/src/Shopify/HttpShopifyTransport.php';
require_once __DIR__ . '/src/ShopifyConnectorService.php';
require_once __DIR__ . '/src/ShopifyConnectorController.php';

return [
    ['GET', 'admin/accounts', [ShopifyConnectorController::class, 'accounts'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['POST', 'admin/accounts', [ShopifyConnectorController::class, 'createAccount'], ['cap:shopify-connector:manage', 'throttle:20,1']],
    ['PUT', 'admin/accounts/{id}', [ShopifyConnectorController::class, 'updateAccount'], ['cap:shopify-connector:manage', 'throttle:20,1']],
    ['DELETE', 'admin/accounts/{id}', [ShopifyConnectorController::class, 'deleteAccount'], ['cap:shopify-connector:manage', 'throttle:20,1']],
    ['POST', 'admin/accounts/{id}/test-connection', [ShopifyConnectorController::class, 'testConnection'], ['cap:shopify-connector:manage', 'throttle:10,1']],
    ['POST', 'admin/accounts/{id}/register-webhooks', [ShopifyConnectorController::class, 'registerWebhooks'], ['cap:shopify-connector:manage', 'throttle:10,1']],
    ['GET', 'admin/accounts/{id}/health', [ShopifyConnectorController::class, 'health'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['GET', 'admin/accounts/{id}/log', [ShopifyConnectorController::class, 'syncLog'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['GET', 'admin/accounts/{id}/jobs', [ShopifyConnectorController::class, 'jobs'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['POST', 'admin/accounts/{id}/jobs/retry', [ShopifyConnectorController::class, 'retryJob'], ['cap:shopify-connector:manage', 'throttle:30,1']],
    ['GET', 'admin/accounts/{id}/mappings', [ShopifyConnectorController::class, 'mappings'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['GET', 'admin/accounts/{id}/category-mappings', [ShopifyConnectorController::class, 'categoryMappings'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['PUT', 'admin/accounts/{id}/category-mappings', [ShopifyConnectorController::class, 'saveCategoryMapping'], ['cap:shopify-connector:manage', 'throttle:30,1']],
    ['GET', 'admin/accounts/{id}/order-imports', [ShopifyConnectorController::class, 'orderImports'], ['cap:shopify-connector:manage', 'throttle:60,1']],
    ['POST', 'admin/accounts/{id}/sync', [ShopifyConnectorController::class, 'enqueueSync'], ['cap:shopify-connector:manage', 'throttle:30,1']],
    ['POST', 'admin/process-queue', [ShopifyConnectorController::class, 'processQueue'], ['cap:shopify-connector:manage', 'throttle:20,1']],
    ['POST', 'admin/accounts/{id}/simulate-order', [ShopifyConnectorController::class, 'simulateOrder'], ['cap:shopify-connector:manage', 'throttle:20,1']],
    ['POST', 'admin/accounts/{id}/fulfillment', [ShopifyConnectorController::class, 'pushFulfillment'], ['cap:shopify-connector:manage', 'throttle:30,1']],
    ['POST', 'webhook', [ShopifyConnectorController::class, 'webhook'], ['public', 'webhook', 'throttle:300,1']],
];
