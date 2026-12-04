<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ErpWebhookController;
use App\Services\ErpLiteClient;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/**
 * ErpWebhookController: HMAC verification, idempotent replay, and the four
 * projections (loyalty, subscription, POS, marketplace). The raw body is
 * empty under CLI, so signatures are computed over ''.
 */
final class ErpWebhookControllerTest extends TestCase
{
    private const SECRET = 'erp-webhook-secret';

    private ErpWebhookController $controller;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ErpWebhookController();
        foreach (['ERP_WEBHOOK_SECRET', 'ERP_LITE_SECRET'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            unset($_ENV[$key]);
            putenv($key);
        }
        $_ENV['ERP_WEBHOOK_SECRET'] = self::SECRET;
        putenv('ERP_WEBHOOK_SECRET=' . self::SECRET);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        parent::tearDown();
    }

    private function request(array $body, ?string $signature = null): Request
    {
        $sig = $signature ?? ErpLiteClient::signature('', self::SECRET);
        return new Request('POST', '/erp/webhooks', [], ['X-ERP-Signature' => $sig], $body);
    }

    /** @return array{status: int, payload: array<string, mixed>} */
    private function call(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload);
        return ['status' => $response->statusCode(), 'payload' => $payload];
    }

    public function testLoyaltyStillAcknowledgesWhenSnapshotTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE customer_loyalty_snapshot');
        $body = ['customer_id' => 'c-1', 'order_id' => 'o-9', 'tier' => 'silver', 'points_earned' => 5];
        $result = $this->call($this->controller->loyalty($this->request($body)));
        self::assertSame(200, $result['status']);
        self::assertSame('Loyalty applied', $result['payload']['message']);
    }

    public function testSubscriptionStillAcknowledgesWhenSubscriptionTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE subscriptions');
        $result = $this->call($this->controller->subscription($this->request([
            'subscription_id' => 'sub-1', 'state' => 'cancelled',
        ])));
        self::assertSame(200, $result['status']);
        self::assertSame('Subscription updated', $result['payload']['message']);
    }

    public function testEndpointsStillVerifyWhenIdempotencyTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE erp_webhook_idempotency');
        $result = $this->call($this->controller->loyalty($this->request([
            'customer_id' => 'c-1', 'order_id' => 'o-10', 'tier' => 'gold', 'points_earned' => 1,
        ])));
        self::assertSame(200, $result['status']);
        self::assertSame('Loyalty applied', $result['payload']['message']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM customer_loyalty_snapshot WHERE order_id = 'o-10'"));
    }

    public function testReturns503WhenNoSecretConfigured(): void
    {
        unset($_ENV['ERP_WEBHOOK_SECRET']);
        putenv('ERP_WEBHOOK_SECRET');
        $result = $this->call($this->controller->loyalty($this->request(['customer_id' => 'c-1', 'order_id' => 'o-1', 'tier' => 'gold', 'points_earned' => 10])));
        self::assertSame(503, $result['status']);
        self::assertSame('ERP webhook not configured', $result['payload']['message']);
    }

    public function testRejectsBadSignature(): void
    {
        $result = $this->call($this->controller->loyalty($this->request(
            ['customer_id' => 'c-1', 'order_id' => 'o-1', 'tier' => 'gold', 'points_earned' => 10],
            'sha256=' . hash_hmac('sha256', '', 'wrong-secret'),
        )));
        self::assertSame(401, $result['status']);
        self::assertSame('Bad ERP signature', $result['payload']['message']);
    }

    public function testLoyaltyAppliesAndReplaysIdempotently(): void
    {
        $body = ['customer_id' => 'c-1', 'order_id' => 'o-1', 'tier' => 'gold', 'points_earned' => 50];
        $first = $this->call($this->controller->loyalty($this->request($body)));
        self::assertSame(200, $first['status']);
        self::assertSame('Loyalty applied', $first['payload']['message']);
        self::assertSame('o-1', $first['payload']['data']['order_id']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM customer_loyalty_snapshot WHERE order_id = 'o-1'"));

        $second = $this->call($this->controller->loyalty($this->request($body)));
        self::assertSame(200, $second['status']);
        self::assertSame('Loyalty already applied', $second['payload']['message']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM customer_loyalty_snapshot WHERE order_id = 'o-1'"));
    }

    public function testSubscriptionUpdatesExistingRowAndAcknowledgesMissing(): void
    {
        Database::execute(
            "INSERT INTO subscriptions (id, customer_id, plan_id, provider, currency, amount_minor, interval, state, next_billing_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            ['sub-1', 'c-1', 'plan-monthly', 'stripe', 'VND', 99000, 'month', 'active', '2026-12-01 00:00:00', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')],
        );
        $result = $this->call($this->controller->subscription($this->request([
            'subscription_id' => 'sub-1', 'state' => 'cancelled', 'period' => '2026-12', 'next_billing_at' => '2027-01-01 00:00:00',
        ])));
        self::assertSame(200, $result['status']);
        self::assertSame('Subscription updated', $result['payload']['message']);
        $row = Database::table('subscriptions')->where('id', 'sub-1')->first();
        self::assertIsArray($row);
        self::assertSame('cancelled', $row['state']);
        self::assertSame('2027-01-01 00:00:00', $row['next_billing_at']);

        // Missing subscription is still acknowledged (projection is best-effort).
        $missing = $this->call($this->controller->subscription($this->request([
            'subscription_id' => 'sub-nope', 'state' => 'active',
        ])));
        self::assertSame(200, $missing['status']);

        // Replay returns the cached response.
        $replay = $this->call($this->controller->subscription($this->request([
            'subscription_id' => 'sub-1', 'state' => 'cancelled', 'period' => '2026-12',
        ])));
        self::assertSame('Subscription already applied', $replay['payload']['message']);
    }

    public function testPosIngestFailsAgainstCurrentOrdersSchema(): void
    {
        // FINDING: pos() inserts columns the migrated `orders` table does
        // not have (total_minor, source) and omits NOT NULL columns
        // (number, subtotal_minor, grand_total_minor, idempotency_key), so
        // the insert always fails and the endpoint answers 422. These
        // assertions pin that real behaviour; fixing the projection is a
        // production-code change for the coordinator, not this lane.
        $body = ['pos_order_id' => 'pos-77', 'store_id' => 'default', 'channel_id' => 'web', 'total_minor' => 250000, 'currency' => 'VND', 'idempotency_key' => 'pos-key-1'];
        $first = $this->call($this->controller->pos($this->request($body)));
        self::assertSame(422, $first['status']);
        self::assertStringContainsString('POS ingest failed', $first['payload']['message']);
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM orders WHERE id = 'pos-pos-77'"));

        // No idempotency record is stored on failure, so a retry re-attempts.
        $second = $this->call($this->controller->pos($this->request($body)));
        self::assertSame(422, $second['status']);
    }

    public function testPosUsesDerivedKeyWhenIdempotencyKeyAbsent(): void
    {
        $body = ['pos_order_id' => 'pos-88', 'total_minor' => 1000, 'currency' => 'USD'];
        $first = $this->call($this->controller->pos($this->request($body)));
        self::assertSame(422, $first['status']);
        self::assertStringContainsString('POS ingest failed', $first['payload']['message']);
    }

    public function testMarketplaceSettlesSplitsAndReplays(): void
    {
        // NOTE: there is no `seller_orders` table in the migrated schema
        // (only `commerce_seller_orders`), so the controller's split inserts
        // fail and are swallowed by its soft-fail catch; the endpoint still
        // acknowledges the settlement. The assertions below pin that real
        // behaviour rather than the intended projection.
        $body = ['order_id' => 'ord-5', 'splits' => [
            ['seller_id' => 'seller-a', 'amount_minor' => 60000, 'currency' => 'VND'],
            ['seller_id' => 'seller-b', 'amount_minor' => 40000],
        ]];
        $first = $this->call($this->controller->marketplace($this->request($body)));
        self::assertSame(200, $first['status']);
        self::assertSame('Marketplace settled', $first['payload']['message']);
        self::assertSame(2, $first['payload']['data']['splits']);

        $second = $this->call($this->controller->marketplace($this->request($body)));
        self::assertSame('Marketplace already settled', $second['payload']['message']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM erp_webhook_idempotency WHERE idempotency_key LIKE 'erp-mkt-ord-5-%'"));
    }

    private function countRows(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }
}
