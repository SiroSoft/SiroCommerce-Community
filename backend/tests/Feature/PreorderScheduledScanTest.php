<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ScheduledCommerceOperationsCommand;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderLine;
use App\Modules\Preorder\Application\PreorderQueueSequence;
use App\Modules\Preorder\Application\PreorderScheduledScan;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Database;
use Siro\Core\DB\Blueprint;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Schema;
use Tests\TestCase;

/**
 * W0-5e — preorder scheduled scan (SPEC-pre-order §7; RV-22/RV-23).
 *
 * The plugin tables do not exist in core yet, so the test builds the
 * frozen SPEC §4 tables itself with Schema::create (the C3 lane owns the
 * real migrations; this scaffolding only proves the platform scan against
 * the frozen column names). A store without the plugin is covered by
 * testScanIsNoopWithoutPluginTables.
 */
final class PreorderScheduledScanTest extends TestCase
{
    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mailer::reset();
        $this->sent = [];
        $sent = &$this->sent;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
        $this->createPluginTables();
        (new CartRepository())->createVariant(['id' => 'v-scan-1', 'product_id' => 'p-scan-1', 'sku' => 'SCAN-001', 'price_minor' => 20000]);
    }

    protected function tearDown(): void
    {
        Mailer::reset();
        parent::tearDown();
    }

    private function createPluginTables(): void
    {
        foreach (['ext_preorder_queue', 'ext_preorder_allocation_log', 'ext_preorder_cart_intents', 'ext_preorder_windows', 'ext_preorder_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        // Minimal window table: the healing scan's nextQueueSeq() locks the
        // variant's window row, so the window table is part of the scan's
        // tables-present guard.
        Schema::create('ext_preorder_windows', function (Blueprint $t): void {
            $t->string('id', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('product_id', 26);
            $t->string('variant_id', 26);
            $t->date('expected_date')->nullable();
            $t->string('status', 32)->default('open');
            $t->integer('version')->default(1);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'variant_id']);
        });
        Schema::create('ext_preorder_queue', function (Blueprint $t): void {
            $t->string('id', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('order_id', 32);
            $t->string('order_line_id', 26);
            $t->string('product_id', 26)->nullable();
            $t->string('variant_id', 26);
            $t->string('customer_id', 26)->nullable();
            $t->string('guest_email')->nullable();
            $t->integer('qty');
            $t->integer('qty_allocated')->default(0);
            $t->bigint('queue_seq');
            $t->date('expected_date_at_order')->nullable();
            $t->date('expected_date_current')->nullable();
            $t->string('state', 32)->default('queued');
            $t->datetime('allocated_at')->nullable();
            $t->datetime('fulfilled_at')->nullable();
            $t->datetime('cancelled_at')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'order_id', 'order_line_id']);
            $t->unique(['store_id', 'channel_id', 'variant_id', 'queue_seq']);
            $t->index(['store_id', 'channel_id', 'variant_id', 'state', 'queue_seq']);
        });
        Schema::create('ext_preorder_allocation_log', function (Blueprint $t): void {
            $t->string('id', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('queue_id', 32);
            $t->string('order_id', 32);
            $t->string('variant_id', 26);
            $t->integer('qty');
            $t->string('action', 32);
            $t->string('run_id', 32);
            $t->integer('stock_before');
            $t->integer('stock_after');
            $t->string('actor')->nullable();
            $t->string('reason')->nullable();
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'variant_id', 'created_at']);
        });
        Schema::create('ext_preorder_cart_intents', function (Blueprint $t): void {
            $t->string('id', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('cart_id', 32);
            $t->string('variant_id', 26);
            $t->integer('qty');
            $t->string('window_id', 32);
            $t->date('expected_date_at_add')->nullable();
            $t->datetime('created_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'cart_id', 'variant_id']);
            $t->index('cart_id');
        });
    }

    /** @return array{order_id: string, line_id: string} */
    private function createPreorderOrder(string $suffix, int $qty, string $guestEmail = 'buyer@example.com', ?string $customerId = null): array
    {
        $orderId = Ids::new();
        Order::create([
            'id' => $orderId,
            'number' => 'ORD-SCAN-' . $suffix,
            'customer_id' => $customerId,
            'guest_email' => $guestEmail,
            'currency' => 'VND',
            'subtotal_minor' => 20000 * $qty,
            'grand_total_minor' => 20000 * $qty,
            'state' => 'awaiting_payment',
            'idempotency_key' => 'scan-key-' . $suffix,
            'store_id' => 'default',
            'channel_id' => 'web',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $lineId = Ids::new();
        OrderLine::create([
            'id' => $lineId,
            'order_id' => $orderId,
            'variant_id' => 'v-scan-1',
            'sku' => 'SCAN-001',
            'name' => 'Scan Widget',
            'qty' => $qty,
            'unit_price_minor' => 20000,
            'is_preorder' => 1,
        ]);
        return ['order_id' => $orderId, 'line_id' => $lineId];
    }

    private function createQueueRow(string $orderId, string $lineId, int $queueSeq, int $qty, string $guestEmail = 'buyer@example.com', ?string $customerId = null): string
    {
        $id = Ids::new();
        Database::table('ext_preorder_queue')->insert([
            'id' => $id,
            'store_id' => 'default',
            'channel_id' => 'web',
            'order_id' => $orderId,
            'order_line_id' => $lineId,
            'product_id' => 'p-scan-1',
            'variant_id' => 'v-scan-1',
            'customer_id' => $customerId,
            'guest_email' => $guestEmail,
            'qty' => $qty,
            'qty_allocated' => 0,
            'queue_seq' => $queueSeq,
            'expected_date_at_order' => null,
            'expected_date_current' => null,
            'state' => 'queued',
            'allocated_at' => null,
            'fulfilled_at' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    public function testScanIsNoopWithoutPluginTables(): void
    {
        Schema::dropIfExists('ext_preorder_queue');
        Schema::dropIfExists('ext_preorder_allocation_log');
        Schema::dropIfExists('ext_preorder_cart_intents');
        Schema::dropIfExists('ext_preorder_windows');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertFalse($result['tables_present']);
        self::assertSame(0, $result['processed']);
        self::assertSame(0, $result['allocated']);
        self::assertSame(0, $result['healed']);
        self::assertSame(0, $result['failed']);
    }

    public function testAvailableQtySumsActiveSourcesWithPerSourceClamp(): void
    {
        $scan = new PreorderScheduledScan();
        self::assertSame(0, $scan->availableQty('v-scan-1'));
        (new InventoryRepository())->setOnHand('v-scan-1', 3, 'test', 'default');
        (new InventoryRepository())->setOnHand('v-scan-1', 2, 'test', 'warehouse-1');
        self::assertSame(5, $scan->availableQty('v-scan-1'));
        // A source whose reserved exceeds its on_hand contributes 0, never
        // a negative that eats the other source's stock (RV-22 clamp).
        Database::table('inventory_items')->where('variant_id', 'v-scan-1')->where('source_id', 'warehouse-1')->update(['reserved' => 4]);
        self::assertSame(3, $scan->availableQty('v-scan-1'));
    }

    public function testAllocationIsStrictFifoWholeLineOnly(): void
    {
        $a = $this->createPreorderOrder('a', 2);
        $b = $this->createPreorderOrder('b', 1);
        $this->createQueueRow($a['order_id'], $a['line_id'], 1, 2);
        $this->createQueueRow($b['order_id'], $b['line_id'], 2, 1);
        (new InventoryRepository())->setOnHand('v-scan-1', 2, 'test');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertTrue($result['tables_present']);
        self::assertSame(1, $result['allocated']);
        // B no longer fits the remaining 0, so the FIFO walk stops at B and
        // logs one skip row for it (head-of-line blocking, D3).
        self::assertSame(1, $result['blocked']);
        self::assertSame(1, $result['skipped']);
        self::assertSame(1, $result['processed']);
        self::assertSame('allocated', Database::table('ext_preorder_queue')->where('order_id', $a['order_id'])->first()['state'] ?? null);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $b['order_id'])->first()['state'] ?? null);
        // One auto log row for A, one skip log row for B; the ready mail
        // went to A only.
        self::assertSame(1, Database::table('ext_preorder_allocation_log')->where('action', 'auto')->count());
        self::assertSame(1, Database::table('ext_preorder_allocation_log')->where('action', 'skip')->count());
        self::assertCount(1, $this->sent);
        self::assertSame('buyer@example.com', $this->sent[0]['to'] ?? null);
        self::assertStringContainsString('allocated and being prepared', (string) ($this->sent[0]['body'] ?? ''));
    }

    public function testHeadOfLineBlockingLogsSkipAndAllocatesNothing(): void
    {
        $a = $this->createPreorderOrder('a', 5);
        $b = $this->createPreorderOrder('b', 1);
        $this->createQueueRow($a['order_id'], $a['line_id'], 1, 5);
        $this->createQueueRow($b['order_id'], $b['line_id'], 2, 1);
        (new InventoryRepository())->setOnHand('v-scan-1', 3, 'test');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $result['allocated']);
        self::assertSame(1, $result['blocked']);
        self::assertSame(1, $result['skipped']);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $a['order_id'])->first()['state'] ?? null);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $b['order_id'])->first()['state'] ?? null);
        $skip = Database::table('ext_preorder_allocation_log')->where('action', 'skip')->first();
        self::assertIsArray($skip);
        self::assertSame(3, (int) ($skip['stock_before'] ?? -1));
        self::assertSame(3, (int) ($skip['stock_after'] ?? -1));
        self::assertCount(0, $this->sent);
    }

    public function testHealingCreatesMissingQueueRowExactlyOnce(): void
    {
        $order = $this->createPreorderOrder('heal', 2);
        $first = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(1, $first['healed']);
        self::assertSame(1, $first['processed']);
        $row = Database::table('ext_preorder_queue')->where('order_id', $order['order_id'])->first();
        self::assertIsArray($row);
        self::assertSame(1, (int) ($row['queue_seq'] ?? 0));
        self::assertSame('queued', $row['state'] ?? null);
        // Second run: idempotent, still one row, nothing healed.
        $second = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $second['healed']);
        self::assertSame(1, Database::table('ext_preorder_queue')->where('order_id', $order['order_id'])->count());
        // The healed row takes the next sequence after existing rows.
        $order2 = $this->createPreorderOrder('heal2', 1);
        $this->createQueueRow($order2['order_id'], $order2['line_id'], 2, 1);
        $order3 = $this->createPreorderOrder('heal3', 1);
        (new PreorderScheduledScan())->scan(100, false);
        $row3 = Database::table('ext_preorder_queue')->where('order_id', $order3['order_id'])->first();
        self::assertIsArray($row3);
        self::assertSame(3, (int) ($row3['queue_seq'] ?? 0));
    }

    public function testNextQueueSeqIsMaxPlusOnePerVariant(): void
    {
        $order = $this->createPreorderOrder('seq', 1);
        $this->createQueueRow($order['order_id'], $order['line_id'], 1, 1);
        self::assertSame(2, PreorderQueueSequence::next('default', 'web', 'v-scan-1'));
        self::assertSame(1, PreorderQueueSequence::next('default', 'web', 'v-other-variant'));
    }

    public function testIntentSweepDeletesOnlyNonOpenCartIntents(): void
    {
        $open = (new CartRepository())->createCart(['id' => Ids::new(), 'customer_id' => null, 'currency' => 'VND', 'state' => 'open', 'expires_at' => date('Y-m-d H:i:s', time() + 3600)]);
        $converted = (new CartRepository())->createCart(['id' => Ids::new(), 'customer_id' => null, 'currency' => 'VND', 'state' => 'converted', 'expires_at' => date('Y-m-d H:i:s', time() + 3600)]);
        $intent = static function (string $cartId): void {
            Database::table('ext_preorder_cart_intents')->insert([
                'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web', 'cart_id' => $cartId,
                'variant_id' => 'v-scan-1', 'qty' => 1, 'window_id' => 'w-1',
                'expected_date_at_add' => null, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        };
        $intent((string) $open['id']);
        $intent((string) $converted['id']);
        $intent('missing-cart-id');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(2, $result['intents_swept']);
        self::assertSame(1, Database::table('ext_preorder_cart_intents')->count());
        self::assertSame(1, Database::table('ext_preorder_cart_intents')->where('cart_id', (string) $open['id'])->count());
    }

    public function testDryRunCountsWithoutWriting(): void
    {
        $a = $this->createPreorderOrder('dry', 1);
        $this->createQueueRow($a['order_id'], $a['line_id'], 1, 1);
        (new InventoryRepository())->setOnHand('v-scan-1', 5, 'test');
        $result = (new PreorderScheduledScan())->scan(100, true);
        self::assertSame(0, $result['processed']);
        self::assertSame(1, $result['allocated']);
        self::assertSame(1, $result['skipped']);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $a['order_id'])->first()['state'] ?? null);
        self::assertSame(0, Database::table('ext_preorder_allocation_log')->count());
        self::assertCount(0, $this->sent);
    }

    public function testDisabledScopeIsNotAllocated(): void
    {
        Schema::create('ext_preorder_settings', function (Blueprint $t): void {
            $t->string('id', 32);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->integer('enabled')->default(1);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
        });
        Database::table('ext_preorder_settings')->insert([
            'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web', 'enabled' => 0,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $a = $this->createPreorderOrder('off', 1);
        $this->createQueueRow($a['order_id'], $a['line_id'], 1, 1);
        (new InventoryRepository())->setOnHand('v-scan-1', 5, 'test');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $result['allocated']);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $a['order_id'])->first()['state'] ?? null);
    }

    public function testMemberOrderMailResolvesEmailFromCustomerProfile(): void
    {
        $customerId = Ids::new();
        Customer::create(['id' => $customerId, 'email' => 'member@example.com', 'name' => 'Member Name']);
        $order = $this->createPreorderOrder('member', 1, '', $customerId);
        $this->createQueueRow($order['order_id'], $order['line_id'], 1, 1, '', $customerId);
        (new InventoryRepository())->setOnHand('v-scan-1', 5, 'test');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(1, $result['allocated']);
        self::assertSame(0, $result['emails_failed']);
        self::assertCount(1, $this->sent);
        self::assertSame('member@example.com', $this->sent[0]['to'] ?? null);
    }

    public function testUnresolvableCustomerIdFailsMailButStillAllocates(): void
    {
        // No Customer or User row carries 'ghost-id', so resolveCustomerId()
        // throws inside resolveProfileId() and the scan treats the row as
        // having no member account (lines 74-75); with no email anywhere
        // the ready mail fails and emails_failed counts it.
        $order = $this->createPreorderOrder('ghost', 1, '', 'ghost-id');
        $this->createQueueRow($order['order_id'], $order['line_id'], 1, 1, '', 'ghost-id');
        (new InventoryRepository())->setOnHand('v-scan-1', 5, 'test');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(1, $result['allocated']);
        self::assertSame(1, $result['emails_failed']);
        self::assertCount(0, $this->sent);
    }

    public function testAllocateUpdateFailureCountsFailed(): void
    {
        $order = $this->createPreorderOrder('alloc-fail', 1);
        $this->createQueueRow($order['order_id'], $order['line_id'], 1, 1);
        (new InventoryRepository())->setOnHand('v-scan-1', 5, 'test');
        Database::connection()->exec('ALTER TABLE ext_preorder_queue DROP COLUMN qty_allocated');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $result['allocated']);
        self::assertSame(1, $result['failed']);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $order['order_id'])->first()['state'] ?? null);
    }

    public function testHealInsertFailureCountsFailed(): void
    {
        $order = $this->createPreorderOrder('heal-fail', 2);
        Database::connection()->exec('ALTER TABLE ext_preorder_queue DROP COLUMN qty_allocated');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $result['healed']);
        self::assertSame(1, $result['failed']);
        self::assertSame(0, Database::table('ext_preorder_queue')->where('order_id', $order['order_id'])->count());
    }

    public function testSweepDeleteFailureCountsFailed(): void
    {
        $converted = (new CartRepository())->createCart(['id' => Ids::new(), 'customer_id' => null, 'currency' => 'VND', 'state' => 'converted', 'expires_at' => date('Y-m-d H:i:s', time() + 3600)]);
        foreach ([(string) $converted['id'], 'missing-cart-id'] as $cartId) {
            Database::table('ext_preorder_cart_intents')->insert([
                'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web', 'cart_id' => $cartId,
                'variant_id' => 'v-scan-1', 'qty' => 1, 'window_id' => 'w-1',
                'expected_date_at_add' => null, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        Database::connection()->exec(
            "CREATE TRIGGER trg_sweep_block BEFORE DELETE ON ext_preorder_cart_intents "
            . "BEGIN SELECT RAISE(ABORT, 'delete blocked for test'); END"
        );
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $result['intents_swept']);
        self::assertSame(2, $result['failed']);
        self::assertSame(2, Database::table('ext_preorder_cart_intents')->count());
    }

    public function testScopeLookupFailureFailsClosed(): void
    {
        // F-02: if the Extension lookup itself errors, allocation must not
        // proceed (lines 380, 387-388); healing and the intent sweep are
        // unaffected because they do not consult this gate.
        $order = $this->createPreorderOrder('scope-fail', 1);
        $this->createQueueRow($order['order_id'], $order['line_id'], 1, 1);
        (new InventoryRepository())->setOnHand('v-scan-1', 5, 'test');
        Database::connection()->exec('DROP TABLE extensions');
        $result = (new PreorderScheduledScan())->scan(100, false);
        self::assertSame(0, $result['allocated']);
        self::assertSame(0, $result['failed']);
        self::assertSame('queued', Database::table('ext_preorder_queue')->where('order_id', $order['order_id'])->first()['state'] ?? null);
    }

    public function testCommandExposesPreordersKeyWithCadence(): void
    {
        // The command boots the full App, which reconfigures Database from
        // config/database.php (DB_DATABASE) — the test DB would otherwise
        // be replaced by the unmigrated storage/database.sqlite and every
        // scan would land in the dry-run schema_unavailable branch. Point
        // the boot at this test's DB file (same path TestCase::dbFile()
        // builds) for the duration of the run.
        $dbFile = dirname(__DIR__, 2) . '/storage/tests/' . str_replace('\\', '_', static::class) . '_' . md5($this->name() . ':' . getmypid()) . '.db';
        $previous = getenv('DB_DATABASE');
        putenv('DB_DATABASE=' . $dbFile);
        try {
            $command = new ScheduledCommerceOperationsCommand(dirname(__DIR__, 2));
            ob_start();
            $exit = $command->run(['--dry-run', '--limit=1']);
            $output = (string) ob_get_clean();
        } finally {
            if ($previous === false) putenv('DB_DATABASE');
            else putenv('DB_DATABASE=' . $previous);
        }
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('preorders', $decoded);
        $preorders = $decoded['preorders'];
        self::assertIsArray($preorders);
        foreach (['processed', 'skipped', 'failed', 'allocated', 'healed', 'intents_swept', 'blocked', 'emails_failed', 'tables_present'] as $key) {
            self::assertArrayHasKey($key, $preorders, 'preorders result is missing key ' . $key);
        }
        self::assertTrue($preorders['tables_present']);
        // The schedule registers commerce:scheduled --apply every 5 min.
        $schedule = file_get_contents(dirname(__DIR__, 2) . '/routes/schedule.php');
        self::assertIsString($schedule);
        self::assertStringContainsString("->command('commerce:scheduled --apply')", $schedule);
        self::assertStringContainsString("->cron('*/5 * * * *')", $schedule);
    }

    public function testCommandReportsLockedWhenAnotherRunHoldsTheLock(): void
    {
        $lockDir = dirname(__DIR__, 2) . '/storage/framework';
        if (!is_dir($lockDir)) mkdir($lockDir, 0775, true);
        $handle = fopen($lockDir . '/commerce-scheduled.lock', 'c');
        self::assertIsResource($handle);
        try {
            self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            $command = new ScheduledCommerceOperationsCommand(dirname(__DIR__, 2));
            ob_start();
            $exit = $command->run(['--dry-run', '--limit=1']);
            $output = (string) ob_get_clean();
            self::assertSame(0, $exit);
            $decoded = json_decode($output, true);
            self::assertIsArray($decoded);
            self::assertTrue($decoded['locked'] ?? false);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
