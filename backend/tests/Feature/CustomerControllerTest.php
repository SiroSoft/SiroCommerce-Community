<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CustomerController;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/** CustomerController — remaining arms: address 422, cancel 422, return happy path, index scope, self-heal failure. */
final class CustomerControllerTest extends TestCase
{
    private CustomerController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->controller = Container::getInstance()->make(CustomerController::class);
    }

    /** @param array<string, mixed> $body */
    private function req(string $method, array $params = [], array $query = [], array $headers = [], ?array $user = null, array $body = []): Request
    {
        $request = new Request($method, '/account', $query, $headers, $body);
        if ($user !== null) {
            $request->setUser($user);
        }
        if ($params !== []) {
            $request->setParams($params);
        }

        return $request;
    }

    private static function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    private function seedCustomer(string $email = 'shopper@example.com'): string
    {
        $id = Ids::new();
        Database::table('customers')->insert([
            'id' => $id, 'email' => $email, 'name' => 'Shopper', 'created_at' => date('Y-m-d H:i:s'),
            'store_id' => 'default', 'channel_id' => 'default',
        ]);

        return $id;
    }

    /** @return array{0:string,1:string} [orderId, orderLineId] */
    private function seedOrder(string $customerId, string $state = 'pending'): array
    {
        $orderId = 'ord-' . uniqid();
        $lineId = 'ol-' . uniqid();
        Database::table('orders')->insert([
            'id' => $orderId, 'number' => 'ORD-' . uniqid(), 'customer_id' => $customerId,
            'currency' => 'VND', 'subtotal_minor' => 100000, 'grand_total_minor' => 100000,
            'state' => $state, 'idempotency_key' => 'idem-' . uniqid(),
            'store_id' => 'default', 'channel_id' => 'default',
        ]);
        Database::table('order_lines')->insert([
            'id' => $lineId, 'order_id' => $orderId, 'variant_id' => 'var-1',
            'sku' => 'SKU-1', 'name' => 'Widget', 'qty' => 2, 'unit_price_minor' => 50000,
        ]);

        return [$orderId, $lineId];
    }

    private function seedDeliveredFulfillment(string $orderId, string $lineId): string
    {
        $fulfillmentId = Ids::new();
        Database::table('fulfillment_orders')->insert([
            'id' => $fulfillmentId, 'order_id' => $orderId, 'state' => 'delivered',
            'idempotency_key' => 'ful-' . uniqid(), 'delivered_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('fulfillment_lines')->insert([
            'id' => Ids::new(), 'fulfillment_id' => $fulfillmentId, 'order_line_id' => $lineId, 'qty' => 2,
        ]);

        return $fulfillmentId;
    }

    private function shopperUser(string $email = 'shopper@example.com'): array
    {
        return ['id' => 42, 'email' => $email, 'name' => 'Shopper'];
    }

    public function testAddAddressSelfRejectsInvalidPhone(): void
    {
        $this->seedCustomer();
        $response = $this->controller->addAddressSelf($this->req('POST', [], [], self::scopeHeaders(), $this->shopperUser(), [
            'line1' => '12 Le Loi', 'city' => 'Ho Chi Minh', 'phone' => 'abc',
        ]));
        self::assertSame(422, $response->statusCode());
    }

    public function testAddAddressSelfHappyPath(): void
    {
        $this->seedCustomer();
        $response = $this->controller->addAddressSelf($this->req('POST', [], [], self::scopeHeaders(), $this->shopperUser(), [
            'line1' => '12 Le Loi', 'city' => 'Ho Chi Minh', 'phone' => '+84901234567',
        ]));
        self::assertSame(201, $response->statusCode());
        self::assertSame('12 Le Loi', $response->payload()['data']['line1']);
    }

    public function testCancelOrderHappyPath(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId, 'pending');
        $response = $this->controller->cancelOrder($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser()));
        self::assertSame(200, $response->statusCode());
        self::assertSame('cancelled', $response->payload()['data']['state']);
    }

    public function testCancelOrderIllegalTransitionReturns422(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId, 'paid');
        $response = $this->controller->cancelOrder($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser()));
        self::assertSame(422, $response->statusCode());
    }

    public function testCancelOrderNotOwnedReturns404(): void
    {
        $this->seedCustomer();
        $otherId = $this->seedCustomer('other@example.com');
        [$orderId] = $this->seedOrder($otherId, 'pending');
        $response = $this->controller->cancelOrder($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser()));
        self::assertSame(404, $response->statusCode());
    }

    public function testCancelOrderReturns404WhenOrderVanishesMidTransition(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId, 'pending');
        // Deterministic replay of the delete-vs-transition race: the order
        // exists for the ownership check, then a before-transition hook
        // removes the row, so transition() throws 'Order lost after
        // transition' and the controller maps it to 404.
        \App\Modules\Shared\Hooks\HookBus::resetShared();
        \App\Modules\Shared\Hooks\HookBus::shared()->register(
            \App\Modules\Shared\Hooks\HookName::OrderBeforeTransition,
            new class($orderId) implements \App\Modules\Shared\Hooks\HookHandler {
                public function __construct(private readonly string $orderId) {}
                public function id(): string { return 'test.delete-order-mid-transition'; }
                public function priority(): int { return 50; }
                /** @param array<string, mixed> $payload */
                public function handle(string $hook, array &$payload): \App\Modules\Shared\Hooks\HookDecision
                {
                    \App\Models\Order::query()->where('id', $this->orderId)->delete();
                    return \App\Modules\Shared\Hooks\HookDecision::continue();
                }
            },
        );
        try {
            $response = $this->controller->cancelOrder($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser()));
        } finally {
            \App\Modules\Shared\Hooks\HookBus::resetShared();
        }
        self::assertSame(404, $response->statusCode());
        self::assertSame('Order not found for promotion reconciliation', $response->payload()['message']);
    }

    public function testRequestReturnHappyPath(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId, $lineId] = $this->seedOrder($customerId, 'delivered');
        $fulfillmentId = $this->seedDeliveredFulfillment($orderId, $lineId);
        $response = $this->controller->requestReturn($this->req('POST', ['id' => $orderId], [], array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'ret-1']), $this->shopperUser(), [
            'fulfillment_id' => $fulfillmentId,
            'lines' => [['order_line_id' => $lineId, 'qty' => 1]],
            'reason' => 'Changed my mind',
        ]));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('requested', $response->payload()['data']['state']);
    }

    public function testRequestReturnRejectsNonObjectLine(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId, $lineId] = $this->seedOrder($customerId, 'delivered');
        $fulfillmentId = $this->seedDeliveredFulfillment($orderId, $lineId);
        $response = $this->controller->requestReturn($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser(), [
            'fulfillment_id' => $fulfillmentId, 'lines' => ['not-an-object'],
        ]));
        self::assertSame(422, $response->statusCode());
    }

    public function testRequestReturnRejectsInvalidLineDetails(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId, $lineId] = $this->seedOrder($customerId, 'delivered');
        $fulfillmentId = $this->seedDeliveredFulfillment($orderId, $lineId);
        $response = $this->controller->requestReturn($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser(), [
            'fulfillment_id' => $fulfillmentId, 'lines' => [['qty' => 'not-a-number']],
        ]));
        self::assertSame(422, $response->statusCode());
    }

    public function testRequestReturnWithoutIdempotencyKeyReturns422(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId, $lineId] = $this->seedOrder($customerId, 'delivered');
        $fulfillmentId = $this->seedDeliveredFulfillment($orderId, $lineId);
        $response = $this->controller->requestReturn($this->req('POST', ['id' => $orderId], [], self::scopeHeaders(), $this->shopperUser(), [
            'fulfillment_id' => $fulfillmentId, 'lines' => [['order_line_id' => $lineId, 'qty' => 1]],
        ]));
        self::assertSame(422, $response->statusCode());
    }

    public function testIndexRejectsMissingScope(): void
    {
        $response = $this->controller->index(new Request('GET', '/admin/customers', [], [], []));
        self::assertSame(422, $response->statusCode());
        self::assertSame('INVALID_SCOPE', $response->payload()['meta']['error_code']);
    }

    public function testIndexListsCustomers(): void
    {
        $this->seedCustomer();
        $response = $this->controller->index($this->req('GET', [], [], self::scopeHeaders(), ['id' => 1, 'role' => 'admin']));
        self::assertSame(200, $response->statusCode());
        self::assertCount(1, $response->payload()['data']);
    }

    public function testUnknownAccountWithUnregistrableEmailReturns404(): void
    {
        $response = $this->controller->orders($this->req('GET', [], [], self::scopeHeaders(), ['id' => 99, 'email' => 'not-an-email']));
        self::assertSame(404, $response->statusCode());
    }
}
