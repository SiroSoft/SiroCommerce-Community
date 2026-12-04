<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Inventory\Application\StockAlertService;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Database;
use Siro\Core\Mail\MailProvider;
use Tests\TestCase;

/**
 * StockAlertService through its public API: subscribe validation + dup
 * detection, unsubscribe, restock / price-drop firing (incl. mail
 * provider seams), pending listing, and the swallow-and-default
 * helpers when tables are missing.
 */
final class StockAlertServiceTest extends TestCase
{
    private StockAlertService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new StockAlertService();
    }

    protected function tearDown(): void
    {
        Mailer::reset();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- seeds

    private function seedProduct(string $id, int $isPreorder = 0): void
    {
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Product ' . $id, 'slug' => 'product-' . $id,
            'status' => 'published', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'is_preorder' => $isPreorder,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedVariant(string $id, string $productId, int $priceMinor): void
    {
        Database::table('product_variants')->insert([
            'id' => $id, 'product_id' => $productId, 'sku' => 'SKU-' . $id, 'price_minor' => $priceMinor,
        ]);
    }

    private function seedStock(string $variantId, int $onHand, int $reserved = 0): void
    {
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'on_hand' => $onHand,
            'reserved' => $reserved, 'low_threshold' => 0,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function seedAlert(string $productId, ?string $variantId, string $type, array $extra = []): string
    {
        $id = Ids::new();
        Database::table('stock_alerts')->insert(array_merge([
            'id' => $id, 'product_id' => $productId, 'variant_id' => $variantId,
            'email' => 'watcher@example.com', 'customer_id' => null, 'type' => $type,
            'target_price_minor' => null, 'price_at_subscribe_minor' => null,
            'attempts' => 0, 'last_error' => null,
            'unsubscribe_token' => bin2hex(random_bytes(32)), 'state' => 'pending',
            'created_at' => date('Y-m-d H:i:s'), 'notified_at' => null, 'sent_at' => null,
        ], $extra));
        return $id;
    }

    private function useNullMailer(): void
    {
        Mailer::useProvider(new class implements MailProvider {
            public function send(array $mail): bool { return true; }
        });
    }

    // ------------------------------------------------------------ subscribe

    public function testSubscribeValidationErrors(): void
    {
        $this->seedProduct('sa-prod-1');
        $cases = [
            ['', null, 'a@b.com', null, 'back_in_stock', null, 'Product is invalid'],
            ['sa-prod-1', '', 'a@b.com', null, 'back_in_stock', null, 'Variant is invalid'],
            ['sa-prod-1', null, 'a@b.com', null, 'nope', null, 'Type must be back_in_stock|price_drop|preorder'],
            ['sa-prod-1', null, 'not-an-email', null, 'back_in_stock', null, 'Email is invalid'],
            ['sa-prod-1', null, null, null, 'back_in_stock', null, 'Email or sign-in is required'],
            ['sa-prod-1', null, null, '', 'back_in_stock', null, 'Email or sign-in is required'],
            ['sa-prod-1', null, 'a@b.com', null, 'price_drop', null, 'Target price must be between 1 and 2147483647'],
            ['sa-prod-1', null, 'a@b.com', null, 'price_drop', 0, 'Target price must be between 1 and 2147483647'],
            ['sa-prod-1', null, 'a@b.com', null, 'preorder', null, 'Product is not available for preorder'],
        ];
        foreach ($cases as [$product, $variant, $email, $customer, $type, $target, $message]) {
            try {
                $this->service->subscribe($product, $variant, $email, $customer, $type, $target);
                self::fail('Expected InvalidArgumentException: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    public function testSubscribeCreatesAlertWithVariantPrice(): void
    {
        $this->seedProduct('sa-prod-2');
        $this->seedVariant('sa-var-2', 'sa-prod-2', 80000);
        $result = $this->service->subscribe('sa-prod-2', 'sa-var-2', '  Watcher@Example.com ', null);
        self::assertSame('pending', $result['state']);
        self::assertSame('back_in_stock', $result['type']);
        self::assertSame(64, strlen($result['unsubscribe_token']));
        $row = Database::select('SELECT * FROM stock_alerts WHERE id = ?', [$result['id']]);
        self::assertSame('watcher@example.com', $row[0]['email']);
        self::assertSame(80000, (int) $row[0]['price_at_subscribe_minor']);
    }

    public function testSubscribeRejectsDuplicate(): void
    {
        $this->seedProduct('sa-prod-3');
        $this->service->subscribe('sa-prod-3', null, 'dup@example.com', null);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Alert already exists');
        $this->service->subscribe('sa-prod-3', null, 'dup@example.com', null);
    }

    public function testSubscribePriceDropAndPreorder(): void
    {
        $this->seedProduct('sa-prod-4');
        $drop = $this->service->subscribe('sa-prod-4', null, 'drop@example.com', null, 'price_drop', 50000);
        self::assertSame('price_drop', $drop['type']);
        $row = Database::select('SELECT target_price_minor FROM stock_alerts WHERE id = ?', [$drop['id']]);
        self::assertSame(50000, (int) $row[0]['target_price_minor']);

        $this->seedProduct('sa-prod-5', 1);
        $pre = $this->service->subscribe('sa-prod-5', null, 'pre@example.com', null, 'preorder');
        self::assertSame('preorder', $pre['type']);
    }

    public function testSubscribeSaveFailureWhenTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE stock_alerts');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Alert could not be saved');
        $this->service->subscribe('sa-prod-6', null, 'x@example.com', null);
    }

    public function testSubscribeWithMissingVariantTableStillSaves(): void
    {
        $this->seedProduct('sa-prod-7');
        Database::connection()->exec('DROP TABLE product_variants');
        $result = $this->service->subscribe('sa-prod-7', 'sa-var-7', 'x@example.com', null);
        $row = Database::select('SELECT price_at_subscribe_minor FROM stock_alerts WHERE id = ?', [$result['id']]);
        self::assertNull($row[0]['price_at_subscribe_minor']);
    }

    public function testSubscribePreorderWithMissingProductsTableThrows(): void
    {
        Database::connection()->exec('DROP TABLE products');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Product is not available for preorder');
        $this->service->subscribe('sa-prod-8', null, 'x@example.com', null, 'preorder');
    }

    // ---------------------------------------------------------- unsubscribe

    public function testUnsubscribeFlow(): void
    {
        $this->seedProduct('sa-prod-9');
        $result = $this->service->subscribe('sa-prod-9', null, 'unsub@example.com', null);
        self::assertTrue($this->service->unsubscribe($result['unsubscribe_token']));
        self::assertFalse($this->service->unsubscribe($result['unsubscribe_token']));
        self::assertFalse($this->service->unsubscribe('no-such-token'));
        self::assertFalse($this->service->unsubscribe(''));
        self::assertFalse($this->service->unsubscribe(str_repeat('x', 129)));
        self::assertSame('unsubscribed', Database::select('SELECT state FROM stock_alerts WHERE id = ?', [$result['id']])[0]['state']);
    }

    public function testUnsubscribeReturnsFalseWhenTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE stock_alerts');
        self::assertFalse($this->service->unsubscribe('any-token'));
    }

    // ------------------------------------------------------------ restock

    public function testCheckRestockNotifiesAndEmails(): void
    {
        $this->useNullMailer();
        $this->seedProduct('sa-prod-10');
        $this->seedVariant('sa-var-10', 'sa-prod-10', 60000);
        $this->seedStock('sa-var-10', 5);
        // Emailed: address + no customer row (opted in by default).
        $this->seedAlert('sa-prod-10', 'sa-var-10', 'back_in_stock');
        // Notified only: no email address at all.
        $this->seedAlert('sa-prod-10', 'sa-var-10', 'back_in_stock', ['email' => null, 'customer_id' => 'cust-10']);
        // Notified only: opted out of transactional email.
        Database::table('customer_notification_preferences')->insert([
            'customer_id' => 'cust-11', 'transactional_email' => 0, 'marketing_email' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->seedAlert('sa-prod-10', 'sa-var-10', 'back_in_stock', ['email' => 'optedout@example.com', 'customer_id' => 'cust-11']);
        // Emailed: customer with no preference row at all (opted in by default).
        $this->seedAlert('sa-prod-10', 'sa-var-10', 'back_in_stock', ['email' => 'nopref@example.com', 'customer_id' => 'cust-12']);

        $result = $this->service->checkRestock('sa-var-10');
        self::assertSame(['notified' => 4, 'emailed' => 2], $result);
        $states = Database::select("SELECT state FROM stock_alerts WHERE product_id = 'sa-prod-10'");
        foreach ($states as $state) self::assertSame('notified', $state['state']);
        $sent = Database::select("SELECT sent_at FROM stock_alerts WHERE email = 'watcher@example.com'");
        self::assertNotNull($sent[0]['sent_at']);
    }

    public function testCheckRestockWithThrowingMailerRecordsError(): void
    {
        // Mailer::send() swallows provider exceptions itself, so a throwing
        // provider cannot reach sendRow()'s catch — a DB failure during the
        // attempts UPDATE can: a trigger aborts that UPDATE only.
        $this->useNullMailer();
        $this->seedProduct('sa-prod-11');
        $this->seedVariant('sa-var-11', 'sa-prod-11', 60000);
        $this->seedStock('sa-var-11', 5);
        $id = $this->seedAlert('sa-prod-11', 'sa-var-11', 'back_in_stock');
        Database::connection()->exec("CREATE TRIGGER trg_fail_attempts BEFORE UPDATE OF attempts ON stock_alerts BEGIN SELECT RAISE(ABORT, 'attempts boom'); END");

        $result = $this->service->checkRestock('sa-var-11');
        self::assertSame(['notified' => 1, 'emailed' => 0], $result);
        $row = Database::select('SELECT last_error, attempts FROM stock_alerts WHERE id = ?', [$id]);
        self::assertStringContainsString('attempts boom', (string) $row[0]['last_error']);
        self::assertSame(0, (int) $row[0]['attempts']);
    }

    public function testCheckRestockReturnsZeroWhenOutOfStock(): void
    {
        $this->seedProduct('sa-prod-12');
        $this->seedVariant('sa-var-12', 'sa-prod-12', 60000);
        $this->seedStock('sa-var-12', 0);
        $this->seedAlert('sa-prod-12', 'sa-var-12', 'back_in_stock');
        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkRestock('sa-var-12'));
        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkRestock('missing-variant'));
    }

    public function testCheckRestockFailureWhenTableMissing(): void
    {
        $this->seedProduct('sa-prod-13');
        $this->seedVariant('sa-var-13', 'sa-prod-13', 60000);
        $this->seedStock('sa-var-13', 5);
        Database::connection()->exec('DROP TABLE stock_alerts');
        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkRestock('sa-var-13'));
    }

    public function testCheckRestockWithMissingInventoryTableReturnsZero(): void
    {
        Database::connection()->exec('DROP TABLE inventory_items');
        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkRestock('sa-var-14'));
    }

    public function testCheckRestockWithMissingVariantTableReturnsZero(): void
    {
        $this->seedProduct('sa-prod-15');
        $this->seedVariant('sa-var-15', 'sa-prod-15', 60000);
        $this->seedStock('sa-var-15', 5);
        $this->seedAlert('sa-prod-15', 'sa-var-15', 'back_in_stock');
        Database::connection()->exec('DROP TABLE product_variants');
        // productForVariant() swallows the missing-table error, but the
        // alert still matches on variant_id, so it is notified anyway.
        self::assertSame(['notified' => 1, 'emailed' => 0], $this->service->checkRestock('sa-var-15'));
    }

    public function testCheckRestockWithMissingProductsTableUsesEmptyName(): void
    {
        $this->useNullMailer();
        $this->seedProduct('sa-prod-16');
        $this->seedVariant('sa-var-16', 'sa-prod-16', 60000);
        $this->seedStock('sa-var-16', 5);
        $this->seedAlert('sa-prod-16', 'sa-var-16', 'back_in_stock');
        Database::connection()->exec('DROP TABLE products');
        $result = $this->service->checkRestock('sa-var-16');
        self::assertSame(['notified' => 1, 'emailed' => 1], $result);
    }

    public function testCheckRestockPreorderAlert(): void
    {
        $this->useNullMailer();
        $this->seedProduct('sa-prod-17', 1);
        $this->seedVariant('sa-var-17', 'sa-prod-17', 90000);
        $this->seedStock('sa-var-17', 3);
        $this->seedAlert('sa-prod-17', 'sa-var-17', 'preorder');
        self::assertSame(['notified' => 1, 'emailed' => 1], $this->service->checkRestock('sa-var-17'));
    }

    // ---------------------------------------------------------- price drop

    public function testCheckPriceDropNotifiesBelowTarget(): void
    {
        $this->useNullMailer();
        $this->seedProduct('sa-prod-18');
        $this->seedVariant('sa-var-18', 'sa-prod-18', 100000);
        $this->seedStock('sa-var-18', 5);
        $this->seedAlert('sa-prod-18', 'sa-var-18', 'price_drop', ['target_price_minor' => 90000]);

        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkPriceDrop('sa-var-18', 95000));
        self::assertSame(['notified' => 1, 'emailed' => 1], $this->service->checkPriceDrop('sa-var-18', 85000));
        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkPriceDrop('sa-var-18', -1));
    }

    public function testCheckPriceDropFailureWhenTableMissing(): void
    {
        $this->seedProduct('sa-prod-19');
        $this->seedVariant('sa-var-19', 'sa-prod-19', 100000);
        $this->seedStock('sa-var-19', 5);
        Database::connection()->exec('DROP TABLE stock_alerts');
        self::assertSame(['notified' => 0, 'emailed' => 0], $this->service->checkPriceDrop('sa-var-19', 100));
    }

    // -------------------------------------------------------------- pending

    public function testPendingListsAndFilters(): void
    {
        $this->seedAlert('sa-prod-20', null, 'back_in_stock');
        $this->seedAlert('sa-prod-20', null, 'price_drop', ['target_price_minor' => 1000]);
        $this->seedAlert('sa-prod-21', null, 'back_in_stock');

        self::assertCount(3, $this->service->pending());
        self::assertCount(2, $this->service->pending('sa-prod-20'));
        self::assertCount(1, $this->service->pending(null, 'price_drop'));
        self::assertCount(1, $this->service->pending('sa-prod-20', 'price_drop'));
        self::assertCount(0, $this->service->pending('missing-product'));
    }

    public function testPendingReturnsEmptyWhenTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE stock_alerts');
        self::assertSame([], $this->service->pending());
    }
}
