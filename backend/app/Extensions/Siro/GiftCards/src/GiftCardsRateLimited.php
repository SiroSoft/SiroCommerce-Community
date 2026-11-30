<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GiftCards;

/**
 * Rate-limit signal for the gift-card velocity rules (§3.1.6). Mapped
 * to a generic 429 by the controller — the message never names the
 * rule, so card testers cannot learn which limit they hit.
 */
final class GiftCardsRateLimited extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Too many requests. Please try again later.');
    }
}
