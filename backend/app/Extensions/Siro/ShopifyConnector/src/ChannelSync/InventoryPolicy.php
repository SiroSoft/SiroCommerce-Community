<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\ChannelSync;

/**
 * Oversell-protection policy shared by all channel adapters.
 *
 * Siro is the source of truth for stock. The quantity advertised to a
 * channel is sellable = on_hand - reserved - channel buffer, floored
 * at zero. The buffer absorbs webhook/polling lag so two channels
 * racing for the last unit cannot both promise it; order import then
 * reserves atomically against the same on_hand/reserved counters.
 */
final class InventoryPolicy
{
    public static function sellable(int $onHand, int $reserved, int $buffer): int
    {
        return max(0, $onHand - max(0, $reserved) - max(0, $buffer));
    }
}
