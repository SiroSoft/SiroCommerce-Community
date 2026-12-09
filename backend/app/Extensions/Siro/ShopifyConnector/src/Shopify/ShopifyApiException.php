<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\Shopify;

/**
 * Remote Shopify failure, classified for the sync engine:
 *  - throttled (HTTP 429 / GraphQL THROTTLED): retry after a delay,
 *    does not burn a job attempt, opens only this account's circuit.
 *  - authFailure (401/403): token expired/revoked — pause the account
 *    until the merchant reconnects.
 *  - userErrors: GraphQL validation errors, message verbatim.
 */
final class ShopifyApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly bool $throttled = false,
        public readonly bool $authFailure = false,
        public readonly int $retryAfterSeconds = 60,
    ) {
        parent::__construct($message);
    }
}
