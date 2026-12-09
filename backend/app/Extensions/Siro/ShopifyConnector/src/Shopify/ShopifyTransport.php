<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\Shopify;

/**
 * One GraphQL call against a merchant's Shopify Admin API.
 *
 * Implementations: HttpShopifyTransport (real custom-app token) and
 * FakeShopifyTransport (deterministic sandbox, no network). Returns the
 * decoded `data` object; throws ShopifyApiException on HTTP errors,
 * GraphQL errors and userErrors.
 */
interface ShopifyTransport
{
    /**
     * @param array<string, mixed> $account channel account row (shop_domain, api_version, ...)
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    public function graphql(array $account, string $query, array $variables = []): array;
}
