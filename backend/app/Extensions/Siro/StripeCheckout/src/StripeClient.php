<?php

declare(strict_types=1);

namespace App\Extensions\Siro\StripeCheckout;

use Siro\Core\Env;
use Siro\Core\Http;

/** Minimal Stripe REST client for the hosted Checkout flow. */
final class StripeClient
{
    public function __construct(private readonly ?\Closure $request = null)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function post(string $path, array $data): array
    {
        return $this->call('POST', $path, $data);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, $query);
    }

    public function configured(): bool
    {
        return $this->secret() !== '';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $data): array
    {
        $secret = $this->secret();
        if ($secret === '') {
            throw new \RuntimeException('Stripe is not configured');
        }
        $base = rtrim((string) Env::get('STRIPE_API_BASE_URL', 'https://api.stripe.com'), '/');
        $url = $base . $path;
        if ($method === 'GET' && $data !== []) {
            $url .= '?' . http_build_query($data);
        }
        Http::timeout(max(1, (int) Env::get('PAYMENT_HTTP_TIMEOUT', '15')));
        $headers = [
            'Authorization' => 'Bearer ' . $secret,
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Idempotency-Key' => 'stripe-checkout-' . hash('sha256', $method . $path . json_encode($data, JSON_THROW_ON_ERROR)),
        ];
        try {
            $response = $this->request === null
                ? ($method === 'GET' ? Http::get($url, [], $headers) : Http::post($url, $data, $headers))
                : ($this->request)($method, $url, $data, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('Stripe request failed');
        }
        if (!$response instanceof \Siro\Core\HttpResponse || $response->status() >= 400) {
            $message = 'Stripe request failed';
            if ($response instanceof \Siro\Core\HttpResponse) {
                $error = json_decode((string) $response->body(), true);
                if (is_array($error) && is_array($error['error'] ?? null) && is_string($error['error']['message'] ?? null)) {
                    $message .= ': ' . $error['error']['message'];
                }
            }
            throw new \RuntimeException($message);
        }
        $decoded = json_decode((string) $response->body(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stripe returned an invalid response');
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) $result[$key] = $value;
        }

        return $result;
    }

    private function secret(): string
    {
        return trim((string) Env::get('STRIPE_SECRET_KEY', (string) Env::get('PAYMENT_STRIPE_SECRET_KEY', '')));
    }
}
