<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Modules\Auth\Application\AuthService;
use App\Modules\Customer\Application\CustomerService;
use App\Modules\Platform\Infrastructure\CustomerStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/** F4 customer self-service cancel: POST /api/account/orders/{id}/cancel. */
final class OrderCancelApiTest extends TestCase
{
    public function testCustomerCancelsOwnPendingOrder(): void
    {
        $headers = $this->shopperHeaders('cancel-own@example.test');
        $customerId = $this->customerIdFor('cancel-own@example.test');
        $this->seedOrder('cancel-1', 'CANCEL-1', 'pending', $customerId);
        $response = $this->dispatch('POST', '/api/account/orders/cancel-1/cancel', $headers, []);
        self::assertSame(200, $response['status']);
        self::assertSame('cancelled', $response['json']['data']['state'] ?? null);
        $order = (new OrderRepository())->find('cancel-1');
        self::assertSame('cancelled', $order['state'] ?? null);
        // Second cancel is an illegal transition, not a silent no-op.
        self::assertSame(422, $this->dispatch('POST', '/api/account/orders/cancel-1/cancel', $headers, [])['status']);
    }

    public function testPaidOrderCannotBeCancelled(): void
    {
        $headers = $this->shopperHeaders('cancel-paid@example.test');
        $customerId = $this->customerIdFor('cancel-paid@example.test');
        $this->seedOrder('cancel-paid', 'CANCEL-P', 'paid', $customerId);
        self::assertSame(422, $this->dispatch('POST', '/api/account/orders/cancel-paid/cancel', $headers, [])['status']);
        $order = (new OrderRepository())->find('cancel-paid');
        self::assertSame('paid', $order['state'] ?? null);
    }

    public function testOtherCustomersOrderIsNotFound(): void
    {
        $headers = $this->shopperHeaders('cancel-other@example.test');
        $otherId = $this->customerIdFor('cancel-someone-else@example.test');
        $this->seedOrder('cancel-other', 'CANCEL-O', 'pending', $otherId);
        self::assertSame(404, $this->dispatch('POST', '/api/account/orders/cancel-other/cancel', $headers, [])['status']);
        $order = (new OrderRepository())->find('cancel-other');
        self::assertSame('pending', $order['state'] ?? null);
    }

    public function testAnonymousCancelIsRejected(): void
    {
        $headers = $this->shopperHeaders('cancel-anon@example.test');
        $customerId = $this->customerIdFor('cancel-anon@example.test');
        $this->seedOrder('cancel-anon', 'CANCEL-A', 'pending', $customerId);
        self::assertSame(401, $this->dispatch('POST', '/api/account/orders/cancel-anon/cancel', [], [])['status']);
    }

    private function seedOrder(string $id, string $number, string $state, string $customerId): void
    {
        $orders = new OrderRepository();
        $orders->createOrder(['id' => $id, 'number' => $number, 'customer_id' => $customerId, 'currency' => 'VND', 'subtotal_minor' => 25000, 'discount_minor' => 0, 'shipping_minor' => 1000, 'tax_minor' => 2000, 'grand_total_minor' => 28000, 'state' => $state, 'store_id' => 'default', 'channel_id' => 'default', 'idempotency_key' => 'seed-' . $id]);
        $orders->addLine(['id' => $id . '-line1', 'order_id' => $id, 'variant_id' => 'cancel-variant-1', 'name' => 'Line One', 'sku' => 'L1', 'qty' => 2, 'unit_price_minor' => 10000]);
    }

    private function customerIdFor(string $email): string
    {
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customer = (new CustomerService(new CustomerStoreAdapter()))->register($email, 'Shopper', $scope);
        return (string) $customer['id'];
    }

    /** @return array<string, string> */
    private function shopperHeaders(string $email): array
    {
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'Shopper', 'email' => $email, 'password' => 'secret123', 'role' => 'customer']);
        $token = $auth->login($email, 'secret123')->access;
        return [
            'Authorization' => 'Bearer ' . (string) $token,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'default',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     * @return array{status: int, json: array<string, mixed>}
     */
    private function dispatch(string $method, string $path, array $headers = [], array $body = []): array
    {
        $router = new Router();
        $app = new \stdClass();
        $app->router = $router;
        require dirname(__DIR__, 2) . '/routes/api.php';
        $parts = explode('?', $path, 2);
        parse_str($parts[1] ?? '', $query);
        try {
            $response = $router->dispatch(new Request($method, $parts[0], $query, $headers, $body, '127.0.0.1'));
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $json = json_decode((string) ob_get_clean(), true);
        return ['status' => $response->statusCode(), 'json' => is_array($json) ? $json : []];
    }
}
