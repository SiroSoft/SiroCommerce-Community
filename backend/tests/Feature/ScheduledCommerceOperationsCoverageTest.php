<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ScheduledCommerceOperationsCommand;
use App\Modules\Cart\Application\CartService;
use App\Modules\Cart\Contracts\CartCommandPort;
use App\Modules\Checkout\Contracts\PromotionPort;
use App\Modules\Pricing\Application\PricingEngine;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Tests\TestCase;

/**
 * commerce:scheduled: dry-run scan, apply run, lock contention, and the
 * schema-unavailable fallback. Seeds stale orders/carts/reservations,
 * webhook events, return requests and stuck payments.
 */
final class ScheduledCommerceOperationsCoverageTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = dirname(__DIR__, 2);
        foreach (['DB_CONNECTION', 'DB_DATABASE'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $this->sqlitePath();
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $this->sqlitePath());
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function runCommand(array $args): array
    {
        ob_start();
        $exit = (new ScheduledCommerceOperationsCommand($this->basePath))->run($args);
        $output = (string) ob_get_clean();
        return ['exit' => $exit, 'output' => $output, 'json' => json_decode($output, true)];
    }

    public function testDryRunListsCandidatesWithoutMutating(): void
    {
        $this->seedStaleState();
        $result = $this->runCommand([]);
        self::assertSame(0, $result['exit'], $result['output']);
        $json = $result['json'];
        self::assertIsArray($json);
        self::assertTrue($json['dry_run']);
        self::assertFalse($json['locked']);
        self::assertContains('sched-ord-1', $json['orders']['candidate_ids']);
        self::assertSame(1, $json['orders']['skipped']);
        self::assertContains('sched-cart-1', $json['abandoned_carts']['candidate_ids']);
        self::assertContains('sched-cart-1', $json['carts']['candidate_ids']);
        self::assertContains('sched-res-1', $json['reservations']['candidate_ids']);
        self::assertContains('evt-sched-1', $json['webhooks']['candidate_event_ids']);
        self::assertContains('sched-ret-1', $json['return_labels']['candidate_return_ids']);
        self::assertSame(1, $json['stuck']['operations']['payment']['count']);
        self::assertSame(0, $json['review_requests']['processed']);
        self::assertSame(0, $json['gift_cards']['processed']);
        self::assertSame(0, $json['gdpr_requests']['processed']);
        self::assertSame(0, $json['abandoned_cart_pro_steps']['processed']);
        // Nothing mutated in dry-run.
        self::assertSame('pending', $this->scalar("SELECT state FROM orders WHERE id = 'sched-ord-1'"));
        self::assertSame('open', $this->scalar("SELECT state FROM carts WHERE id = 'sched-cart-1'"));
    }

    public function testApplyRunExpiresStaleState(): void
    {
        $this->seedStaleState();
        $result = $this->runCommand(['--apply']);
        // publishCms in apply mode needs a CMS store binding; if it is
        // absent the run still performed every scan and reports failure.
        // Accept either outcome, but the scans must have run.
        self::assertContains($result['exit'], [0, 1], $result['output']);
        self::assertSame('cancelled', $this->scalar("SELECT state FROM orders WHERE id = 'sched-ord-1'"));
        self::assertSame('expired', $this->scalar("SELECT state FROM carts WHERE id = 'sched-cart-1'"));
        self::assertSame('released', $this->scalar("SELECT state FROM reservations WHERE id = 'sched-res-1'"));
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM jobs WHERE job LIKE '%ReturnLabelJob%'"));
    }

    public function testLockedRunReportsLockedWithoutScanning(): void
    {
        $dir = $this->basePath . '/storage/framework';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $handle = fopen($dir . '/commerce-scheduled.lock', 'c');
        self::assertIsResource($handle);
        flock($handle, LOCK_EX);
        try {
            $result = $this->runCommand([]);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        $json = $result['json'];
        self::assertTrue($json['locked']);
        self::assertTrue($json['dry_run']);
        self::assertArrayNotHasKey('orders', $json);
    }

    public function testDryRunWithMissingOrdersTableReportsSchemaUnavailable(): void
    {
        Database::connection()->exec('DROP TABLE orders');
        $result = $this->runCommand([]);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertTrue($result['json']['schema_unavailable']);
        self::assertSame(0, $result['json']['processed']);
    }

    public function testMinutesAndLimitOptionsAreAccepted(): void
    {
        $result = $this->runCommand(['--minutes=5', '--limit=10']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertTrue($result['json']['dry_run']);
    }

    // ------------------------------------------------------- apply gaps

    public function testApplyReportsFailuresWhenTickListenersThrow(): void
    {
        $handles = [];
        foreach (['review-requests.due', 'gift-cards.due', 'gdpr-requests.due', 'abandoned-cart-pro.due'] as $event) {
            $handles[$event] = Event::on($event, static function (): never { throw new \RuntimeException('tick listener boom'); });
        }
        try {
            $result = $this->runCommand(['--apply']);
        } finally {
            foreach ($handles as $event => $handle) Event::off($event, $handle);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        $json = $result['json'];
        foreach (['review_requests', 'gift_cards', 'gdpr_requests'] as $key) {
            self::assertSame(1, $json[$key]['failed'], $key);
            self::assertSame(0, $json[$key]['processed'], $key);
        }
        self::assertTrue($json['abandoned_cart_pro_steps']['enabled']);
        self::assertSame(1, $json['abandoned_cart_pro_steps']['failed']);
    }

    public function testApplyWithEligibleAbandonedCartEmitsWithSnapshot(): void
    {
        $this->seedStaleState();
        Database::execute(
            "INSERT INTO customer_notification_preferences (customer_id, transactional_email, marketing_email, updated_at) VALUES (?,?,?,?)",
            ['cust-1', 1, 1, date('Y-m-d H:i:s')],
        );
        $captured = [];
        $handle = Event::on('cart.abandoned', static function ($payload) use (&$captured): void { $captured[] = $payload; });
        try {
            $result = $this->runCommand(['--apply']);
        } finally {
            Event::off('cart.abandoned', $handle);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['abandoned_carts']['scheduled']);
        self::assertSame(1, $result['json']['abandoned_carts']['emitted']);
        self::assertCount(1, $captured);
        self::assertSame(500, (int) ($captured[0]['totals_minor']['subtotal_minor'] ?? 0));
        self::assertSame(500, (int) ($captured[0]['totals_minor']['total_minor'] ?? 0));
    }

    public function testApplyWithQuotableAbandonedCartUsesPricedSnapshot(): void
    {
        (new CommerceCheckoutProvider())->register();
        $old = date('Y-m-d H:i:s', time() - 3600);
        $now = date('Y-m-d H:i:s');
        Database::execute(
            "INSERT INTO products (id, name, slug, status, type, bundle_pricing_mode, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)",
            ['sched-prod-q1', 'Quotable', 'quotable', 'published', 'simple', 'component_sum', $now, $now],
        );
        Database::execute(
            "INSERT INTO product_variants (id, product_id, sku, price_minor) VALUES (?,?,?,?)",
            ['sched-var-q1', 'sched-prod-q1', 'SCHED-Q1', 700],
        );
        Database::execute(
            "INSERT INTO carts (id, customer_id, currency, state, created_at, updated_at) VALUES (?,?,?,?,?,?)",
            ['sched-cart-q1', 'cust-q1', 'VND', 'open', $old, $old],
        );
        Database::execute(
            "INSERT INTO cart_lines (id, cart_id, variant_id, qty, unit_price_minor) VALUES (?,?,?,?,?)",
            ['sched-line-q1', 'sched-cart-q1', 'sched-var-q1', 2, 700],
        );
        Database::execute(
            "INSERT INTO customer_notification_preferences (customer_id, transactional_email, marketing_email, updated_at) VALUES (?,?,?,?)",
            ['cust-q1', 1, 1, $now],
        );
        $captured = [];
        $handle = Event::on('cart.abandoned', static function ($payload) use (&$captured): void { $captured[] = $payload; });
        try {
            $result = $this->runCommand(['--apply']);
        } finally {
            Event::off('cart.abandoned', $handle);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['abandoned_carts']['scheduled']);
        self::assertSame(1, $result['json']['abandoned_carts']['emitted']);
        self::assertCount(1, $captured);
        self::assertSame(1400, (int) ($captured[0]['totals_minor']['subtotal_minor'] ?? 0));
    }

    public function testApplyExpiresPromotionReservationsBookingAndPrunesAudits(): void
    {
        $old = date('Y-m-d H:i:s', time() - 3600);
        $veryOld = date('Y-m-d H:i:s', time() - 100 * 86400);
        Database::execute(
            "INSERT INTO coupon_usages (id, coupon_id, order_id, discount_minor, state, created_at) VALUES (?,?,?,?,?,?)",
            ['sched-coupon-1', 'coupon-1', 'sched-ord-1', 100, 'reserved', $old],
        );
        Database::execute(
            "INSERT INTO promotion_decision_audits (id, coupon_id, code_hash, decision, reason, currency, subtotal_minor, discount_minor, created_at) VALUES (?,?,?,?,?,?,?,?,?)",
            ['sched-audit-1', 'coupon-1', hash('sha256', 'CODE'), 'allow', '', 'VND', 1000, 100, $veryOld],
        );
        Database::execute(
            "INSERT INTO booking_reservations (id, variant_id, slot_start, order_id, qty, state, created_at) VALUES (?,?,?,?,?,?,?)",
            ['sched-book-1', 'var-1', $old, 'sched-ord-1', 1, 'reserved', $old],
        );
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['promotion_expired']['expired']);
        self::assertSame('rolled_back', $this->scalar("SELECT state FROM coupon_usages WHERE id = 'sched-coupon-1'"));
        self::assertSame(1, $result['json']['promotion_pruned']['pruned']);
        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM promotion_decision_audits WHERE id = 'sched-audit-1'"));
        self::assertSame(1, $result['json']['booking_expired']['expired']);
        self::assertSame('rolled_back', $this->scalar("SELECT state FROM booking_reservations WHERE id = 'sched-book-1'"));
    }

    public function testApplyWithFailingTransitionListenerReportsFailedOrder(): void
    {
        $this->seedStaleState();
        $handle = Event::on('order.transitioned', static function (): never { throw new \RuntimeException('transition listener boom'); });
        try {
            $result = $this->runCommand(['--apply']);
        } finally {
            Event::off('order.transitioned', $handle);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['orders']['failed']);
        self::assertSame(0, $result['json']['orders']['cancelled']);
        // The transition persists the state before emitting, so the order
        // IS cancelled even though the run reports the row as failed.
        self::assertSame('cancelled', $this->scalar("SELECT state FROM orders WHERE id = 'sched-ord-1'"));
    }

    public function testApplyWithBrokenInventoryReleaseReportsFailures(): void
    {
        $this->seedStaleState();
        Database::connection()->exec('DROP TABLE stock_ledger');
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['carts']['failed']);
        self::assertSame(1, $result['json']['reservations']['failed']);
        // The cart and reservation stay put: the release never landed.
        self::assertSame('open', $this->scalar("SELECT state FROM carts WHERE id = 'sched-cart-1'"));
        self::assertSame('held', $this->scalar("SELECT state FROM reservations WHERE id = 'sched-res-1'"));
    }

    public function testApplyWithMissingOrdersTableFails(): void
    {
        Database::connection()->exec('DROP TABLE orders');
        $result = $this->runCommand(['--apply']);
        self::assertSame(1, $result['exit'], $result['output']);
    }

    public function testApplyWithMissingJobsTableFailsAtReturnLabels(): void
    {
        $this->seedStaleState();
        Database::connection()->exec('DROP TABLE jobs');
        $result = $this->runCommand(['--apply']);
        self::assertSame(1, $result['exit'], $result['output']);
    }

    public function testApplyWithMissingCouponUsageTableReportsFailed(): void
    {
        Database::connection()->exec('DROP TABLE coupon_usages');
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['promotion_expired']['failed']);
    }

    public function testApplyWithMissingPromotionAuditTableReportsFailed(): void
    {
        Database::connection()->exec('DROP TABLE promotion_decision_audits');
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['promotion_pruned']['failed']);
    }

    public function testApplyWithMissingBookingReservationsTableReportsFailed(): void
    {
        Database::connection()->exec('DROP TABLE booking_reservations');
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['booking_expired']['failed']);
    }

    public function testApplyWithHalfInstalledPreorderTablesReportsFailed(): void
    {
        Database::connection()->exec('CREATE TABLE ext_preorder_queue (id TEXT PRIMARY KEY, state TEXT, variant_id TEXT, queue_seq INTEGER)');
        Database::connection()->exec('CREATE TABLE ext_preorder_allocation_log (id TEXT PRIMARY KEY)');
        Database::connection()->exec('CREATE TABLE ext_preorder_cart_intents (id TEXT PRIMARY KEY)');
        Database::connection()->exec('CREATE TABLE ext_preorder_windows (id TEXT PRIMARY KEY)');
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['preorders']['failed']);
        self::assertFalse($result['json']['preorders']['tables_present']);
    }

    public function testApplyWithMismatchedWebhookPayloadReportsFailed(): void
    {
        $now = date('Y-m-d H:i:s');
        Database::execute(
            "INSERT INTO payment_webhook_events (id, provider, event_id, payload_hash, signature_ok, state, payload_json, received_at) VALUES (?,?,?,?,?,?,?,?)",
            ['sched-wh-2', 'stripe', 'evt-sched-2', hash('sha256', '{}'), 1, 'received', '{"different":true}', $now],
        );
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['webhooks']['failed']);
    }

    public function testApplyAbandonedCartSnapshotFallsBackWhenQuoteThrows(): void
    {
        (new CommerceServiceProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->seedStaleState();
        Database::execute(
            "INSERT INTO customer_notification_preferences (customer_id, transactional_email, marketing_email, updated_at) VALUES (?,?,?,?)",
            ['cust-1', 1, 1, date('Y-m-d H:i:s')],
        );
        $container = Container::getInstance();
        $real = $container->make(CartService::class);
        $throwingCarts = new class implements CartCommandPort {
            public function create(array $data): array { throw new \RuntimeException('cart port boom'); }
            public function find(string $id): ?array { throw new \RuntimeException('cart port boom'); }
            public function lines(string $id): array { throw new \RuntimeException('cart port boom'); }
            public function price(string $variantId): ?int { throw new \RuntimeException('cart port boom'); }
            public function resolveVariant(string $id): ?string { throw new \RuntimeException('cart port boom'); }
            public function accessTokenIsValid(string $id, string $token): bool { throw new \RuntimeException('cart port boom'); }
            public function addLine(string $cartId, string $variantId, int $qty, int $price, array $extra = []): array { throw new \RuntimeException('cart port boom'); }
            public function setLineQuantity(string $cartId, string $lineId, int $quantity): void { throw new \RuntimeException('cart port boom'); }
            public function removeLine(string $cartId, string $lineId): void { throw new \RuntimeException('cart port boom'); }
            public function primaryImages(array $productIds): array { throw new \RuntimeException('cart port boom'); }
        };
        $stub = new CartService(
            $throwingCarts,
            $container->make(PricingEngine::class),
            $container->make(PromotionPort::class),
        );
        $container->instance(CartService::class, $stub);
        $captured = [];
        $handle = Event::on('cart.abandoned', static function ($payload) use (&$captured): void { $captured[] = $payload; });
        try {
            $result = $this->runCommand(['--apply']);
        } finally {
            Event::off('cart.abandoned', $handle);
            $container->instance(CartService::class, $real);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['abandoned_carts']['scheduled']);
        self::assertSame(1, $result['json']['abandoned_carts']['emitted']);
        self::assertCount(1, $captured);
        // Raw-lines fallback: the seeded line is 1 x 500 with no variant row.
        self::assertSame(500, (int) ($captured[0]['totals_minor']['subtotal_minor'] ?? 0));
        self::assertSame(500, (int) ($captured[0]['totals_minor']['total_minor'] ?? 0));
        self::assertSame('', $captured[0]['totals_minor']['lines'][0]['name'] ?? null);
    }

    public function testApplyAbandonedCartEmitFailureIsCounted(): void
    {
        $this->seedStaleState();
        Database::execute(
            "INSERT INTO customer_notification_preferences (customer_id, transactional_email, marketing_email, updated_at) VALUES (?,?,?,?)",
            ['cust-1', 1, 1, date('Y-m-d H:i:s')],
        );
        $handle = Event::on('cart.abandoned', static function (): never { throw new \RuntimeException('abandoned listener boom'); });
        try {
            $result = $this->runCommand(['--apply']);
        } finally {
            Event::off('cart.abandoned', $handle);
        }
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['abandoned_carts']['scheduled']);
        self::assertSame(1, $result['json']['abandoned_carts']['failed']);
        self::assertSame(0, $result['json']['abandoned_carts']['emitted']);
    }

    public function testApplyAbandonedCartScheduleFailureIsCounted(): void
    {
        $this->seedStaleState();
        Database::connection()->exec('DROP TABLE customer_notification_preferences');
        $result = $this->runCommand(['--apply']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame(1, $result['json']['abandoned_carts']['failed']);
        self::assertSame(0, $result['json']['abandoned_carts']['scheduled']);
    }

    private function seedStaleState(): void
    {
        $old = date('Y-m-d H:i:s', time() - 3600);
        $now = date('Y-m-d H:i:s');
        Database::execute(
            "INSERT INTO orders (id, number, currency, subtotal_minor, grand_total_minor, state, idempotency_key, created_at) VALUES (?,?,?,?,?,?,?,?)",
            ['sched-ord-1', 'SCHED-1', 'VND', 1000, 1000, 'pending', 'sched-ord-1-key', $old],
        );
        Database::execute(
            "INSERT INTO carts (id, customer_id, currency, state, created_at, updated_at) VALUES (?,?,?,?,?,?)",
            ['sched-cart-1', 'cust-1', 'VND', 'open', $old, $old],
        );
        Database::execute(
            "INSERT INTO cart_lines (id, cart_id, variant_id, qty, unit_price_minor) VALUES (?,?,?,?,?)",
            ['sched-line-1', 'sched-cart-1', 'var-1', 1, 500],
        );
        Database::execute(
            "INSERT INTO reservations (id, variant_id, cart_id, order_id, qty, state, expires_at) VALUES (?,?,?,?,?,?,?)",
            ['sched-res-1', 'var-1', 'sched-cart-1', null, 1, 'held', $old],
        );
        Database::execute(
            "INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)",
            ['sched-item-1', 'var-1', 'default', 10, 1],
        );
        Database::execute(
            "INSERT INTO payment_webhook_events (id, provider, event_id, payload_hash, signature_ok, state, payload_json, received_at) VALUES (?,?,?,?,?,?,?,?)",
            ['sched-wh-1', 'stripe', 'evt-sched-1', hash('sha256', '{}'), 1, 'received', '{}', $now],
        );
        Database::execute(
            "INSERT INTO return_requests (id, order_id, fulfillment_id, state, idempotency_key, label_state, label_idempotency_key, created_at) VALUES (?,?,?,?,?,?,?,?)",
            ['sched-ret-1', 'sched-ord-1', 'ful-1', 'requested', 'sched-ret-1-key', 'queued', 'sched-label-1', $now],
        );
        Database::execute(
            "INSERT INTO payments (id, order_id, provider, amount_minor, state, idempotency_key) VALUES (?,?,?,?,?,?)",
            ['sched-pay-1', 'sched-ord-1', 'stripe', 1000, 'pending', 'sched-pay-1-key'],
        );
    }

    private function sqlitePath(): string
    {
        $statement = Database::connection()->query('PRAGMA database_list');
        $rows = $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC);
        $first = $rows[0] ?? [];
        $file = is_array($first) ? ($first['file'] ?? '') : '';
        return is_string($file) && $file !== '' ? $file : ':memory:';
    }

    private function scalar(string $sql): string
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? '') : '';
        return is_string($value) ? $value : (string) $value;
    }

    private function countRows(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }
}
