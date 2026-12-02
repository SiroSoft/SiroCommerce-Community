<?php

declare(strict_types=1);

use App\Extensions\Siro\StripeCheckout\StripeCheckoutController;

require_once __DIR__ . '/src/StripeClient.php';
require_once __DIR__ . '/src/StripeCheckoutService.php';
require_once __DIR__ . '/src/StripeCheckoutController.php';

return [
    ['POST', 'confirm', [StripeCheckoutController::class, 'confirm'], ['public', 'throttle:10,1']],
];
