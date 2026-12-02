<?php

declare(strict_types=1);

namespace App\Extensions\Siro\StripeCheckout;

use App\Support\Arr;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/** Public success-callback endpoint for hosted Stripe Checkout. */
final class StripeCheckoutController extends Controller
{
    public function __construct(private readonly StripeCheckoutService $service = new StripeCheckoutService())
    {
    }

    public function confirm(Request $request): Response
    {
        $data = $request->validate(['session_id' => 'required|string|max:255']);
        try {
            return $this->success($this->service->confirm(Arr::requiredStr($data, 'session_id')), 'Stripe payment confirmed');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }
}
