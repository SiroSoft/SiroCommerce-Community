<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invoice;
use App\Modules\Finance\Application\FinancialDocumentQueryService;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Tests\TestCase;

/** FinancialDocumentQueryService — customer-safe invoice/memo/refund reads. */
final class FinancialDocumentQueryServiceTest extends TestCase
{
    private FinancialDocumentQueryService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new FinancialDocumentQueryService();
    }

    private function seedOrder(string $customerId, bool $inScope = false): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert(array_merge([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'customer_id' => $customerId,
            'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000,
            'idempotency_key' => 'idem-' . uniqid(),
        ], $inScope ? ['store_id' => 'default', 'channel_id' => 'default'] : []));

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

    private function seedRefund(string $orderId, int $amount = 2000): string
    {
        $id = Ids::new();
        Database::table('refunds')->insert([
            'id' => $id, 'order_id' => $orderId, 'payment_id' => 'pay-1',
            'amount_minor' => $amount, 'reason' => 'Damaged item', 'state' => 'done',
        ]);

        return $id;
    }

    public function testForCustomerHappyAggregatesDocuments(): void
    {
        $customerId = Ids::new();
        $orderId = $this->seedOrder($customerId);
        $invoiceId = $this->seedInvoice($orderId);
        $memoId = $this->seedMemo($orderId);
        $refundId = $this->seedRefund($orderId, 2000);
        $this->seedRefund($orderId, 500);

        $result = $this->service->forCustomer($customerId, $orderId);
        self::assertNotNull($result);
        self::assertSame($orderId, $result['order_id']);
        self::assertSame('VND', $result['currency']);
        self::assertSame(10000, (int) $result['totals']['grand_total_minor']);
        self::assertSame(2500, (int) $result['totals']['refunded_minor']);
        self::assertTrue($result['available']);
        self::assertCount(1, $result['invoices']);
        self::assertSame($invoiceId, $result['invoices'][0]['id']);
        self::assertSame('INV-1', $result['invoices'][0]['number']);
        self::assertSame('issued', $result['invoices'][0]['state']);
        self::assertSame($result['invoices'], $result['receipts']);
        self::assertSame('INV-1.pdf', $result['invoices'][0]['download']['filename']);
        self::assertFalse($result['invoices'][0]['download']['available']);
        self::assertSame('document_file_not_configured', $result['invoices'][0]['download']['reason']);
        self::assertCount(1, $result['credit_memos']);
        self::assertSame($memoId, $result['credit_memos'][0]['id']);
        self::assertSame('Damaged item', $result['credit_memos'][0]['reason']);
        self::assertCount(2, $result['refund_timeline']);
        self::assertSame($refundId, $result['refund_timeline'][0]['id']);
    }

    public function testForCustomerEmptyOrderIsNotAvailable(): void
    {
        $customerId = Ids::new();
        $orderId = $this->seedOrder($customerId);
        $result = $this->service->forCustomer($customerId, $orderId);
        self::assertNotNull($result);
        self::assertFalse($result['available']);
        self::assertSame([], $result['invoices']);
        self::assertSame([], $result['credit_memos']);
        self::assertSame([], $result['refund_timeline']);
        self::assertSame(0, (int) $result['totals']['refunded_minor']);
    }

    public function testGuestOrderReadIncludesInvoiceLineSnapshots(): void
    {
        $orderId = $this->seedOrder('guest-customer');
        $invoiceId = $this->seedInvoice($orderId, 'INV-GUEST-1');
        Database::table('invoice_lines')->insert([
            'id' => Ids::new(), 'invoice_id' => $invoiceId, 'source_line_id' => null, 'sku' => 'SKU-1',
            'name' => 'Printed item', 'qty' => 2, 'unit_price_minor' => 5000, 'amount_minor' => 10000, 'tax_minor' => 0,
        ]);

        $result = $this->service->forOrder($orderId);
        self::assertNotNull($result);
        self::assertSame($orderId, $result['order_id']);
        self::assertCount(1, $result['invoices']);
        self::assertSame('INV-GUEST-1', $result['invoices'][0]['number']);
        self::assertSame('Printed item', $result['invoices'][0]['lines'][0]['name']);
        self::assertSame(2, $result['invoices'][0]['lines'][0]['qty']);
    }

    public function testForCustomerGuards(): void
    {
        $customerId = Ids::new();
        $orderId = $this->seedOrder($customerId);
        $this->seedInvoice($orderId);

        self::assertNull($this->service->forCustomer('cust-other', $orderId));
        self::assertNull($this->service->forCustomer($customerId, 'ord-nope'));

        // Alias ids can stand in for the customer id.
        $alias = Ids::new();
        self::assertNotNull($this->service->forCustomer($alias, $orderId, null, [$customerId]));

        // Scope filters on the order's store/channel.
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        self::assertNull($this->service->forCustomer($customerId, $orderId, $scope));
        $scopedOrder = $this->seedOrder($customerId, true);
        self::assertNotNull($this->service->forCustomer($customerId, $scopedOrder, $scope));
    }

    public function testDocumentForCustomerInvoiceAndMemo(): void
    {
        $customerId = Ids::new();
        $orderId = $this->seedOrder($customerId);
        $invoiceId = $this->seedInvoice($orderId);
        $memoId = $this->seedMemo($orderId);

        $invoice = $this->service->documentForCustomer($customerId, 'invoice', $invoiceId);
        self::assertNotNull($invoice);
        self::assertSame($invoiceId, $invoice['id']);
        self::assertSame('INV-1.pdf', $invoice['download']['filename']);
        self::assertFalse($invoice['download']['available']);

        $memo = $this->service->documentForCustomer($customerId, 'credit-memo', $memoId);
        self::assertNotNull($memo);
        self::assertSame($memoId, $memo['id']);
        self::assertSame('CM-1.pdf', $memo['download']['filename']);
    }

    public function testDocumentForCustomerGuards(): void
    {
        $customerId = Ids::new();
        $orderId = $this->seedOrder($customerId);
        $invoiceId = $this->seedInvoice($orderId);

        self::assertNull($this->service->documentForCustomer($customerId, 'receipt', $invoiceId));
        self::assertNull($this->service->documentForCustomer($customerId, 'invoice', 'inv-nope'));
        self::assertNull($this->service->documentForCustomer('cust-other', 'invoice', $invoiceId));
        // The document belongs to another customer's order.
        $otherOrder = $this->seedOrder(Ids::new());
        $otherInvoice = $this->seedInvoice($otherOrder, 'INV-9');
        self::assertNull($this->service->documentForCustomer($customerId, 'invoice', $otherInvoice));
    }

    // ------------------------------------------------------------ gap top-up (clover-11)

    public function testDocumentForCustomerStaleCachedDocumentReturnsNull(): void
    {
        $customerId = Ids::new();
        $orderId = $this->seedOrder($customerId);
        $invoiceId = $this->seedInvoice($orderId);
        // Prime the model identity map, then delete the row behind its
        // back: find() returns the stale cached model while forCustomer()'s
        // fresh query no longer lists the invoice, so the lookup falls
        // through to null instead of returning the document.
        self::assertNotNull(Invoice::find($invoiceId));
        Database::connection()->exec("DELETE FROM invoices WHERE id = '" . $invoiceId . "'");
        self::assertNull($this->service->documentForCustomer($customerId, 'invoice', $invoiceId));
    }
}
