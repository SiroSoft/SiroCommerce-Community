<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CustomerFinancialController;
use App\Modules\Customer\Application\CustomerCommerceService;
use App\Modules\Finance\Application\FinancialDocumentQueryService;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** CustomerFinancialController — customer-safe financial document reads. */
final class CustomerFinancialControllerTest extends TestCase
{
    private CustomerFinancialController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->controller = new CustomerFinancialController(
            Container::getInstance()->make(CustomerCommerceService::class),
            new FinancialDocumentQueryService(),
        );
    }

    private function req(array $params = [], array $query = [], array $headers = [], ?array $user = null): Request
    {
        $request = new Request('GET', '/customer/financial', $query, $headers, []);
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

    private static function scopeHeaders(string $store = 'default'): array
    {
        return ['X-Store-Id' => $store, 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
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

    private function seedOrder(string $customerId, string $storeId = 'default', string $channelId = 'default'): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'customer_id' => $customerId,
            'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000,
            'idempotency_key' => 'idem-' . uniqid(),
            'store_id' => $storeId, 'channel_id' => $channelId,
        ]);

        return $id;
    }

    private function seedInvoice(string $orderId, string $number = 'INV-1'): string
    {
        $id = Ids::new();
        Database::table('invoices')->insert([
            'id' => $id, 'number' => $number, 'order_id' => $orderId, 'payment_id' => 'pay-1',
            'state' => 'issued', 'currency' => 'VND', 'amount_minor' => 10000,
            'evidence_json' => '{}', 'idempotency_key' => 'inv-' . uniqid(),
            'issued_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function seedMemo(string $orderId, string $number = 'CM-1'): string
    {
        $id = Ids::new();
        Database::table('credit_memos')->insert([
            'id' => $id, 'number' => $number, 'invoice_id' => 'inv-1', 'order_id' => $orderId,
            'payment_id' => 'pay-1', 'refund_id' => Ids::new(), 'state' => 'issued',
            'currency' => 'VND', 'amount_minor' => 2000, 'reason' => 'Damaged item',
            'idempotency_key' => 'cm-' . uniqid(), 'evidence_json' => '{}',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    // ------------------------------------------------------------ orderDocuments

    public function testOrderDocumentsHappyAndGuards(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $invoiceId = $this->seedInvoice($orderId);
        $user = ['id' => $customerId, 'email' => 'owner@example.com'];

        $ok = $this->controller->orderDocuments($this->req(['id' => $orderId], [], [], $user));
        self::assertSame(200, $ok->statusCode());
        self::assertSame($orderId, self::data($ok)['order_id']);
        self::assertCount(1, self::data($ok)['invoices']);
        self::assertSame($invoiceId, self::data($ok)['invoices'][0]['id']);

        // No authenticated user → 404; unknown email → 404.
        self::assertSame(404, $this->controller->orderDocuments($this->req(['id' => $orderId]))->statusCode());
        $ghost = $this->controller->orderDocuments($this->req(['id' => $orderId], [], [], ['email' => 'ghost@example.com']));
        self::assertSame(404, $ghost->statusCode());

        // Unknown order / another customer's order → 404.
        $unknown = $this->controller->orderDocuments($this->req(['id' => 'ord-nope'], [], [], $user));
        self::assertSame(404, $unknown->statusCode());
        $otherOrder = $this->seedOrder(Ids::new());
        $other = $this->controller->orderDocuments($this->req(['id' => $otherOrder], [], [], $user));
        self::assertSame(404, $other->statusCode());
    }

    public function testOrderDocumentsScope(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $this->seedInvoice($orderId);
        $user = ['id' => $customerId, 'email' => 'owner@example.com'];

        // Matching scope headers → 200; another store → 404.
        $scoped = $this->controller->orderDocuments($this->req(['id' => $orderId], [], self::scopeHeaders(), $user));
        self::assertSame(200, $scoped->statusCode());
        $wrongStore = $this->controller->orderDocuments($this->req(['id' => $orderId], [], self::scopeHeaders('other'), $user));
        self::assertSame(404, $wrongStore->statusCode());

        // A scope key present in the query but incomplete → 403.
        $partial = $this->controller->orderDocuments($this->req(['id' => $orderId], ['store_id' => 'default'], [], $user));
        self::assertSame(403, $partial->statusCode());
        self::assertStringContainsString('Explicit commerce scope is required', (string) $partial->payload()['message']);

        // Conflicting header and query values → 403.
        $conflict = $this->controller->orderDocuments($this->req(
            ['id' => $orderId], ['store_id' => 'other'], self::scopeHeaders(), $user,
        ));
        self::assertSame(403, $conflict->statusCode());
        self::assertStringContainsString('Ambiguous commerce scope', (string) $conflict->payload()['message']);
    }

    public function testOrderDocumentsViaAliasIdentity(): void
    {
        $this->seedCustomer();
        // The order is stamped with the auth user id, not the profile id;
        // orderIdentities() includes it as an alias, so it still resolves.
        $orderId = $this->seedOrder('auth-user-1');
        $this->seedInvoice($orderId);
        $user = ['id' => 'auth-user-1', 'email' => 'owner@example.com'];
        $ok = $this->controller->orderDocuments($this->req(['id' => $orderId], [], [], $user));
        self::assertSame(200, $ok->statusCode());
        self::assertSame($orderId, self::data($ok)['order_id']);
    }

    // ------------------------------------------------------------ document

    public function testDocumentHappyAndGuards(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $invoiceId = $this->seedInvoice($orderId);
        $memoId = $this->seedMemo($orderId);
        $user = ['id' => $customerId, 'email' => 'owner@example.com'];

        $invoice = $this->controller->document($this->req(['type' => 'invoice', 'id' => $invoiceId], [], [], $user));
        self::assertSame(200, $invoice->statusCode());
        self::assertSame($invoiceId, self::data($invoice)['id']);
        self::assertSame('INV-1.pdf', self::data($invoice)['download']['filename']);

        $memo = $this->controller->document($this->req(['type' => 'credit-memo', 'id' => $memoId], [], [], $user));
        self::assertSame(200, $memo->statusCode());
        self::assertSame($memoId, self::data($memo)['id']);

        // Unknown type / unknown id / another customer's document → 404.
        $badType = $this->controller->document($this->req(['type' => 'receipt', 'id' => $invoiceId], [], [], $user));
        self::assertSame(404, $badType->statusCode());
        $unknown = $this->controller->document($this->req(['type' => 'invoice', 'id' => Ids::new()], [], [], $user));
        self::assertSame(404, $unknown->statusCode());
        $otherOrder = $this->seedOrder(Ids::new());
        $otherInvoice = $this->seedInvoice($otherOrder, 'INV-9');
        $other = $this->controller->document($this->req(['type' => 'invoice', 'id' => $otherInvoice], [], [], $user));
        self::assertSame(404, $other->statusCode());

        // No user → 404; partial scope → 403.
        self::assertSame(404, $this->controller->document($this->req(['type' => 'invoice', 'id' => $invoiceId]))->statusCode());
        $partial = $this->controller->document($this->req(['type' => 'invoice', 'id' => $invoiceId], ['channel_id' => 'default'], [], $user));
        self::assertSame(403, $partial->statusCode());
    }
}
