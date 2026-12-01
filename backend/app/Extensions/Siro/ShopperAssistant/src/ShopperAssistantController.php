<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopperAssistant;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * Guest-capable, throttled storefront assistant endpoint. It attaches the
 * signed-in user when present, but the service only adds order facts after
 * ownership or a guest order token is verified.
 */
final class ShopperAssistantController extends Controller
{
    public function __construct(
        private readonly ShopperAssistantService $service = new ShopperAssistantService(),
        private readonly PublicAssistantGuard $guard = new PublicAssistantGuard(),
    ) {
    }

    public function ask(Request $request): Response
    {
        // L9: the public guard runs BEFORE validation or scope parsing, so a
        // closed endpoint answers 503 even for an invalid body (which would
        // otherwise fail validation with 422 first). The service still guards
        // again before any lookup; this early check only moves the decision
        // ahead of work that must not run while the surface is closed.
        try {
            $this->guard->assertAvailable();
        } catch (AssistantUnavailableException $exception) {
            return $this->error($exception->getMessage(), 503);
        }
        $data = $request->validate([
            'question' => 'required|string|min:3|max:1000',
            'product_id' => 'nullable|string|max:64',
            'product_slug' => 'nullable|string|max:160',
            'order_id' => 'nullable|string|max:64',
            'order_token' => 'nullable|string|max:256',
        ]);
        if (!isset($data['order_token']) || !is_string($data['order_token']) || $data['order_token'] === '') {
            $headerToken = $request->header('x-order-token', '');
            if (is_string($headerToken) && $headerToken !== '') {
                $data['order_token'] = $headerToken;
            }
        }
        try {
            $scope = CommerceScope::fromRequest($request);
            $user = $request->user();
            $result = $this->service->ask($scope, $data, is_array($user) ? $user : null);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        } catch (AssistantUnavailableException $exception) {
            return $this->error($exception->getMessage(), 503);
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }

        return $this->success($result, 'Shopper assistant response');
    }
}
