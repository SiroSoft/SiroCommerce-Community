<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Platform\Infrastructure\B2BAdapter;
use App\Support\Ids;
use Siro\Core\Database;
use Tests\TestCase;

final class B2BAdapterTest extends TestCase
{
    private B2BAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adapter = new B2BAdapter();
    }

    private function seedOrder(int $total = 50000): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'subtotal_minor' => $total,
            'grand_total_minor' => $total, 'idempotency_key' => 'idem-' . uniqid(),
        ]);
        return $id;
    }

    private function seedCompany(): string
    {
        $company = $this->adapter->createCompany(['name' => 'Acme Corp']);
        return (string) $company['id'];
    }

    public function testCreateCompanyRoundTrip(): void
    {
        $company = $this->adapter->createCompany(['name' => 'Acme Corp', 'status' => 'active']);
        self::assertSame('Acme Corp', $company['name']);
        self::assertSame('active', $company['status']);
        self::assertNotEmpty($company['id']);
    }

    public function testAddMemberAndMemberLookup(): void
    {
        $companyId = $this->seedCompany();
        $member = $this->adapter->addMember(['company_id' => $companyId, 'user_id' => 7, 'role' => 'buyer', 'status' => 'active']);
        self::assertSame(7, (int) $member['user_id']);
        $found = $this->adapter->member($companyId, 7);
        self::assertNotNull($found);
        self::assertSame('buyer', $found['role']);
        self::assertNull($this->adapter->member($companyId, 8));
        $this->adapter->addMember(['company_id' => $companyId, 'user_id' => 9, 'role' => 'buyer', 'status' => 'suspended']);
        self::assertNull($this->adapter->member($companyId, 9));
    }

    public function testAddScopeAndScopeLookup(): void
    {
        $companyId = $this->seedCompany();
        $this->adapter->addScope(['company_id' => $companyId, 'scope' => 'order.approve', 'channel_id' => null, 'approval_limit_minor' => 100000, 'active' => 1]);
        $this->adapter->addScope(['company_id' => $companyId, 'scope' => 'quote.approve', 'channel_id' => 'web', 'active' => 1]);
        $scope = $this->adapter->scope($companyId, 'order.approve', null);
        self::assertNotNull($scope);
        self::assertSame(100000, (int) $scope['approval_limit_minor']);
        self::assertNotNull($this->adapter->scope($companyId, 'quote.approve', 'web'));
        self::assertNull($this->adapter->scope($companyId, 'quote.approve', null));
        self::assertNull($this->adapter->scope($companyId, 'missing', null));
    }

    public function testOrderMergedLinkAndOrder(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder(75000);
        Database::table('company_orders')->insert([
            'order_id' => $orderId, 'company_id' => $companyId, 'channel_id' => 'web',
        ]);
        $merged = $this->adapter->order($orderId);
        self::assertNotNull($merged);
        self::assertSame(75000, (int) $merged['grand_total_minor']);
        self::assertSame($companyId, $merged['company_id']);
        self::assertNull($this->adapter->order('ord-nope'));
        Database::table('company_orders')->insert([
            'order_id' => 'ord-ghost', 'company_id' => $companyId, 'channel_id' => null,
        ]);
        self::assertNull($this->adapter->order('ord-ghost'));
    }

    public function testApprovalHappyPathAndReplay(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $first = $this->adapter->approval([
            'company_id' => $companyId, 'order_id' => $orderId, 'user_id' => 7,
            'scope' => 'order.approve', 'status' => 'approved', 'idempotency_key' => 'appr-1',
        ]);
        self::assertSame('approved', $first['status']);
        $second = $this->adapter->approval([
            'company_id' => $companyId, 'order_id' => $orderId, 'user_id' => 7,
            'scope' => 'order.approve', 'status' => 'approved', 'idempotency_key' => 'appr-1',
        ]);
        self::assertSame($first['id'], $second['id']);
        $events = Database::select('SELECT id FROM b2b_audit_events WHERE idempotency_key = ?', ['approval:appr-1']);
        self::assertCount(1, $events);
        self::assertNotNull($this->adapter->approvalByKey('appr-1'));
        self::assertNull($this->adapter->approvalByKey('appr-nope'));
    }

    public function testApprovalUnknownOrderThrows(): void
    {
        $companyId = $this->seedCompany();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('B2B order not found');
        $this->adapter->approval([
            'company_id' => $companyId, 'order_id' => 'ord-nope', 'user_id' => 7,
            'scope' => 'order.approve', 'status' => 'approved', 'idempotency_key' => 'appr-nope-1',
        ]);
    }

    public function testApprovalOverLimitThrows(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder(50000);
        $this->adapter->addScope(['company_id' => $companyId, 'scope' => 'order.approve', 'channel_id' => null, 'approval_limit_minor' => 1000, 'active' => 1]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Order exceeds approval limit');
        $this->adapter->approval([
            'company_id' => $companyId, 'order_id' => $orderId, 'user_id' => 7,
            'scope' => 'order.approve', 'status' => 'approved', 'idempotency_key' => 'appr-over-1',
        ]);
    }

    public function testCreditAccountAndEvidence(): void
    {
        $companyId = $this->seedCompany();
        $account = $this->adapter->creditAccount([
            'company_id' => $companyId, 'currency' => 'VND', 'limit_minor' => 100000,
            'status' => 'active', 'payment_terms_days' => 30, 'evidence_json' => '{"bank":"ACB"}',
        ]);
        self::assertSame(100000, (int) $account['limit_minor']);
        self::assertSame('active', $account['status']);
        $terms = Database::select('SELECT payment_terms_days, evidence_json FROM company_credit_terms WHERE company_id = ?', [$companyId]);
        self::assertSame(30, (int) $terms[0]['payment_terms_days']);
        self::assertSame('{"bank":"ACB"}', $terms[0]['evidence_json']);
        self::assertNotNull($this->adapter->creditAccountForCompany($companyId));
        self::assertNull($this->adapter->creditAccountForCompany('comp-nope'));

        $orderId = $this->seedOrder();
        $this->adapter->reserveCredit($companyId, $orderId, 20000, 'VND', 'res-ev-1');
        $evidence = $this->adapter->creditEvidence($companyId);
        self::assertSame(100000, $evidence['credit_limit_minor']);
        self::assertSame(20000, $evidence['reserved_minor']);
        self::assertSame(80000, $evidence['available_balance_minor']);
        self::assertSame(30, $evidence['payment_terms_days']);
        self::assertSame('active', $evidence['status']);
    }

    public function testCreditEvidenceWithoutAccountThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Company credit account not found');
        $this->adapter->creditEvidence('comp-nope');
    }

    public function testContractLifecycle(): void
    {
        $companyId = $this->seedCompany();
        $contract = $this->adapter->contract([
            'company_id' => $companyId, 'contract_number' => 'CT-001', 'status' => 'pending',
            'credit_limit_minor' => 50000, 'currency' => 'VND',
        ]);
        self::assertSame('CT-001', $contract['contract_number']);
        $contractId = (string) $contract['id'];
        self::assertNotNull($this->adapter->contractById($contractId));
        self::assertNull($this->adapter->contractById('ct-nope'));

        $approval = $this->adapter->contractApproval([
            'contract_id' => $contractId, 'company_id' => $companyId, 'user_id' => 7,
            'status' => 'approved', 'idempotency_key' => 'ct-appr-1',
        ]);
        self::assertSame('approved', $approval['status']);
        self::assertNotNull($this->adapter->contractApprovalByKey('ct-appr-1'));
        self::assertNull($this->adapter->contractApprovalByKey('ct-nope'));

        $activated = $this->adapter->activateContract($contractId, ['status' => 'active']);
        self::assertSame('active', $activated['status']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('B2B contract not found');
        $this->adapter->activateContract('ct-nope', ['status' => 'active']);
    }

    public function testWorkflowTransitionFlow(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        self::assertNull($this->adapter->transitionByKey('wf-nope'));

        $first = $this->adapter->transitionOrder([
            'order_id' => $orderId, 'company_id' => $companyId, 'from_state' => 'draft',
            'to_state' => 'submitted', 'user_id' => 7, 'idempotency_key' => 'wf-1',
        ]);
        self::assertSame('submitted', $first['to_state']);
        // workflow() itself is broken (see below); read the row directly.
        $row = Database::select('SELECT state, submitted_by FROM company_order_workflows WHERE order_id = ?', [$orderId]);
        self::assertSame('submitted', $row[0]['state']);
        self::assertSame(7, (int) $row[0]['submitted_by']);

        $replay = $this->adapter->transitionOrder([
            'order_id' => $orderId, 'company_id' => $companyId, 'from_state' => 'draft',
            'to_state' => 'submitted', 'user_id' => 7, 'idempotency_key' => 'wf-1',
        ]);
        self::assertSame($first['id'], $replay['id']);
        self::assertNotNull($this->adapter->transitionByKey('wf-1'));

        // PRODUCTION BUG (verified 3 Dec 2026): company_order_workflows
        // has no `id` column (its PK is order_id) but CompanyOrderWorkflow
        // leaves Model::$primaryKey = 'id', so every find() throws
        // "no such column: id". workflow() can never return a row, and
        // any second real transition fails the same way. Pinned as-is.
        try {
            $this->adapter->workflow($orderId);
            self::fail('workflow() should throw on the missing id column');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no such column: id', $e->getMessage());
        }
        try {
            $this->adapter->transitionOrder([
                'order_id' => $orderId, 'company_id' => $companyId, 'from_state' => 'submitted',
                'to_state' => 'approved', 'user_id' => 8, 'idempotency_key' => 'wf-2',
            ]);
            self::fail('transitionOrder() should throw on the missing id column');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no such column: id', $e->getMessage());
        }
        $row = Database::select('SELECT state, submitted_by FROM company_order_workflows WHERE order_id = ?', [$orderId]);
        self::assertSame('submitted', $row[0]['state']);
        self::assertSame(7, (int) $row[0]['submitted_by']);
    }

    public function testTransitionOrderWrongFromStateThrows(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('B2B workflow state changed');
        $this->adapter->transitionOrder([
            'order_id' => $orderId, 'company_id' => $companyId, 'from_state' => 'submitted',
            'to_state' => 'approved', 'user_id' => 7, 'idempotency_key' => 'wf-bad-1',
        ]);
    }

    public function testReserveCreditGuards(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Credit reservation amount must be positive');
        $this->adapter->reserveCredit($companyId, $orderId, 0, 'VND', 'res-zero');
    }

    public function testReserveCreditRequiresActiveAccount(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Company credit is not active');
        $this->adapter->reserveCredit($companyId, $orderId, 1000, 'VND', 'res-noacct');
    }

    public function testReserveCreditGuardsAndReplay(): void
    {
        $companyId = $this->seedCompany();
        $this->adapter->creditAccount([
            'company_id' => $companyId, 'currency' => 'VND', 'limit_minor' => 50000, 'status' => 'active',
        ]);
        $orderId = $this->seedOrder();

        $first = $this->adapter->reserveCredit($companyId, $orderId, 10000, 'VND', 'res-1');
        self::assertSame('reserved', $first['state']);
        self::assertSame(10000, (int) $first['amount_minor']);

        // Replay by key returns the same reservation.
        $byKey = $this->adapter->reserveCredit($companyId, $orderId, 10000, 'VND', 'res-1');
        self::assertSame($first['id'], $byKey['id']);

        // Replay by order while still reserved returns it too.
        $byOrder = $this->adapter->reserveCredit($companyId, $orderId, 5000, 'VND', 'res-2');
        self::assertSame($first['id'], $byOrder['id']);

        // Currency mismatch and insufficient credit are checked before the
        // order replay only when there is no live reservation; use a fresh
        // order for those guards.
        $orderId2 = $this->seedOrder();
        try {
            $this->adapter->reserveCredit($companyId, $orderId2, 1000, 'USD', 'res-usd');
            self::fail('Expected currency mismatch');
        } catch (\RuntimeException $e) {
            self::assertSame('Credit currency mismatch', $e->getMessage());
        }
        try {
            $this->adapter->reserveCredit($companyId, $orderId2, 999999, 'VND', 'res-big');
            self::fail('Expected insufficient credit');
        } catch (\RuntimeException $e) {
            self::assertSame('Insufficient company credit', $e->getMessage());
        }
    }

    public function testReserveCreditReleasedOrderThrows(): void
    {
        $companyId = $this->seedCompany();
        $this->adapter->creditAccount([
            'company_id' => $companyId, 'currency' => 'VND', 'limit_minor' => 50000, 'status' => 'active',
        ]);
        $orderId = $this->seedOrder();
        $this->adapter->reserveCredit($companyId, $orderId, 5000, 'VND', 'res-rel-1');
        $released = $this->adapter->releaseCredit($orderId, 'rel-1');
        self::assertSame('released', $released['state']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Credit reservation has been released');
        $this->adapter->reserveCredit($companyId, $orderId, 5000, 'VND', 'res-rel-2');
    }

    public function testReleaseCreditWithoutReservation(): void
    {
        $orderId = $this->seedOrder();
        $result = $this->adapter->releaseCredit($orderId, 'rel-none');
        self::assertSame('released', $result['state']);
        self::assertSame($orderId, $result['order_id']);
    }

    public function testReleaseCreditTwiceIsIdempotent(): void
    {
        $companyId = $this->seedCompany();
        $this->adapter->creditAccount([
            'company_id' => $companyId, 'currency' => 'VND', 'limit_minor' => 50000, 'status' => 'active',
        ]);
        $orderId = $this->seedOrder();
        $this->adapter->reserveCredit($companyId, $orderId, 5000, 'VND', 'res-twice-1');
        self::assertSame('released', $this->adapter->releaseCredit($orderId, 'rel-a')['state']);
        self::assertSame('released', $this->adapter->releaseCredit($orderId, 'rel-b')['state']);
    }

    public function testCreateQuoteHappyPathAndReplay(): void
    {
        $companyId = $this->seedCompany();
        $this->adapter->addMember(['company_id' => $companyId, 'user_id' => 7, 'role' => 'buyer', 'status' => 'active']);
        $catalogId = Ids::new();
        Database::table('company_catalogs')->insert([
            'id' => $catalogId, 'company_id' => $companyId, 'code' => 'MAIN', 'name' => 'Main',
            'currency' => 'VND', 'state' => 'active', 'scope' => 'company',
        ]);
        Database::table('company_catalog_items')->insert([
            'id' => Ids::new(), 'catalog_id' => $catalogId, 'variant_id' => 'var-1', 'minimum_qty' => 1,
        ]);
        Database::table('company_negotiated_prices')->insert([
            'id' => Ids::new(), 'company_id' => $companyId, 'variant_id' => 'var-1', 'currency' => 'VND',
            'unit_price_minor' => 40000, 'minimum_qty' => 1, 'state' => 'active', 'evidence_json' => '{}',
        ]);
        $first = $this->adapter->createQuote([
            'company_id' => $companyId, 'currency' => 'VND', 'user_id' => 7,
            'idempotency_key' => 'quote-1',
            'lines' => [['variant_id' => 'var-1', 'qty' => 2]],
        ]);
        self::assertSame('draft', $first['state']);
        self::assertSame(80000, (int) $first['total_minor']);
        self::assertSame('negotiated', $first['lines'][0]['pricing_source']);
        // Replay by key returns the stored quote evidence.
        $second = $this->adapter->createQuote([
            'company_id' => $companyId, 'currency' => 'VND', 'user_id' => 7,
            'idempotency_key' => 'quote-1',
            'lines' => [['variant_id' => 'var-1', 'qty' => 2]],
        ]);
        self::assertSame($first['id'], $second['id']);
    }
}
