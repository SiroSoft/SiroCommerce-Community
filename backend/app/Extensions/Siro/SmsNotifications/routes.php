<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/sms-notifications/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission. Storefront consent is
 * optional-auth (guests link by cart, members by account); opt-out and
 * the status webhook are public but throttled — the webhook also
 * requires an HMAC signature / shared secret in the service. Mutations
 * get Idempotency-Key enforcement from the loader.
 */

use App\Extensions\Siro\SmsNotifications\SmsNotificationsController;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/SmsTemplates.php';
require_once __DIR__ . '/src/SmsNotificationsService.php';
require_once __DIR__ . '/src/SmsNotificationsController.php';

return [
    ['GET', 'admin/settings', [SmsNotificationsController::class, 'settings'], ['cap:sms-notifications:manage', 'throttle:60,1']],
    ['PUT', 'admin/settings', [SmsNotificationsController::class, 'update'], ['cap:sms-notifications:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [SmsNotificationsController::class, 'status'], ['cap:sms-notifications:manage', 'throttle:60,1']],
    ['GET', 'admin/messages', [SmsNotificationsController::class, 'messages'], ['cap:sms-notifications:manage', 'throttle:60,1']],
    ['GET', 'admin/consents', [SmsNotificationsController::class, 'consents'], ['cap:sms-notifications:manage', 'throttle:60,1']],
    ['POST', 'admin/test-send', [SmsNotificationsController::class, 'testSend'], ['cap:sms-notifications:manage', 'throttle:10,1']],
    ['POST', 'admin/messages/{id}/retry', [SmsNotificationsController::class, 'retry'], ['cap:sms-notifications:manage', 'throttle:30,1']],
    ['POST', 'admin/process-retries', [SmsNotificationsController::class, 'processRetries'], ['cap:sms-notifications:manage', 'throttle:10,1']],
    ['POST', 'admin/opt-out', [SmsNotificationsController::class, 'adminOptOut'], ['cap:sms-notifications:manage', 'throttle:30,1']],
    ['GET', 'public/config', [SmsNotificationsController::class, 'publicConfig'], ['public', 'throttle:60,1']],
    ['POST', 'consent', [SmsNotificationsController::class, 'consent'], ['optional-auth', 'throttle:20,1']],
    ['POST', 'opt-out', [SmsNotificationsController::class, 'optOut'], ['public', 'throttle:20,1']],
    ['GET', 'my-consent', [SmsNotificationsController::class, 'myConsent'], ['auth', 'throttle:60,1']],
    ['POST', 'otp/send', [SmsNotificationsController::class, 'otpSend'], ['public', 'throttle:10,1']],
    ['POST', 'otp/verify', [SmsNotificationsController::class, 'otpVerify'], ['public', 'throttle:20,1']],
    ['POST', 'webhook/status', [SmsNotificationsController::class, 'webhook'], ['public', 'webhook', 'throttle:120,1']],
];
