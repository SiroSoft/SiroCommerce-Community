<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\GiftCreditController;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Promotion\Application\GiftCreditService;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * GiftCreditController: issue/index/void/refund-to-credit.
 *
 * Deliberately NOT covered here (see report):
 * - line 70 (void invalid-id guard): Arr::requiredParam() already
 *   throws InvalidArgumentException for a missing/empty/non-string id,
 *   so the guard can never see one.
 * - line 125's 409 arm ('Idempotency key conflicts'): refundToCredit's
 *   InvalidArgumentException messages never contain that string.
 */
final class GiftCreditControllerTest extends TestCase
{
    private GiftCreditController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $container = Container::getInstance();
        $this->controller = new GiftCreditController(
            $container->make(GiftCreditService::class),
            $container->make(OrderAdminService::class),
        );
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    private function req(array $body = [], array $headers = [], array $query = []): Request
    {
        return new Request('POST', '/gift-credits', $query, $headers, $body);
    }

    private function reqWithKey(array $body = [], array $query = []): Request
    {
        return $this->req($body, ['Idempotency-Key' => 'test-key-' . bin2hex(random_bytes(4))], $query);
    }

    /** @param array<string, mixed> $body */
    private function refundReq(array $body, string $orderId, bool $withKey = true, array $extraHeaders = []): Request
    {
        $headers = array_merge([
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'default',
            'X-Locale' => 'en', 'X-Currency' => 'VND',
        ], $extraHeaders);
        if ($withKey) {
            $headers['Idempotency-Key'] = 'test-key-' . bin2hex(random_bytes(4));
        }
        $request = new Request('POST', '/orders/' . $orderId . '/refund-to-credit', [], $headers, $body);
        $request->setParams(['id' => $orderId]);
        return $request;
    }

    private function insertOrder(string $id, ?string $customerId, int $total = 50000, string $state = 'paid'): void
    {
        Database::connection()->prepare('INSERT INTO orders (id, number, customer_id, currency, subtotal_minor, grand_total_minor, state, idempotency_key, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $id, 'ORD-' . $id, $customerId, 'VND', $total, $total, $state, 'key-' . $id, date('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------------ issue

    public function testIssueCreatesCredit(): void
    {
        $response = $this->controller->issue($this->reqWithKey([
            'amount_minor' => 100000, 'currency' => 'VND', 'code' => 'gift-test-1',
            'type' => 'gift', 'owner_customer_id' => 'cust-1',
        ]));
        self::assertSame(201, $response->statusCode(), (string) json_encode($response->payload()));
        $data = $response->payload()['data'];
        self::assertSame('GIFT-TEST-1', $data['code']);
        self::assertSame(100000, $data['amount_minor']);
        self::assertSame(100000, $data['balance_minor']);
        self::assertSame('active', $data['state']);
        self::assertSame('cust-1', $data['owner_customer_id']);
        $rows = Database::select('SELECT code, balance_minor FROM gift_credits WHERE code = ?', ['GIFT-TEST-1']);
        self::assertCount(1, $rows);
        self::assertSame(100000, (int) $rows[0]['balance_minor']);
    }

    public function testIssueRejectsMissingKey(): void
    {
        $response = $this->controller->issue($this->req(['amount_minor' => 1000]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Idempotency-Key', (string) json_encode($response->payload()));
    }

    public function testIssueRejectsInvalidType(): void
    {
        $response = $this->controller->issue($this->reqWithKey(['amount_minor' => 1000, 'type' => 'bogus']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Credit type is invalid', (string) json_encode($response->payload()));
    }

    public function testIssueRejectsTakenCode(): void
    {
        $first = $this->controller->issue($this->reqWithKey(['amount_minor' => 1000, 'code' => 'dup-code-1']));
        self::assertSame(201, $first->statusCode());
        $second = $this->controller->issue($this->reqWithKey(['amount_minor' => 2000, 'code' => 'dup-code-1']));
        self::assertSame(422, $second->statusCode());
        self::assertStringContainsString('Code is taken', (string) json_encode($second->payload()));
    }

    public function testIssueReturns409WhenTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE gift_credits');
        $response = $this->controller->issue($this->reqWithKey(['amount_minor' => 1000, 'code' => 'x-1']));
        self::assertSame(409, $response->statusCode());
    }

    // ------------------------------------------------------------------ index

    public function testIndexListsAndFiltersCredits(): void
    {
        $this->controller->issue($this->reqWithKey(['amount_minor' => 1000, 'code' => 'idx-a', 'owner_customer_id' => 'cust-1']));
        $this->controller->issue($this->reqWithKey(['amount_minor' => 2000, 'code' => 'idx-b', 'type' => 'store_credit', 'owner_customer_id' => 'cust-2']));
        $all = $this->controller->index($this->req());
        self::assertSame(200, $all->statusCode());
        self::assertCount(2, $all->payload()['data']);
        $mine = $this->controller->index($this->req([], [], ['customer_id' => 'cust-1']));
        self::assertCount(1, $mine->payload()['data']);
        self::assertSame('IDX-A', $mine->payload()['data'][0]['code']);
        $credits = $this->controller->index($this->req([], [], ['type' => 'store_credit']));
        self::assertCount(1, $credits->payload()['data']);
        self::assertSame('IDX-B', $credits->payload()['data'][0]['code']);
    }

    // ------------------------------------------------------------------- void

    public function testVoidVoidsCredit(): void
    {
        $issued = $this->controller->issue($this->reqWithKey(['amount_minor' => 5000, 'code' => 'void-me']));
        $id = $issued->payload()['data']['id'];
        $request = $this->reqWithKey();
        $request->setParams(['id' => $id]);
        $response = $this->controller->void($request);
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('voided', $response->payload()['data']['state']);
        $rows = Database::select('SELECT state FROM gift_credits WHERE id = ?', [$id]);
        self::assertSame('voided', $rows[0]['state']);
    }

    public function testVoidRejectsMissingKey(): void
    {
        $issued = $this->controller->issue($this->reqWithKey(['amount_minor' => 5000, 'code' => 'void-key']));
        $request = $this->req();
        $request->setParams(['id' => $issued->payload()['data']['id']]);
        $response = $this->controller->void($request);
        self::assertSame(422, $response->statusCode());
    }

    public function testVoidRejectsUnknownCredit(): void
    {
        $request = $this->reqWithKey();
        $request->setParams(['id' => 'no-such-credit']);
        $response = $this->controller->void($request);
        self::assertSame(404, $response->statusCode());
        self::assertStringContainsString('Credit not found', (string) json_encode($response->payload()));
    }

    public function testVoidRejectsAlreadyVoided(): void
    {
        $issued = $this->controller->issue($this->reqWithKey(['amount_minor' => 5000, 'code' => 'void-twice']));
        $id = $issued->payload()['data']['id'];
        $first = $this->reqWithKey();
        $first->setParams(['id' => $id]);
        self::assertSame(200, $this->controller->void($first)->statusCode());
        $second = $this->reqWithKey();
        $second->setParams(['id' => $id]);
        $response = $this->controller->void($second);
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Only active credit can be voided', (string) json_encode($response->payload()));
    }

    // -------------------------------------------------------- refund to credit

    public function testRefundToCreditRejectsBadScope(): void
    {
        $response = $this->controller->refundToCredit(
            $this->refundReq(['reason' => 'damaged'], 'ord-1', true, ['X-Currency' => 'ZZZ'])
        );
        self::assertSame(400, $response->statusCode());
    }

    public function testRefundToCreditRejectsMissingKey(): void
    {
        $this->insertOrder('ord-2', 'cust-1');
        $response = $this->controller->refundToCredit($this->refundReq(['reason' => 'damaged'], 'ord-2', false));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Idempotency-Key', (string) json_encode($response->payload()));
    }

    public function testRefundToCreditRejectsUnknownOrder(): void
    {
        $response = $this->controller->refundToCredit($this->refundReq(['reason' => 'damaged'], 'ord-missing'));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Order not found', (string) json_encode($response->payload()));
    }

    public function testRefundToCreditRejectsGuestOrder(): void
    {
        $this->insertOrder('ord-3', null);
        $response = $this->controller->refundToCredit($this->refundReq(['reason' => 'damaged'], 'ord-3'));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Only customer orders can refund to credit', (string) json_encode($response->payload()));
    }

    public function testRefundToCreditSucceeds(): void
    {
        $this->insertOrder('ord-4', 'cust-9', 50000, 'paid');
        $response = $this->controller->refundToCredit($this->refundReq(['reason' => 'damaged item'], 'ord-4'));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        $credit = $response->payload()['data']['credit'];
        self::assertSame('store_credit', $credit['type']);
        self::assertSame(50000, $credit['amount_minor']);
        self::assertSame('cust-9', $credit['owner_customer_id']);
        $order = Database::select('SELECT state FROM orders WHERE id = ?', ['ord-4']);
        self::assertSame('refunded', $order[0]['state']);
    }
}
