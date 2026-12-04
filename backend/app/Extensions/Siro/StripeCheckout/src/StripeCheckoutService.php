<?php

declare(strict_types=1);

namespace App\Extensions\Siro\StripeCheckout;

use App\Modules\Order\Application\OrderManager;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Repositories\OrderRepository;
use App\Support\Arr;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Event;

/** Hosted Stripe Checkout session creation and success confirmation. */
final class StripeCheckoutService
{
    public function __construct(private readonly ?StripeClient $stripe = null)
    {
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function authorize(PaymentOperation $operation, array $context): array
    {
        $stripe = $this->client();
        if (!$stripe->configured()) {
            throw new \RuntimeException('Stripe Checkout is not configured');
        }
        $orderId = Arr::str($context, 'order_id');
        if ($orderId === '') {
            throw new \RuntimeException('Stripe Checkout requires an order');
        }
        $base = rtrim((string) Env::get('STOREFRONT_PUBLIC_URL', 'https://ecommerce.sirophp.com'), '/');
        $session = $stripe->post('/v1/checkout/sessions', [
            'mode' => 'payment',
            'managed_payments[enabled]' => 'false',
            'success_url' => $base . '/checkout/stripe/success?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $base . '/cart?checkout=cancelled',
            'client_reference_id' => $orderId,
            'metadata[order_id]' => $orderId,
            'metadata[payment_id]' => $operation->paymentId,
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => strtolower($operation->amount->currency),
            'line_items[0][price_data][unit_amount]' => $operation->amount->amountMinor,
            'line_items[0][price_data][product_data][name]' => 'Order ' . $orderId,
        ]);
        $sessionId = $session['id'] ?? null;
        $url = $session['url'] ?? null;
        if (!is_string($sessionId) || $sessionId === '' || !is_string($url) || $url === '') {
            throw new \RuntimeException('Stripe Checkout did not return a redirect');
        }

        return [
            'state' => 'requires_action',
            'provider' => 'stripe_checkout',
            'provider_ref' => $sessionId,
            'redirect_url' => $url,
            'amount_minor' => $operation->amount->amountMinor,
            'currency' => $operation->amount->currency,
        ];
    }

    /** @return array<string, mixed> */
    public function confirm(string $sessionId): array
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '' || strlen($sessionId) > 255) {
            throw new \InvalidArgumentException('Stripe session is required');
        }
        $session = $this->client()->get('/v1/checkout/sessions/' . rawurlencode($sessionId));
        if (($session['payment_status'] ?? null) !== 'paid') {
            throw new \RuntimeException('Stripe payment is not complete');
        }
        $orderId = Arr::str(Arr::row($session['metadata'] ?? null), 'order_id');
        $paymentId = Arr::str(Arr::row($session['metadata'] ?? null), 'payment_id');
        if ($orderId === '' || $paymentId === '') {
            throw new \RuntimeException('Stripe session is missing order metadata');
        }
        $paymentRow = Database::table('payments')->where('id', $paymentId)->first();
        if (!is_array($paymentRow)) {
            throw new \RuntimeException('Payment was not found');
        }
        $payment = [];
        foreach ($paymentRow as $key => $value) {
            $payment[$key] = $value;
        }
        $amount = Arr::int($payment, 'amount_minor');
        $currency = strtoupper(Arr::str($payment, 'currency', 'USD'));
        if (Arr::int($session, 'amount_total') !== $amount || strtoupper(Arr::str($session, 'currency', '')) !== $currency) {
            throw new \RuntimeException('Stripe amount or currency did not match the order');
        }
        if (Arr::str($payment, 'state') === 'captured') {
            Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $paymentId]);
            return $this->confirmedPayload($orderId, $paymentId, $sessionId);
        }
        Database::table('payments')->where('id', $paymentId)->update([
            'state' => 'captured',
            'captured_amount_minor' => $amount,
            'provider_ref' => $sessionId,
        ]);
        try {
            $manager = Container::getInstance()->make(OrderManager::class);
            if ($manager instanceof OrderManager) $manager->transition($orderId, 'paid', 'stripe_checkout', 'Stripe Checkout confirmed');
        } catch (\Throwable) {
            // Payment is captured even if the state was already advanced.
        }
        Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $paymentId]);

        return $this->confirmedPayload($orderId, $paymentId, $sessionId);
    }

    /** @return array<string, mixed> */
    private function confirmedPayload(string $orderId, string $paymentId, string $sessionId): array
    {
        $order = Database::table('orders')->where('id', $orderId)->first();
        $row = is_array($order) ? $order : [];
        $guestAccess = (new OrderRepository())->mintGuestAccessToken($orderId, $sessionId);

        return [
            'order_id' => $orderId,
            'order_number' => Arr::str($row, 'number'),
            'payment_id' => $paymentId,
            'state' => 'captured',
            'guest_access_token' => is_array($guestAccess) ? Arr::str($guestAccess, 'token') : null,
        ];
    }

    private function client(): StripeClient
    {
        return $this->stripe ?? new StripeClient();
    }
}
