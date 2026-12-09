<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\Shopify;

use App\Extensions\Siro\ShopifyConnector\SecretBox;
use App\Support\Arr;
use Siro\Core\HttpResponse;

/**
 * Real Shopify Admin GraphQL transport (custom-app access token).
 *
 * NOT live-verified: no Shopify merchant/dev store was available in
 * this environment. The request/response shapes follow Shopify's
 * public Admin GraphQL documentation and are covered by fake-transport
 * contract tests; a merchant must connect a real store and run the
 * connection test + a draft product push before relying on sync.
 *
 * The token is decrypted only for the request header and never logged
 * or included in error messages.
 */
final class HttpShopifyTransport implements ShopifyTransport
{
    /** @var \Closure(string, string, array<string, string>, ?string): HttpResponse|null */
    private readonly ?\Closure $http;

    /** @param \Closure(string, string, array<string, string>, ?string): HttpResponse|null $http test seam */
    public function __construct(?\Closure $http = null)
    {
        $this->http = $http;
        class_exists(\Siro\Core\Http::class);
    }

    public function graphql(array $account, string $query, array $variables = []): array
    {
        $domain = Arr::str($account, 'shop_domain');
        if (preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $domain) !== 1) {
            throw new ShopifyApiException('Invalid Shopify shop domain');
        }
        $token = SecretBox::decrypt(Arr::str($account, 'access_token_enc'));
        if ($token === '') {
            throw new ShopifyApiException('Shopify access token is missing or unreadable; reconnect the account', 401, false, true);
        }
        $version = Arr::str($account, 'api_version', '2025-10');
        if (preg_match('/^\d{4}-\d{2}$/', $version) !== 1) {
            $version = '2025-10';
        }
        $url = 'https://' . $domain . '/admin/api/' . $version . '/graphql.json';
        $body = json_encode(['query' => $query, 'variables' => $variables], JSON_UNESCAPED_SLASHES);
        $response = $this->send($url, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Shopify-Access-Token' => $token,
        ], is_string($body) ? $body : '{}');
        return self::decode($response);
    }

    /** @param array<string, string> $headers */
    private function send(string $url, array $headers, string $body): HttpResponse
    {
        if ($this->http !== null) {
            return ($this->http)('POST', $url, $headers, $body);
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new ShopifyApiException('Could not initialise Shopify HTTP client');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($responseBody)) {
            throw new ShopifyApiException('Shopify request failed: ' . ($error !== '' ? $error : 'network error'));
        }
        return new HttpResponse($status, $responseBody, '');
    }

    /** @return array<string, mixed> */
    public static function decode(HttpResponse $response): array
    {
        $status = $response->status();
        if ($status === 429) {
            throw new ShopifyApiException('Shopify rate limit (429)', 429, true, false, self::retryAfter($response));
        }
        if ($status === 401 || $status === 403) {
            throw new ShopifyApiException('Shopify rejected the access token (' . $status . '); reconnect the account', $status, false, true);
        }
        $decoded = json_decode($response->body(), true);
        if (!is_array($decoded)) {
            throw new ShopifyApiException('Shopify returned a non-JSON response (HTTP ' . $status . ')', $status);
        }
        $decoded = Arr::row($decoded);
        $errors = $decoded['errors'] ?? null;
        if (is_array($errors) && $errors !== []) {
            $first = Arr::row($errors[0] ?? null);
            $message = Arr::str($first, 'message', 'Shopify GraphQL error');
            $extensions = Arr::row($first['extensions'] ?? null);
            $code = Arr::str($extensions, 'code');
            if ($code === 'THROTTLED' || stripos($message, 'throttl') !== false) {
                throw new ShopifyApiException('Shopify GraphQL throttled: ' . $message, 429, true, false, 60);
            }
            if ($code === 'ACCESS_DENIED' || stripos($message, 'access denied') !== false) {
                throw new ShopifyApiException('Shopify access denied: ' . $message, 403, false, true);
            }
            throw new ShopifyApiException('Shopify GraphQL error: ' . $message, $status);
        }
        if ($status >= 400) {
            throw new ShopifyApiException('Shopify HTTP ' . $status, $status);
        }
        $data = Arr::row($decoded['data'] ?? null);
        // Surface userErrors from any mutation payload verbatim.
        foreach ($data as $payload) {
            if (!is_array($payload)) {
                continue;
            }
            $userErrors = Arr::row($payload)['userErrors'] ?? null;
            if (is_array($userErrors) && $userErrors !== []) {
                $messages = [];
                foreach ($userErrors as $userError) {
                    $messages[] = Arr::str(Arr::row($userError), 'message', 'validation error');
                }
                throw new ShopifyApiException('Shopify validation: ' . implode('; ', $messages), 422);
            }
        }
        return $data;
    }

    private static function retryAfter(HttpResponse $response): int
    {
        $header = $response->header('Retry-After');
        if (is_numeric($header)) {
            return max(1, min(3600, (int) $header));
        }
        return 60;
    }
}
