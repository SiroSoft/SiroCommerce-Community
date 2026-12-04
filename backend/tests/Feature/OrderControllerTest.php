<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\OrderController;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** OrderController — guest recovery, owner/guest show, returns, timeline. */
final class OrderControllerTest extends TestCase
{
    private OrderController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->controller = Container::getInstance()->make(OrderController::class);
    }

    private function req(array $body = [], array $headers = [], ?array $user = null, array $params = [], array $query = []): Request
    {
        $request = new Request('POST', '/orders', $query, $headers, $body);
        if ($user !== null) {
            $request->setUser($user);
        }
        if ($params !== []) {
            $request->setParams($params);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    private static function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    private function seedCustomer(string $email = 'owner@example.com'): string
    {
        $id = Ids::new();
        Database::table('customers')->insert([
            'id' => $id, 'email' => $email, 'name' => 'Owner',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /** @return array{0: string, 1: string} order id + number */
    private function seedOrder(?string $customerId = null, ?string $guestEmail = null, bool $inScope = false): array
    {
        $id = 'ord-' . uniqid();
        $number = 'ORD-' . strtoupper(substr(uniqid(), -8));
        Database::table('orders')->insert(array_merge([
            'id' => $id, 'number' => $number, 'customer_id' => $customerId,
            'guest_email' => $guestEmail, 'currency' => 'VND',
            'subtotal_minor' => 10000, 'grand_total_minor' => 10000,
            'idempotency_key' => 'idem-' . uniqid(),
        ], $inScope ? ['store_id' => 'default', 'channel_id' => 'default'] : []));

        return [$id, $number];
    }

    private function seedGuestToken(string $orderId): string
    {
        $token = bin2hex(random_bytes(16));
        Database::table('guest_order_access')->insert([
            'id' => Ids::new(), 'order_id' => $orderId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => date('Y-m-d H:i:s', time() + 86400), 'revoked_at' => null,
        ]);

        return $token;
    }

    private function seedReturn(string $orderId): string
    {
        $id = Ids::new();
        Database::table('return_requests')->insert([
            'id' => $id, 'order_id' => $orderId, 'fulfillment_id' => 'ful-1',
            'state' => 'requested', 'idempotency_key' => 'ret-' . uniqid(), 'reason' => 'Wrong size',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function seedTimeline(string $orderId, bool $inScope = false): void
    {
        foreach (['order.placed', 'order.paid'] as $i => $event) {
            Database::table('order_timeline_events')->insert(array_merge([
                'id' => Ids::new(), 'order_id' => $orderId, 'event_type' => $event,
                'state' => 'pending', 'actor' => 'system',
                'created_at' => date('Y-m-d H:i:s', time() + $i),
            ], $inScope ? ['store_id' => 'default', 'channel_id' => 'default'] : []));
        }
    }

    // ---------------------------------------------------------------- recover

    public function testRecoverHappyMintsTokenAndTokenWorks(): void
    {
        [$orderId, $number] = $this->seedOrder(null, 'guest@example.com');
        $response = $this->controller->recover($this->req(['order_number' => $number, 'email' => 'Guest@Example.com']));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame('recovered', $data['status']);
        self::assertSame($orderId, $data['order_id']);
        self::assertNotEmpty($data['order_access_token']);
        self::assertNotEmpty($data['expires_at']);

        // The minted token opens the order through the guest path.
        $show = $this->controller->show($this->req([], ['X-Order-Token' => (string) $data['order_access_token']], null, ['id' => $orderId]));
        self::assertSame(200, $show->statusCode());
    }

    public function testRecoverNoMatchStillReturns200(): void
    {
        $response = $this->controller->recover($this->req(['order_number' => 'ORD-NOPE', 'email' => 'nobody@example.com']));
        self::assertSame(200, $response->statusCode());
        self::assertSame('recovery_requested', self::data($response)['status']);
    }

    public function testRecoverInvalidDetailsIs422(): void
    {
        $badEmail = $this->controller->recover($this->req(['order_number' => 'ORD-1', 'email' => 'not-an-email']));
        self::assertSame(422, $badEmail->statusCode());
        self::assertStringContainsString('Recovery details are invalid', (string) $badEmail->payload()['message']);

        $longNumber = $this->controller->recover($this->req(['order_number' => str_repeat('A', 33), 'email' => 'a@example.com']));
        self::assertSame(422, $longNumber->statusCode());
    }

    public function testRecoverPartialScopeIs403(): void
    {
        // One scope header triggers fromRequest, which requires all four.
        $response = $this->controller->recover($this->req(
            ['order_number' => 'ORD-1', 'email' => 'a@example.com'],
            ['X-Store-Id' => 'default'],
        ));
        self::assertSame(403, $response->statusCode());
    }

    // ------------------------------------------------------------------- show

    public function testShowOwnerHappyAndWrongCustomer404(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId);
        $user = ['id' => 7, 'email' => 'owner@example.com'];

        $ok = $this->controller->show($this->req([], [], $user, ['id' => $orderId]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame($orderId, self::data($ok)['id']);

        $otherCustomer = $this->seedCustomer('other@example.com');
        $wrong = $this->controller->show($this->req([], [], ['id' => 8, 'email' => 'other@example.com'], ['id' => $orderId]));
        self::assertSame(404, $wrong->statusCode());
        self::assertStringContainsString('Order not found', (string) $wrong->payload()['message']);
    }

    public function testShowGuestTokenHappyAndMissingToken403(): void
    {
        [$orderId] = $this->seedOrder(null, 'guest@example.com');
        $token = $this->seedGuestToken($orderId);

        $ok = $this->controller->show($this->req([], ['X-Order-Token' => $token], null, ['id' => $orderId]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame($orderId, self::data($ok)['id']);

        $none = $this->controller->show($this->req([], [], null, ['id' => $orderId]));
        self::assertSame(403, $none->statusCode());
        self::assertStringContainsString('Order access token is required', (string) $none->payload()['message']);

        $bad = $this->controller->show($this->req([], ['X-Order-Token' => 'wrong-token'], null, ['id' => $orderId]));
        self::assertSame(403, $bad->statusCode());
    }

    public function testShowInScopeHappyAndUnknownOrder404(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId, null, true);
        $ok = $this->controller->show($this->req([], self::scopeHeaders(), ['id' => 7, 'email' => 'owner@example.com'], ['id' => $orderId]));
        self::assertSame(200, $ok->statusCode());

        $missing = $this->controller->show($this->req([], [], ['id' => 7, 'email' => 'owner@example.com'], ['id' => 'ord-nope']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testShowAdminConsoleDelegates(): void
    {
        [$orderId] = $this->seedOrder(null, null, true);
        $response = $this->controller->show($this->req([], self::scopeHeaders(), ['id' => 1, 'role' => 'admin'], ['id' => $orderId]));
        self::assertSame(200, $response->statusCode());
        // The console row exposes the numeric crc32 id, not the raw id.
        self::assertSame((int) sprintf('%u', crc32($orderId)), (int) self::data($response)['id']);
    }

    // ---------------------------------------------------------------- returns

    public function testReturnsOwnerHappyAndGuestHappy(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId);
        $returnId = $this->seedReturn($orderId);

        $owner = $this->controller->returns($this->req([], [], ['id' => 7, 'email' => 'owner@example.com'], ['id' => $orderId]));
        self::assertSame(200, $owner->statusCode());
        $data = self::data($owner);
        self::assertCount(1, $data);
        self::assertSame($returnId, $data[0]['id']);

        [$guestOrderId] = $this->seedOrder(null, 'guest@example.com');
        $guestReturnId = $this->seedReturn($guestOrderId);
        $token = $this->seedGuestToken($guestOrderId);
        $guest = $this->controller->returns($this->req([], ['X-Order-Token' => $token], null, ['id' => $guestOrderId]));
        self::assertSame(200, $guest->statusCode());
        self::assertCount(1, self::data($guest));
        self::assertSame($guestReturnId, self::data($guest)[0]['id']);
    }

    public function testReturnsGuards(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId);
        $this->seedReturn($orderId);

        $wrong = $this->controller->returns($this->req([], [], ['id' => 8, 'email' => 'other@example.com'], ['id' => $orderId]));
        self::assertSame(404, $wrong->statusCode());

        $guestNoToken = $this->controller->returns($this->req([], [], null, ['id' => $orderId]));
        self::assertSame(404, $guestNoToken->statusCode());

        $unknown = $this->controller->returns($this->req([], [], ['id' => 7, 'email' => 'owner@example.com'], ['id' => 'ord-nope']));
        self::assertSame(404, $unknown->statusCode());
    }

    // --------------------------------------------------------------- timeline

    public function testTimelineOwnerAndGuestHappy(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId);
        $this->seedTimeline($orderId);

        $owner = $this->controller->timeline($this->req([], [], ['id' => 7, 'email' => 'owner@example.com'], ['id' => $orderId]));
        self::assertSame(200, $owner->statusCode());
        $events = self::data($owner);
        self::assertCount(2, $events);
        self::assertSame('order.placed', $events[0]['event_type']);
        self::assertSame('order.paid', $events[1]['event_type']);

        [$guestOrderId] = $this->seedOrder(null, 'guest@example.com');
        $this->seedTimeline($guestOrderId);
        $token = $this->seedGuestToken($guestOrderId);
        $guest = $this->controller->timeline($this->req([], ['X-Order-Token' => $token], null, ['id' => $guestOrderId]));
        self::assertSame(200, $guest->statusCode());
        self::assertCount(2, self::data($guest));
    }

    public function testTimelineGuards(): void
    {
        $customerId = $this->seedCustomer();
        [$orderId] = $this->seedOrder($customerId);
        $this->seedTimeline($orderId);

        $wrong = $this->controller->timeline($this->req([], [], ['id' => 8, 'email' => 'other@example.com'], ['id' => $orderId]));
        self::assertSame(404, $wrong->statusCode());

        $guestNoToken = $this->controller->timeline($this->req([], [], null, ['id' => $orderId]));
        self::assertSame(404, $guestNoToken->statusCode());

        $unknown = $this->controller->timeline($this->req([], [], ['id' => 7, 'email' => 'owner@example.com'], ['id' => 'ord-nope']));
        self::assertSame(404, $unknown->statusCode());
    }

    public function testGuestFinancialDocumentsRequireOrderTokenAndReturnInvoiceLines(): void
    {
        [$orderId, $number] = $this->seedOrder(null, 'guest@example.com');
        $token = $this->seedGuestToken($orderId);
        $invoiceId = Ids::new();
        Database::table('invoices')->insert([
            'id' => $invoiceId, 'number' => 'INV-GUEST-1', 'order_id' => $orderId, 'payment_id' => Ids::new(),
            'state' => 'issued', 'currency' => 'VND', 'minor_unit' => 0, 'subtotal_minor' => 10000,
            'discount_minor' => 0, 'shipping_minor' => 0, 'tax_minor' => 0, 'amount_minor' => 10000,
            'evidence_json' => '{}', 'idempotency_key' => 'guest-invoice-' . $invoiceId, 'issued_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('invoice_lines')->insert([
            'id' => Ids::new(), 'invoice_id' => $invoiceId, 'source_line_id' => null, 'sku' => 'SMOKE-1',
            'name' => 'Invoice test item', 'qty' => 1, 'unit_price_minor' => 10000, 'amount_minor' => 10000, 'tax_minor' => 0,
        ]);

        $denied = $this->controller->financialDocuments($this->req([], [], null, ['id' => $orderId]));
        self::assertSame(403, $denied->statusCode());

        $allowed = $this->controller->financialDocuments($this->req([], ['X-Order-Token' => $token], null, ['id' => $orderId]));
        self::assertSame(200, $allowed->statusCode());
        $data = self::data($allowed);
        self::assertSame($number, $data['order']['number']);
        self::assertSame('guest@example.com', $data['order']['email']);
        self::assertSame('INV-GUEST-1', $data['invoices'][0]['number']);
        self::assertSame('Invoice test item', $data['invoices'][0]['lines'][0]['name']);
    }
}
