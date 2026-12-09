<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\Order;
use App\Modules\Finance\Application\AdminFinancialReconciliationService;
use App\Support\CommerceScope;
use App\Support\Ids;
use Tests\TestCase;

/** Reconciliation math for AdminFinancialReconciliationService::list(). */
final class AdminFinancialReconciliationServiceTest extends TestCase
{
    private CommerceScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scope = new CommerceScope('default', 'web', 'vi', 'VND');
    }

    /** @return array{order_id: string, invoice_id: string} */
    private function invoice(int $amount, string $evidenceJson = '', string $suffix = ''): array
    {
        $orderId = Ids::new();
        Order::create([
            'id' => $orderId, 'number' => 'ORD-REC-' . $suffix, 'currency' => 'VND',
            'subtotal_minor' => $amount, 'grand_total_minor' => $amount, 'state' => 'pending',
            'idempotency_key' => 'rec-key-' . $suffix, 'store_id' => 'default', 'channel_id' => 'web',
        ]);
        $invoiceId = Ids::new();
        Invoice::create([
            'id' => $invoiceId, 'number' => 'INV-' . $suffix, 'order_id' => $orderId,
            'payment_id' => Ids::new(),
            'state' => 'issued', 'currency' => 'VND', 'minor_unit' => 2,
            'amount_minor' => $amount, 'evidence_json' => $evidenceJson,
            'idempotency_key' => 'inv-key-' . $suffix,
        ]);
        return ['order_id' => $orderId, 'invoice_id' => $invoiceId];
    }

    private function memo(string $invoiceId, string $orderId, int $amount, string $state, string $suffix): void
    {
        CreditMemo::create([
            'id' => Ids::new(), 'number' => 'CM-' . $suffix, 'invoice_id' => $invoiceId,
            'order_id' => $orderId, 'payment_id' => Ids::new(), 'refund_id' => Ids::new(),
            'state' => $state, 'currency' => 'VND', 'minor_unit' => 2,
            // credit_memos.evidence_json is NOT NULL (migration
            // 20260920000014); empty string = no evidence, same convention as
            // the invoice() helper above. Production CreditMemoManager always
            // passes real evidence JSON, so this is test-fixture-only.
            'evidence_json' => '',
            'amount_minor' => $amount, 'idempotency_key' => 'cm-key-' . $suffix,
        ]);
    }

    public function testOpenInvoiceWithNoMemos(): void
    {
        $ids = $this->invoice(10000, '', 'open');
        $result = (new AdminFinancialReconciliationService())->list($this->scope, 1, 10);
        self::assertSame(1, $result['meta']['total']);
        $row = $result['data'][0];
        self::assertSame($ids['invoice_id'], $row['invoice_id']);
        self::assertSame(10000, $row['amount_minor']);
        self::assertSame(0, $row['credited_minor']);
        self::assertSame('open', $row['reconciliation']);
        self::assertFalse($row['evidence_available']);
    }

    public function testBalancedAndOverCredited(): void
    {
        $balanced = $this->invoice(10000, '{"pdf":"x"}', 'bal');
        $this->memo($balanced['invoice_id'], $balanced['order_id'], 6000, 'issued', 'bal-1');
        $this->memo($balanced['invoice_id'], $balanced['order_id'], 4000, 'pending', 'bal-2');
        $over = $this->invoice(5000, '', 'over');
        $this->memo($over['invoice_id'], $over['order_id'], 6000, 'issued', 'over-1');
        // A voided memo must not count toward the credited total.
        $this->memo($over['invoice_id'], $over['order_id'], 99999, 'voided', 'over-2');

        $result = (new AdminFinancialReconciliationService())->list($this->scope, 1, 10);
        self::assertSame(2, $result['meta']['total']);
        $byId = [];
        foreach ($result['data'] as $row) $byId[$row['invoice_id']] = $row;
        self::assertSame('balanced', $byId[$balanced['invoice_id']]['reconciliation']);
        self::assertSame(10000, $byId[$balanced['invoice_id']]['credited_minor']);
        self::assertTrue($byId[$balanced['invoice_id']]['evidence_available']);
        self::assertSame('over_credited', $byId[$over['invoice_id']]['reconciliation']);
        self::assertSame(6000, $byId[$over['invoice_id']]['credited_minor']);
    }

    public function testPaginationAndScopeFiltering(): void
    {
        $a = $this->invoice(1000, '', 'pg-a');
        $b = $this->invoice(2000, '', 'pg-b');
        $otherOrderId = Ids::new();
        Order::create([
            'id' => $otherOrderId, 'number' => 'ORD-REC-other', 'currency' => 'VND',
            'subtotal_minor' => 3000, 'grand_total_minor' => 3000, 'state' => 'pending',
            'idempotency_key' => 'rec-key-other', 'store_id' => 'other-store', 'channel_id' => 'web',
        ]);
        Invoice::create([
            'id' => Ids::new(), 'number' => 'INV-other', 'order_id' => $otherOrderId,
            'payment_id' => Ids::new(),
            'state' => 'issued', 'currency' => 'VND', 'minor_unit' => 2,
            'amount_minor' => 3000, 'evidence_json' => '', 'idempotency_key' => 'inv-key-other',
        ]);

        $page1 = (new AdminFinancialReconciliationService())->list($this->scope, 1, 1);
        self::assertSame(2, $page1['meta']['total']);
        self::assertSame(2, $page1['meta']['last_page']);
        self::assertCount(1, $page1['data']);
        $page2 = (new AdminFinancialReconciliationService())->list($this->scope, 2, 1);
        self::assertCount(1, $page2['data']);
        self::assertNotSame($page1['data'][0]['invoice_id'], $page2['data'][0]['invoice_id']);
        $ids = [$page1['data'][0]['invoice_id'], $page2['data'][0]['invoice_id']];
        sort($ids);
        $expected = [$a['invoice_id'], $b['invoice_id']];
        sort($expected);
        self::assertSame($expected, $ids);
        // Out-of-range pages clamp to 1; per-page clamps to [1,100].
        self::assertSame(1, (new AdminFinancialReconciliationService())->list($this->scope, 0, 10)['meta']['page']);
    }
}
