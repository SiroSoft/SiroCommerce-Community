<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\B2BController;
use App\Modules\B2B\Application\B2BApprovalService;
use App\Modules\B2B\Application\B2BCommercialService;
use App\Modules\B2B\Application\B2BEnterpriseService;
use App\Modules\B2B\Application\B2BPurchaseOrderService;
use App\Modules\B2B\Application\B2BQuoteService;
use App\Modules\B2B\Application\B2BWorkflowService;
use App\Modules\Platform\Infrastructure\B2BAdapter;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * B2BController — the thin HTTP shell over the six B2B services.
 *
 * NOTE (production finding, verified 3 Dec 2026 — extends the B2BAdapterTest
 * finding): company_order_workflows has no `id` column (its PK is order_id)
 * but CompanyOrderWorkflow leaves Model::$primaryKey = 'id', so
 * B2BAdapter::workflow() throws PDOException "no such column: id" on EVERY
 * call. B2BWorkflowService::transition() calls workflow() before
 * transitionOrder(), so EVERY order transition through the controller fails
 * with 422 "no such column: id" — not just the second one. The happy path
 * is pinned at the adapter level in B2BAdapterTest (direct transitionOrder
 * on a fresh order works once); the controller tests pin the 422 behavior.
 */
final class B2BControllerTest extends TestCase
{
    private B2BAdapter $adapter;
    private B2BController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adapter = new B2BAdapter();
        $this->controller = new B2BController(
            new B2BApprovalService($this->adapter),
            new B2BWorkflowService($this->adapter),
            new B2BEnterpriseService(),
            new B2BQuoteService($this->adapter),
            new B2BCommercialService(),
            new B2BPurchaseOrderService(),
        );
    }

    private function req(array $body = [], array $headers = [], ?array $user = null, array $params = []): Request
    {
        $request = new Request('POST', '/b2b', [], $headers, $body);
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

    private function seedCompany(): string
    {
        $company = $this->adapter->createCompany(['name' => 'Acme Corp']);

        return (string) $company['id'];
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

    /** Link an order to a company (channel web) so approval/workflow can see it. */
    private function linkOrder(string $orderId, string $companyId): void
    {
        Database::table('company_orders')->insert([
            'order_id' => $orderId, 'company_id' => $companyId, 'channel_id' => 'web',
        ]);
    }

    private function seedMember(string $companyId, int $userId, string $role): void
    {
        $this->adapter->addMember(['company_id' => $companyId, 'user_id' => $userId, 'role' => $role, 'status' => 'active']);
    }

    private function seedApproveScope(string $companyId, ?int $limit = 100000): void
    {
        $this->adapter->addScope(['company_id' => $companyId, 'scope' => 'order.approve', 'channel_id' => null, 'approval_limit_minor' => $limit, 'active' => 1]);
    }

    private function seedCredit(string $companyId, int $limit = 100000): void
    {
        $this->adapter->creditAccount([
            'company_id' => $companyId, 'currency' => 'VND', 'limit_minor' => $limit,
            'status' => 'active', 'payment_terms_days' => 30, 'evidence_json' => '{}',
        ]);
    }

    /** Catalog + item + negotiated price so a quote can price var-1 at 40000. */
    private function seedQuotePricing(string $companyId): void
    {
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
    }

    // ---------------------------------------------------------------- company

    public function testCreateCompanyReturns201(): void
    {
        $response = $this->controller->createCompany($this->req(['name' => 'Acme Corp', 'status' => 'active']));
        self::assertSame(201, $response->statusCode());
        $data = self::data($response);
        self::assertSame('Acme Corp', $data['name']);
        self::assertSame('active', $data['status']);
        self::assertNotEmpty($data['id']);
    }

    public function testAddMemberHappyAndInvalidRole(): void
    {
        $companyId = $this->seedCompany();
        $response = $this->controller->addMember($this->req(
            ['user_id' => 7, 'role' => 'buyer'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $response->statusCode());
        self::assertSame(7, (int) self::data($response)['user_id']);

        $bad = $this->controller->addMember($this->req(
            ['user_id' => 8, 'role' => 'boss'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(422, $bad->statusCode());
        self::assertStringContainsString('Invalid company member role', (string) $bad->payload()['message']);
    }

    public function testAddScopeHappy(): void
    {
        $companyId = $this->seedCompany();
        $response = $this->controller->addScope($this->req(
            ['scope' => 'order.approve', 'approval_limit_minor' => 100000, 'active' => 1],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $response->statusCode());
        $data = self::data($response);
        self::assertSame('order.approve', $data['scope']);
        self::assertSame(100000, (int) $data['approval_limit_minor']);
    }

    // --------------------------------------------------------------- approval

    public function testApproveHappyAndReplay(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->linkOrder($orderId, $companyId);
        $this->seedMember($companyId, 8, 'approver');
        $this->seedApproveScope($companyId);

        $request = $this->req([], ['Idempotency-Key' => 'appr-1'], ['id' => 8], ['id' => $orderId]);
        $response = $this->controller->approve($request);
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertSame('approved', $data['status']);

        $replay = $this->controller->approve($this->req([], ['Idempotency-Key' => 'appr-1'], ['id' => 8], ['id' => $orderId]));
        self::assertSame(200, $replay->statusCode());
        self::assertSame($data['id'], self::data($replay)['id']);
    }

    public function testApproveUnknownOrderIs404AndNonApproverIs403(): void
    {
        $companyId = $this->seedCompany();
        $this->seedMember($companyId, 7, 'buyer');

        $missing = $this->controller->approve($this->req([], ['Idempotency-Key' => 'appr-x'], ['id' => 8], ['id' => 'ord-nope']));
        self::assertSame(404, $missing->statusCode());

        $orderId = $this->seedOrder();
        $this->linkOrder($orderId, $companyId);
        $this->seedApproveScope($companyId);
        $buyer = $this->controller->approve($this->req([], ['Idempotency-Key' => 'appr-y'], ['id' => 7], ['id' => $orderId]));
        self::assertSame(403, $buyer->statusCode());
        self::assertStringContainsString('cannot approve', (string) $buyer->payload()['message']);
    }

    public function testApproveOverLimitIs403(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder(200000);
        $this->linkOrder($orderId, $companyId);
        $this->seedMember($companyId, 8, 'approver');
        $this->seedApproveScope($companyId, 100000);

        $response = $this->controller->approve($this->req([], ['Idempotency-Key' => 'appr-z'], ['id' => 8], ['id' => $orderId]));
        self::assertSame(403, $response->statusCode());
        self::assertStringContainsString('exceeds approval limit', (string) $response->payload()['message']);
    }

    // --------------------------------------------------------- credit + terms

    public function testCreateCreditAccountHappyAndBadCurrency(): void
    {
        $companyId = $this->seedCompany();
        $response = $this->controller->createCreditAccount($this->req(
            ['limit_minor' => 100000, 'currency' => 'VND', 'payment_terms_days' => 30],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $response->statusCode());
        self::assertSame(100000, (int) self::data($response)['limit_minor']);
        self::assertSame('active', self::data($response)['status']);

        $bad = $this->controller->createCreditAccount($this->req(
            ['limit_minor' => 100, 'currency' => 'xx'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(422, $bad->statusCode());
        self::assertStringContainsString('Credit currency is invalid', (string) $bad->payload()['message']);
    }

    public function testCreditHappyNonMember403AndMissingAccount404(): void
    {
        $companyId = $this->seedCompany();
        $this->seedMember($companyId, 7, 'buyer');
        $this->seedCredit($companyId);

        $ok = $this->controller->credit($this->req([], [], ['id' => 7], ['id' => $companyId]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame(100000, (int) self::data($ok)['credit_limit_minor']);
        self::assertSame(100000, (int) self::data($ok)['available_balance_minor']);

        $outsider = $this->controller->credit($this->req([], [], ['id' => 99], ['id' => $companyId]));
        self::assertSame(403, $outsider->statusCode());

        // Platform admin bypasses the membership check.
        $admin = $this->controller->credit($this->req([], [], ['id' => 99, 'role' => 'admin'], ['id' => $companyId]));
        self::assertSame(200, $admin->statusCode());

        // Membership is checked before the account lookup, so the 404 case
        // needs a member of the second company.
        $secondCompany = $this->seedCompany();
        $this->seedMember($secondCompany, 7, 'buyer');
        $noAccount = $this->controller->credit($this->req([], [], ['id' => 7], ['id' => $secondCompany]));
        self::assertSame(404, $noAccount->statusCode());
        self::assertStringContainsString('Company credit account not found', (string) $noAccount->payload()['message']);
    }

    public function testTermsHappy(): void
    {
        $companyId = $this->seedCompany();
        $response = $this->controller->terms($this->req(
            ['currency' => 'VND', 'minimum_order_minor' => 10000, 'minimum_order_qty' => 2, 'credit_limit_minor' => 500000],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $response->statusCode());
        $data = self::data($response);
        self::assertSame('VND', $data['currency']);
        self::assertSame(10000, (int) $data['minimum_order_minor']);
    }

    // -------------------------------------------------------------- contracts

    public function testCreateContractAndApproveContract(): void
    {
        $companyId = $this->seedCompany();
        $this->seedMember($companyId, 8, 'approver');
        $this->adapter->addScope(['company_id' => $companyId, 'scope' => 'contract.approve', 'channel_id' => null, 'active' => 1]);

        $created = $this->controller->createContract($this->req(
            ['contract_number' => 'CTR-1', 'currency' => 'VND', 'credit_limit_minor' => 500000],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $created->statusCode());
        $contractId = (string) self::data($created)['id'];
        self::assertSame('pending', self::data($created)['status']);

        $approved = $this->controller->approveContract($this->req(
            [],
            ['Idempotency-Key' => 'ctr-appr-1'],
            ['id' => 8],
            ['id' => $contractId],
        ));
        self::assertSame(200, $approved->statusCode());
        self::assertSame('approved', self::data($approved)['status']);
        $row = Database::select('SELECT status FROM company_contracts WHERE id = ?', [$contractId]);
        self::assertSame('active', $row[0]['status']);

        $missing = $this->controller->approveContract($this->req([], ['Idempotency-Key' => 'ctr-x'], ['id' => 8], ['id' => 'ctr-nope']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testCreateContractWithoutNumberThrowsValidationException(): void
    {
        // The controller validates before its try/catch, so a missing
        // contract_number bubbles as ValidationException, not a 422.
        $this->expectException(ValidationException::class);
        $companyId = $this->seedCompany();
        $this->controller->createContract($this->req(['currency' => 'VND'], [], null, ['id' => $companyId]));
    }

    // --------------------------------------------------------------- workflow

    public function testTransitionSubmitFailsOnWorkflowPrimaryKeyBug(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->linkOrder($orderId, $companyId);
        $this->seedMember($companyId, 7, 'buyer');
        $this->seedCredit($companyId);

        // PRODUCTION BUG (verified 3 Dec 2026): B2BWorkflowService calls
        // B2BAdapter::workflow() before transitionOrder(), and workflow()
        // always throws "no such column: id" (see the class docblock), so
        // no order transition can succeed through the controller. The
        // controller maps the PDOException (a RuntimeException) to 422.
        $response = $this->controller->transition($this->req(
            ['state' => 'submit'],
            ['Idempotency-Key' => 'wf-ctl-1'],
            ['id' => 7],
            ['id' => $orderId],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('no such column: id', (string) $response->payload()['message']);
        $rows = Database::select('SELECT state FROM company_order_workflows WHERE order_id = ?', [$orderId]);
        self::assertSame([], $rows);
    }

    public function testTransitionUnknownOrderIs404AndInvalidStateIs422(): void
    {
        $missing = $this->controller->transition($this->req(
            ['state' => 'submit'],
            ['Idempotency-Key' => 'wf-x'],
            ['id' => 7],
            ['id' => 'ord-nope'],
        ));
        self::assertSame(404, $missing->statusCode());

        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->linkOrder($orderId, $companyId);
        $this->seedMember($companyId, 7, 'buyer');
        $bad = $this->controller->transition($this->req(
            ['state' => 'explode'],
            ['Idempotency-Key' => 'wf-y'],
            ['id' => 7],
            ['id' => $orderId],
        ));
        self::assertSame(422, $bad->statusCode());
        self::assertStringContainsString('Invalid B2B order transition', (string) $bad->payload()['message']);
    }

    public function testDraftAndRejectEndpointsHitTheSameWorkflowBug(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->linkOrder($orderId, $companyId);
        $this->seedMember($companyId, 7, 'buyer');

        // workflow() throws before the allowed-transition check is reached,
        // so even the illegal reject-from-draft surfaces as the PDO error.
        $draft = $this->controller->draft($this->req([], ['Idempotency-Key' => 'wf-draft-1'], ['id' => 7], ['id' => $orderId]));
        self::assertSame(422, $draft->statusCode());
        self::assertStringContainsString('no such column: id', (string) $draft->payload()['message']);

        $reject = $this->controller->reject($this->req([], ['Idempotency-Key' => 'wf-rej-1'], ['id' => 7], ['id' => $orderId]));
        self::assertSame(422, $reject->statusCode());
        self::assertStringContainsString('no such column: id', (string) $reject->payload()['message']);
    }

    public function testSubmitEndpointHitsTheSameWorkflowBugAndApproveEndpointMissingOrder(): void
    {
        $companyId = $this->seedCompany();
        $orderId = $this->seedOrder();
        $this->linkOrder($orderId, $companyId);
        $this->seedMember($companyId, 7, 'buyer');
        $this->seedCredit($companyId);

        $submit = $this->controller->submit($this->req([], ['Idempotency-Key' => 'wf-sub-1'], ['id' => 7], ['id' => $orderId]));
        self::assertSame(422, $submit->statusCode());
        self::assertStringContainsString('no such column: id', (string) $submit->payload()['message']);

        // Missing-order check runs before workflow(), so it still maps to 404.
        $missing = $this->controller->approveForCompany($this->req([], ['Idempotency-Key' => 'wf-app-x'], ['id' => 8], ['id' => 'ord-nope']));
        self::assertSame(404, $missing->statusCode());
    }

    // --------------------------------------------------------------- commercial

    public function testCreateGroupAndRolePolicy(): void
    {
        $companyId = $this->seedCompany();
        $group = $this->controller->createGroup($this->req(
            ['code' => 'WHOLESALE', 'name' => 'Wholesale buyers'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $group->statusCode());
        self::assertSame('WHOLESALE', self::data($group)['code']);

        $policy = $this->controller->rolePolicy($this->req(
            ['approval_limit_minor' => 250000, 'can_purchase' => true],
            [],
            null,
            ['id' => $companyId, 'role' => 'buyer'],
        ));
        self::assertSame(201, $policy->statusCode());
        self::assertSame('buyer', self::data($policy)['role']);
        self::assertSame(250000, (int) self::data($policy)['approval_limit_minor']);

        $bad = $this->controller->createGroup($this->req(['code' => 'X'], [], null, ['id' => 'comp-nope']));
        self::assertSame(422, $bad->statusCode());
    }

    public function testPriceListAndPriceTier(): void
    {
        $companyId = $this->seedCompany();
        $list = $this->controller->priceList($this->req(
            ['code' => 'VIP', 'name' => 'VIP prices', 'currency' => 'VND'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $list->statusCode());
        $listId = (string) self::data($list)['id'];

        $tier = $this->controller->priceTier($this->req(
            ['variant_id' => 'var-1', 'minimum_qty' => 5, 'unit_price_minor' => 35000],
            [],
            null,
            ['id' => $listId],
        ));
        self::assertSame(201, $tier->statusCode());
        self::assertSame(35000, (int) self::data($tier)['unit_price_minor']);

        $missing = $this->controller->priceTier($this->req(
            ['variant_id' => 'var-1', 'minimum_qty' => 1, 'unit_price_minor' => 100],
            [],
            null,
            ['id' => 'list-nope'],
        ));
        self::assertSame(422, $missing->statusCode());
    }

    public function testValidateBulkHappyAndNonMember403(): void
    {
        $companyId = $this->seedCompany();
        $this->seedMember($companyId, 7, 'buyer');
        $list = $this->controller->priceList($this->req(
            ['code' => 'STD', 'name' => 'Standard', 'currency' => 'VND'],
            [],
            null,
            ['id' => $companyId],
        ));
        $this->controller->priceTier($this->req(
            ['variant_id' => 'var-1', 'minimum_qty' => 1, 'unit_price_minor' => 40000],
            [],
            null,
            ['id' => (string) self::data($list)['id']],
        ));

        $ok = $this->controller->validateBulk($this->req(
            ['lines' => [['variant_id' => 'var-1', 'qty' => 2]]],
            ['Idempotency-Key' => 'bulk-1'],
            ['id' => 7],
            ['id' => $companyId],
        ));
        self::assertSame(200, $ok->statusCode());
        $data = self::data($ok);
        self::assertTrue($data['valid']);
        self::assertSame(80000, (int) $data['total_minor']);

        $outsider = $this->controller->validateBulk($this->req(
            ['lines' => [['variant_id' => 'var-1', 'qty' => 1]]],
            ['Idempotency-Key' => 'bulk-2'],
            ['id' => 99],
            ['id' => $companyId],
        ));
        self::assertSame(403, $outsider->statusCode());

        $noKey = $this->controller->validateBulk($this->req(
            ['lines' => [['variant_id' => 'var-1', 'qty' => 1]]],
            [],
            ['id' => 7],
            ['id' => $companyId],
        ));
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $noKey->payload()['message']);
    }

    // --------------------------------------------------------------- enterprise

    public function testCreateCatalogAddItemAndNegotiatedPrice(): void
    {
        $companyId = $this->seedCompany();
        $catalog = $this->controller->createCatalog($this->req(
            ['code' => 'MAIN', 'name' => 'Main catalog', 'currency' => 'VND', 'scope' => 'company'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $catalog->statusCode());
        $catalogId = (string) self::data($catalog)['id'];

        $item = $this->controller->addCatalogItem($this->req(
            ['variant_id' => 'var-1', 'minimum_qty' => 2],
            [],
            null,
            ['id' => $companyId, 'catalog' => $catalogId],
        ));
        self::assertSame(201, $item->statusCode());
        self::assertSame('var-1', self::data($item)['variant_id']);

        $price = $this->controller->negotiatedPrice($this->req(
            ['variant_id' => 'var-1', 'currency' => 'VND', 'unit_price_minor' => 40000, 'minimum_qty' => 1],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(201, $price->statusCode());
        self::assertSame(40000, (int) self::data($price)['unit_price_minor']);

        // createCatalog does NOT verify the company exists (a catalog for
        // 'comp-nope' would insert fine); the reachable 422 is bad input.
        $badCatalog = $this->controller->createCatalog($this->req(
            ['code' => 'X', 'name' => 'X', 'currency' => 'xx'],
            [],
            null,
            ['id' => $companyId],
        ));
        self::assertSame(422, $badCatalog->statusCode());
        self::assertStringContainsString('Catalog code, name, and currency are required', (string) $badCatalog->payload()['message']);
    }

    // ------------------------------------------------------------------ quote

    private function seedQuote(string $companyId, int $userId = 7): string
    {
        $this->seedMember($companyId, $userId, 'buyer');
        $this->seedQuotePricing($companyId);
        $response = $this->controller->quote($this->req(
            ['currency' => 'VND', 'lines' => [['variant_id' => 'var-1', 'qty' => 2]]],
            ['Idempotency-Key' => 'q-' . uniqid()],
            ['id' => $userId],
            ['id' => $companyId],
        ));
        self::assertSame(201, $response->statusCode());

        return (string) self::data($response)['id'];
    }

    public function testQuoteHappyAndNonMember422(): void
    {
        $companyId = $this->seedCompany();
        $quoteId = $this->seedQuote($companyId);
        // b2b_quotes has no total_minor column; totals live in totals_json.
        $row = Database::select('SELECT state, totals_json FROM b2b_quotes WHERE id = ?', [$quoteId]);
        self::assertSame('draft', $row[0]['state']);
        $totals = json_decode((string) $row[0]['totals_json'], true);
        self::assertIsArray($totals);
        self::assertSame(80000, (int) ($totals['total_minor'] ?? 0));

        $outsider = $this->controller->quote($this->req(
            ['currency' => 'VND', 'lines' => [['variant_id' => 'var-1', 'qty' => 1]]],
            ['Idempotency-Key' => 'q-out'],
            ['id' => 99],
            ['id' => $companyId],
        ));
        self::assertSame(422, $outsider->statusCode());
    }

    public function testQuoteShowAndTransitionSubmit(): void
    {
        $companyId = $this->seedCompany();
        $this->seedCredit($companyId);
        $quoteId = $this->seedQuote($companyId);

        $show = $this->controller->quoteShow($this->req([], [], ['id' => 7], ['id' => $quoteId]));
        self::assertSame(200, $show->statusCode());
        self::assertSame($quoteId, self::data($show)['id']);

        $missing = $this->controller->quoteShow($this->req([], [], ['id' => 7], ['id' => 'q-nope']));
        self::assertSame(404, $missing->statusCode());

        $submit = $this->controller->quoteTransition($this->req(
            [],
            ['Idempotency-Key' => 'qt-sub-1'],
            ['id' => 7],
            ['id' => $quoteId, 'action' => 'submit'],
        ));
        self::assertSame(200, $submit->statusCode());
        self::assertSame('submitted', self::data($submit)['to_state']);
        $row = Database::select('SELECT state FROM b2b_quotes WHERE id = ?', [$quoteId]);
        self::assertSame('submitted', $row[0]['state']);
    }

    public function testQuoteTransitionInvalidActionIs422(): void
    {
        $companyId = $this->seedCompany();
        $quoteId = $this->seedQuote($companyId);
        $bad = $this->controller->quoteTransition($this->req(
            [],
            ['Idempotency-Key' => 'qt-bad-1'],
            ['id' => 7],
            ['id' => $quoteId, 'action' => 'explode'],
        ));
        self::assertSame(422, $bad->statusCode());
        self::assertStringContainsString('Invalid B2B quote transition', (string) $bad->payload()['message']);
    }

    public function testQuoteConvertFullLifecycle(): void
    {
        $companyId = $this->seedCompany();
        $this->seedCredit($companyId);
        $this->seedMember($companyId, 8, 'approver');
        $this->adapter->addScope(['company_id' => $companyId, 'scope' => 'quote.approve', 'channel_id' => null, 'active' => 1]);
        $quoteId = $this->seedQuote($companyId);

        $submit = $this->controller->quoteTransition($this->req([], ['Idempotency-Key' => 'qt-lc-sub'], ['id' => 7], ['id' => $quoteId, 'action' => 'submit']));
        self::assertSame(200, $submit->statusCode());
        $approve = $this->controller->quoteTransition($this->req([], ['Idempotency-Key' => 'qt-lc-app'], ['id' => 8], ['id' => $quoteId, 'action' => 'approve']));
        self::assertSame(200, $approve->statusCode());
        self::assertSame('approved', self::data($approve)['to_state']);
        $accept = $this->controller->quoteTransition($this->req([], ['Idempotency-Key' => 'qt-lc-acc'], ['id' => 7], ['id' => $quoteId, 'action' => 'accept']));
        self::assertSame(200, $accept->statusCode());
        self::assertSame('accepted', self::data($accept)['to_state']);

        $convert = $this->controller->quoteConvert($this->req([], ['Idempotency-Key' => 'qt-lc-conv'], ['id' => 7], ['id' => $quoteId]));
        self::assertSame(200, $convert->statusCode());
        $data = self::data($convert);
        self::assertSame('converted', $data['to_state']);
        self::assertNotEmpty($data['order_id']);
        $order = Database::select('SELECT state, grand_total_minor FROM orders WHERE id = ?', [$data['order_id']]);
        self::assertSame('pending', $order[0]['state']);
        self::assertSame(80000, (int) $order[0]['grand_total_minor']);
    }

    public function testQuoteConvertDraftIs422AndMissingIs404(): void
    {
        $companyId = $this->seedCompany();
        $quoteId = $this->seedQuote($companyId);

        $draft = $this->controller->quoteConvert($this->req([], ['Idempotency-Key' => 'qt-cv-1'], ['id' => 7], ['id' => $quoteId]));
        self::assertSame(422, $draft->statusCode());
        self::assertStringContainsString('Only an accepted quote can be converted', (string) $draft->payload()['message']);

        $missing = $this->controller->quoteConvert($this->req([], ['Idempotency-Key' => 'qt-cv-2'], ['id' => 7], ['id' => 'q-nope']));
        self::assertSame(404, $missing->statusCode());
    }

    // ----------------------------------------------------------- purchase order

    public function testCreatePurchaseOrderAndTransition(): void
    {
        $companyId = $this->seedCompany();
        $this->seedMember($companyId, 7, 'buyer');

        $created = $this->controller->createPurchaseOrder($this->req(
            ['po_number' => 'PO-1', 'currency' => 'VND', 'total_minor' => 50000],
            ['Idempotency-Key' => 'po-1'],
            ['id' => 7],
            ['id' => $companyId],
        ));
        self::assertSame(201, $created->statusCode());
        $poId = (string) self::data($created)['id'];
        self::assertSame('draft', self::data($created)['state']);

        $submit = $this->controller->purchaseOrderTransition($this->req(
            [],
            ['Idempotency-Key' => 'po-tr-1'],
            ['id' => 7],
            ['id' => $poId, 'action' => 'submit'],
        ));
        self::assertSame(200, $submit->statusCode());
        self::assertSame('submitted', self::data($submit)['to_state']);
        $row = Database::select('SELECT state FROM b2b_purchase_orders WHERE id = ?', [$poId]);
        self::assertSame('submitted', $row[0]['state']);

        $bad = $this->controller->purchaseOrderTransition($this->req(
            [],
            ['Idempotency-Key' => 'po-tr-2'],
            ['id' => 7],
            ['id' => $poId, 'action' => 'explode'],
        ));
        self::assertSame(422, $bad->statusCode());
        self::assertStringContainsString('Invalid purchase order transition', (string) $bad->payload()['message']);
    }

    public function testCreatePurchaseOrderNonMemberIs422(): void
    {
        $companyId = $this->seedCompany();
        $response = $this->controller->createPurchaseOrder($this->req(
            ['po_number' => 'PO-9', 'currency' => 'VND', 'total_minor' => 1000],
            ['Idempotency-Key' => 'po-9'],
            ['id' => 99],
            ['id' => $companyId],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('not a company member', (string) $response->payload()['message']);
    }

    public function testPurchaseOrderTransitionMissingIs422(): void
    {
        $response = $this->controller->purchaseOrderTransition($this->req(
            [],
            ['Idempotency-Key' => 'po-miss'],
            ['id' => 7],
            ['id' => 'po-nope', 'action' => 'submit'],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('B2B purchase order not found', (string) $response->payload()['message']);
    }
}
