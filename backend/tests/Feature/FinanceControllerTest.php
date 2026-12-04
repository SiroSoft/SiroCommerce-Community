<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\FinanceController;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Requests\Finance\CreateCreditMemoRequest;
use App\Requests\Finance\CreateInvoiceRequest;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/**
 * FinanceController — invoices + credit memos through the real managers.
 *
 * The credit-memo happy path deliberately seeds a succeeded refund
 * operation in the ledger first: CreditMemoManager skips the live provider
 * refund when PaymentCommandService::refundedAmount() already covers the
 * memo amount, so no provider call is needed in tests.
 */
final class FinanceControllerTest extends TestCase
{
    private FinanceController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->controller = Container::getInstance()->make(FinanceController::class);
    }

    private function raw(array $body = [], array $headers = [], array $params = []): Request
    {
        $request = new Request('POST', '/finance', [], $headers, $body);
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

    /** Seed an order totalling 10000 VND with one reconciling line. */
    private function seedOrder(int $total = 10000): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'currency' => 'VND',
            'subtotal_minor' => $total, 'grand_total_minor' => $total,
            'idempotency_key' => 'idem-' . uniqid(),
        ]);
        Database::table('order_lines')->insert([
            'id' => Ids::new(), 'order_id' => $id, 'variant_id' => 'var-1',
            'sku' => 'SKU-1', 'name' => 'Widget', 'qty' => 2, 'unit_price_minor' => $total / 2,
        ]);

        return $id;
    }

    private function seedPayment(string $orderId, int $amount = 10000, string $state = 'captured'): string
    {
        $id = 'pay-' . uniqid();
        Database::table('payments')->insert([
            'id' => $id, 'order_id' => $orderId, 'provider' => 'cod',
            'amount_minor' => $amount, 'state' => $state, 'currency' => 'VND',
            // The model int-casts a missing captured amount to 0, which
            // trips InvoiceManager::issue's captured-amount check; a
            // captured payment must carry its captured amount.
            'captured_amount_minor' => $state === 'captured' ? $amount : 0,
            'idempotency_key' => 'payidem-' . uniqid(),
        ]);

        return $id;
    }

    /** Create a draft invoice for a captured payment; returns the invoice id. */
    private function seedInvoice(string $key = 'inv-seed-1'): string
    {
        $orderId = $this->seedOrder();
        $paymentId = $this->seedPayment($orderId);
        $response = $this->controller->createInvoice(
            new CreateInvoiceRequest($this->raw(['order_id' => $orderId, 'payment_id' => $paymentId])),
            $this->raw([], ['idempotency-key' => $key]),
        );
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));

        return (string) self::data($response)['id'];
    }

    /** Issue a draft invoice; returns the invoice id. */
    private function seedIssuedInvoice(string $key = 'inv-seed-2'): string
    {
        $invoiceId = $this->seedInvoice($key);
        $issued = $this->controller->issueInvoice($this->raw([], ['idempotency-key' => $key . '-issue'], ['id' => $invoiceId]));
        self::assertSame(200, $issued->statusCode(), (string) json_encode($issued->payload()));
        self::assertSame('issued', self::data($issued)['state']);

        return $invoiceId;
    }

    // ------------------------------------------------------------ create/show

    public function testCreateInvoiceHappyAndReplay(): void
    {
        $orderId = $this->seedOrder();
        $paymentId = $this->seedPayment($orderId);
        $request = new CreateInvoiceRequest($this->raw(['order_id' => $orderId, 'payment_id' => $paymentId]));

        $response = $this->controller->createInvoice($request, $this->raw([], ['idempotency-key' => 'inv-1']));
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame('draft', $data['state']);
        self::assertSame(10000, (int) $data['amount_minor']);
        self::assertStringStartsWith('INV-', (string) $data['number']);

        $replay = $this->controller->createInvoice(
            new CreateInvoiceRequest($this->raw(['order_id' => $orderId, 'payment_id' => $paymentId])),
            $this->raw([], ['idempotency-key' => 'inv-1']),
        );
        self::assertSame(200, $replay->statusCode());
        self::assertSame($data['id'], self::data($replay)['id']);
    }

    public function testCreateInvoiceMissingKeyIs422AndReusedKeyIs422(): void
    {
        $orderId = $this->seedOrder();
        $paymentId = $this->seedPayment($orderId);
        $body = ['order_id' => $orderId, 'payment_id' => $paymentId];

        $noKey = $this->controller->createInvoice(new CreateInvoiceRequest($this->raw($body)), $this->raw());
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $noKey->payload()['message']);

        $first = $this->controller->createInvoice(new CreateInvoiceRequest($this->raw($body)), $this->raw([], ['idempotency-key' => 'inv-reuse']));
        self::assertSame(200, $first->statusCode());

        $otherOrder = $this->seedOrder();
        $otherPayment = $this->seedPayment($otherOrder);
        $reused = $this->controller->createInvoice(
            new CreateInvoiceRequest($this->raw(['order_id' => $otherOrder, 'payment_id' => $otherPayment])),
            $this->raw([], ['idempotency-key' => 'inv-reuse']),
        );
        self::assertSame(422, $reused->statusCode());
        self::assertStringContainsString('idempotency key was reused', (string) $reused->payload()['message']);
    }

    public function testCreateInvoiceUnknownOrderIs422(): void
    {
        $response = $this->controller->createInvoice(
            new CreateInvoiceRequest($this->raw(['order_id' => 'ord-nope', 'payment_id' => 'pay-nope'])),
            $this->raw([], ['idempotency-key' => 'inv-nope']),
        );
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Order and payment evidence do not match', (string) $response->payload()['message']);
    }

    public function testCreateInvoicePaymentAmountMismatchIs422(): void
    {
        $orderId = $this->seedOrder();
        $paymentId = $this->seedPayment($orderId, 9000);
        $response = $this->controller->createInvoice(
            new CreateInvoiceRequest($this->raw(['order_id' => $orderId, 'payment_id' => $paymentId])),
            $this->raw([], ['idempotency-key' => 'inv-mismatch']),
        );
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Payment evidence does not match invoice total', (string) $response->payload()['message']);
    }

    public function testShowInvoiceAndEvidenceHappyAndMissing(): void
    {
        $invoiceId = $this->seedInvoice('inv-show-1');

        $show = $this->controller->showInvoice($this->raw([], [], ['id' => $invoiceId]));
        self::assertSame(200, $show->statusCode());
        self::assertSame('draft', self::data($show)['state']);
        self::assertSame(10000, (int) self::data($show)['amount_minor']);

        $evidence = $this->controller->showInvoiceEvidence($this->raw([], [], ['id' => $invoiceId]));
        self::assertSame(200, $evidence->statusCode());
        self::assertSame($invoiceId, self::data($evidence)['invoice_id']);
        self::assertSame(10000, (int) self::data($evidence)['amount_minor']);

        $missing = $this->controller->showInvoice($this->raw([], [], ['id' => 'inv-nope']));
        self::assertSame(404, $missing->statusCode());
        self::assertStringContainsString('Invoice not found', (string) $missing->payload()['message']);

        $missingEvidence = $this->controller->showInvoiceEvidence($this->raw([], [], ['id' => 'inv-nope']));
        self::assertSame(404, $missingEvidence->statusCode());
    }

    // ------------------------------------------------------------------ issue

    public function testIssueInvoiceHappyAndReplayIsIdempotent(): void
    {
        $invoiceId = $this->seedInvoice('inv-issue-1');

        $issued = $this->controller->issueInvoice($this->raw([], ['idempotency-key' => 'issue-1'], ['id' => $invoiceId]));
        self::assertSame(200, $issued->statusCode());
        self::assertSame('issued', self::data($issued)['state']);
        self::assertNotEmpty(self::data($issued)['issued_at']);

        // Issuing an already-issued invoice returns the row unchanged.
        $again = $this->controller->issueInvoice($this->raw([], ['idempotency-key' => 'issue-2'], ['id' => $invoiceId]));
        self::assertSame(200, $again->statusCode());
        self::assertSame('issued', self::data($again)['state']);
    }

    public function testIssueInvoiceBeforeCaptureIs422AndMissingIs422(): void
    {
        $orderId = $this->seedOrder();
        $paymentId = $this->seedPayment($orderId, 10000, 'authorized');
        $created = $this->controller->createInvoice(
            new CreateInvoiceRequest($this->raw(['order_id' => $orderId, 'payment_id' => $paymentId])),
            $this->raw([], ['idempotency-key' => 'inv-auth-1']),
        );
        self::assertSame(200, $created->statusCode());
        $invoiceId = (string) self::data($created)['id'];

        $response = $this->controller->issueInvoice($this->raw([], ['idempotency-key' => 'issue-auth'], ['id' => $invoiceId]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('cannot be issued before payment capture', (string) $response->payload()['message']);

        $missing = $this->controller->issueInvoice($this->raw([], ['idempotency-key' => 'issue-nope'], ['id' => 'inv-nope']));
        self::assertSame(422, $missing->statusCode());
        self::assertStringContainsString('Invoice not found', (string) $missing->payload()['message']);

        $noKey = $this->controller->issueInvoice($this->raw([], [], ['id' => $invoiceId]));
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $noKey->payload()['message']);
    }

    // ------------------------------------------------------------- credit memo

    public function testCreateCreditMemoHappyAndReplay(): void
    {
        $invoiceId = $this->seedIssuedInvoice('inv-memo-1');
        $row = Database::select('SELECT payment_id FROM invoices WHERE id = ?', [$invoiceId]);
        $paymentId = (string) $row[0]['payment_id'];
        // The money was already refunded through the provider (ledger row);
        // the memo is only the accounting record for it.
        Database::table('payment_operations')->insert([
            'id' => Ids::new(), 'payment_id' => $paymentId, 'type' => 'refund',
            'amount_minor' => 5000, 'currency' => 'VND', 'idempotency_key' => 'refund-op-1',
            'state' => 'succeeded', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $response = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 5000, 'reason' => 'Damaged item'])),
            $this->raw([], ['idempotency-key' => 'cm-1'], ['id' => $invoiceId]),
        );
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        $data = self::data($response);
        self::assertSame('issued', $data['state']);
        self::assertSame(5000, (int) $data['amount_minor']);
        self::assertStringStartsWith('CM-', (string) $data['number']);

        $replay = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 5000, 'reason' => 'Damaged item'])),
            $this->raw([], ['idempotency-key' => 'cm-1'], ['id' => $invoiceId]),
        );
        self::assertSame(200, $replay->statusCode());
        self::assertSame($data['id'], self::data($replay)['id']);
    }

    public function testCreateCreditMemoGuards(): void
    {
        // Draft invoice is not refundable.
        $draftId = $this->seedInvoice('inv-memo-draft');
        $draft = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 1000])),
            $this->raw([], ['idempotency-key' => 'cm-draft'], ['id' => $draftId]),
        );
        self::assertSame(422, $draft->statusCode());
        self::assertStringContainsString('Invoice is not refundable', (string) $draft->payload()['message']);

        // Missing invoice.
        $missing = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 1000])),
            $this->raw([], ['idempotency-key' => 'cm-nope'], ['id' => 'inv-nope']),
        );
        self::assertSame(422, $missing->statusCode());
        self::assertStringContainsString('Invoice not found', (string) $missing->payload()['message']);

        // Over the remaining balance.
        $issuedId = $this->seedIssuedInvoice('inv-memo-over');
        $over = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 10001])),
            $this->raw([], ['idempotency-key' => 'cm-over'], ['id' => $issuedId]),
        );
        self::assertSame(422, $over->statusCode());
        self::assertStringContainsString('exceeds invoice balance', (string) $over->payload()['message']);

        // Missing idempotency key.
        $noKey = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 1000])),
            $this->raw([], [], ['id' => $issuedId]),
        );
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $noKey->payload()['message']);
    }

    public function testShowCreditMemoHappyAndMissing(): void
    {
        $invoiceId = $this->seedIssuedInvoice('inv-memo-show');
        $row = Database::select('SELECT payment_id FROM invoices WHERE id = ?', [$invoiceId]);
        Database::table('payment_operations')->insert([
            'id' => Ids::new(), 'payment_id' => (string) $row[0]['payment_id'], 'type' => 'refund',
            'amount_minor' => 2000, 'currency' => 'VND', 'idempotency_key' => 'refund-op-show',
            'state' => 'succeeded', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $created = $this->controller->createCreditMemo(
            new CreateCreditMemoRequest($this->raw(['amount_minor' => 2000, 'reason' => 'Late delivery'])),
            $this->raw([], ['idempotency-key' => 'cm-show'], ['id' => $invoiceId]),
        );
        self::assertSame(200, $created->statusCode());
        $memoId = (string) self::data($created)['id'];

        $show = $this->controller->showCreditMemo($this->raw([], [], ['id' => $memoId]));
        self::assertSame(200, $show->statusCode());
        self::assertSame(2000, (int) self::data($show)['amount_minor']);

        $missing = $this->controller->showCreditMemo($this->raw([], [], ['id' => 'cm-nope']));
        self::assertSame(404, $missing->statusCode());
        self::assertStringContainsString('Credit memo not found', (string) $missing->payload()['message']);
    }

    // ------------------------------------------------------------ gap top-up (clover-11)

    public function testShowInvoiceWithoutIdReturns422(): void
    {
        $response = $this->controller->showInvoice($this->raw());
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Missing route param: id', (string) $response->payload()['message']);
    }

    public function testShowInvoiceEvidenceWithoutIdReturns422(): void
    {
        $response = $this->controller->showInvoiceEvidence($this->raw());
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Missing route param: id', (string) $response->payload()['message']);
    }

    public function testIssueInvoiceWithoutIdempotencyKeyReturns422(): void
    {
        $invoiceId = $this->seedInvoice();
        $response = $this->controller->issueInvoice($this->raw([], [], ['id' => $invoiceId]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $response->payload()['message']);
    }

    public function testShowCreditMemoWithoutIdReturns422(): void
    {
        $response = $this->controller->showCreditMemo($this->raw());
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Missing route param: id', (string) $response->payload()['message']);
    }
}
