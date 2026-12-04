<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CartController;
use App\Modules\Cart\Application\CartService;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** CartController — store/show/add/update/remove/quote HTTP surface. */
final class CartControllerTest extends TestCase
{
    private CartController $controller;
    private CartService $carts;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $this->carts = Container::getInstance()->make(CartService::class);
        $this->controller = new CartController($this->carts);
    }

    private function seedVariant(int $priceMinor = 50000): string
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $productId,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId,
            'price_minor' => $priceMinor,
        ]);

        return $variantId;
    }

    /** @return array{id: string, access_token: string} */
    private function openCart(): array
    {
        /** @var array{id: string, access_token: string} $cart */
        $cart = $this->carts->open(null, 'VND');

        return $cart;
    }

    private function request(string $method, array $body = [], array $headers = [], array $params = [], array $query = []): Request
    {
        $request = new Request($method, '/carts', $query, $headers, $body);
        if ($params !== []) $request->setParams($params);

        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    public function testStoreCreatesCart(): void
    {
        $response = $this->controller->store($this->request('POST', ['currency' => 'USD']));
        self::assertSame(201, $response->statusCode());
        self::assertArrayHasKey('id', self::data($response));
        self::assertArrayHasKey('access_token', self::data($response));
        self::assertSame('USD', self::data($response)['currency']);
    }

    public function testShowWrongTokenReturns403(): void
    {
        $cart = $this->openCart();
        $response = $this->controller->show($this->request(
            'GET', [], ['x-cart-token' => 'wrong-token'], ['id' => $cart['id']],
        ));
        self::assertSame(403, $response->statusCode());
        self::assertSame('Cart access is not authorized', $response->payload()['message']);
    }

    public function testAddLineHappyAndVariantNotFound(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $ok = $this->controller->addLine($this->request(
            'POST',
            ['variant_id' => $variantId, 'qty' => 2],
            ['x-cart-token' => $cart['access_token']],
            ['id' => $cart['id']],
        ));
        self::assertSame(201, $ok->statusCode());
        self::assertSame($variantId, self::data($ok)['variant_id']);

        $missing = $this->controller->addLine($this->request(
            'POST',
            ['variant_id' => 'no-such-variant', 'qty' => 1],
            ['x-cart-token' => $cart['access_token']],
            ['id' => $cart['id']],
        ));
        self::assertSame(404, $missing->statusCode());
        self::assertSame('Variant not found', $missing->payload()['message']);
    }

    public function testAddLineWrongTokenReturns403(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $response = $this->controller->addLine($this->request(
            'POST',
            ['variant_id' => $variantId, 'qty' => 1],
            ['x-cart-token' => 'wrong-token'],
            ['id' => $cart['id']],
        ));
        self::assertSame(403, $response->statusCode());
    }

    public function testUpdateLineHappyAndWrongToken(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 1);
        $ok = $this->controller->updateLine($this->request(
            'PUT',
            ['qty' => 3],
            ['x-cart-token' => $cart['access_token']],
            ['id' => $cart['id'], 'line' => (string) $line['id']],
        ));
        self::assertSame(200, $ok->statusCode());
        self::assertSame(3, (int) self::data($ok)['lines'][0]['qty']);
        self::assertSame(150000, (int) self::data($ok)['subtotal']);

        $denied = $this->controller->updateLine($this->request(
            'PUT',
            ['qty' => 1],
            ['x-cart-token' => 'wrong-token'],
            ['id' => $cart['id'], 'line' => (string) $line['id']],
        ));
        self::assertSame(403, $denied->statusCode());
    }

    public function testRemoveLineHappyAndWrongToken(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 1);
        $ok = $this->controller->removeLine($this->request(
            'DELETE',
            [],
            ['x-cart-token' => $cart['access_token']],
            ['id' => $cart['id'], 'line' => (string) $line['id']],
        ));
        self::assertSame(200, $ok->statusCode());
        self::assertSame([], self::data($ok)['lines']);

        $line2 = $this->carts->addLine($cart['id'], $variantId, 1);
        $denied = $this->controller->removeLine($this->request(
            'DELETE',
            [],
            ['x-cart-token' => 'wrong-token'],
            ['id' => $cart['id'], 'line' => (string) $line2['id']],
        ));
        self::assertSame(403, $denied->statusCode());
    }

    public function testQuoteHappyWithDestinationAndWrongToken(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 2);
        $ok = $this->controller->quote($this->request(
            'GET', [], ['x-cart-token' => $cart['access_token']], ['id' => $cart['id']],
            ['destination_country' => 'vn', 'destination_region' => 'SG', 'destination_postal_code' => '700000'],
        ));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame(100000, (int) self::data($ok)['subtotal_minor']);

        $denied = $this->controller->quote($this->request(
            'GET', [], ['x-cart-token' => 'wrong-token'], ['id' => $cart['id']],
        ));
        self::assertSame(403, $denied->statusCode());
    }

    public function testQuoteInvalidFulfillmentReturns422(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 1);
        $response = $this->controller->quote($this->request(
            'GET', [], ['x-cart-token' => $cart['access_token']], ['id' => $cart['id']],
            ['fulfillment_method' => 'teleport'],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Fulfillment method is invalid', $response->payload()['message']);
    }
}
