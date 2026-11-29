<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CartLine;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\Reservation;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\OrderRepository;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * W0-5a–c — preorder flag contract (SPEC-pre-order §9.1, §13 lane-start
 * gate). The C3 lane must not start until the throwaway place below passes:
 * a preorder-flagged line places through the real place flow with no
 * reservation row, while a normal line in the same order still reserves.
 */
final class PreorderFlagContractTest extends TestCase
{
    private CartService $carts;
    private CheckoutService $checkout;
    private QuoteService $quotes;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $container = Container::getInstance();
        $this->carts = $container->make(CartService::class);
        $this->checkout = $container->make(CheckoutService::class);
        $this->quotes = $container->make(QuoteService::class);

        $repo = new CartRepository();
        $repo->createVariant(['id' => 'v-pre-1', 'product_id' => 'p-pre-1', 'sku' => 'PRE-001', 'price_minor' => 20000]);
        $repo->createVariant(['id' => 'v-norm-1', 'product_id' => 'p-norm-1', 'sku' => 'NORM-001', 'price_minor' => 15000]);
        // Only the normal variant has stock; the preorder variant has none
        // (and no inventory_items row at all).
        (new InventoryRepository())->setOnHand('v-norm-1', 10, 'test');
    }

    public function testFlagColumnsExistOnCartLinesAndOrderLines(): void
    {
        foreach (['cart_lines', 'order_lines'] as $table) {
            $columns = Database::connection()->query('PRAGMA table_info(' . $table . ')')->fetchAll(\PDO::FETCH_ASSOC);
            $names = [];
            foreach ($columns as $column) {
                if (is_array($column) && isset($column['name'])) $names[] = $column['name'];
            }
            self::assertContains('is_preorder', $names, $table . ' is missing is_preorder');
        }
    }

    public function testPreorderAddPersistsFlagAndNeverMergesIntoNormalLine(): void
    {
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-pre-1', 1);
        $this->carts->addLine($cartId, 'v-pre-1', 2, null, true);
        $this->carts->addLine($cartId, 'v-pre-1', 1, null, true);
        $lines = (new CartRepository())->lines($cartId);
        self::assertCount(2, $lines);
        $normal = null;
        $preorder = null;
        foreach ($lines as $line) {
            if ((int) ($line['is_preorder'] ?? 0) === 1) $preorder = $line;
            else $normal = $line;
        }
        self::assertNotNull($normal);
        self::assertNotNull($preorder);
        self::assertSame(1, (int) $normal['qty']);
        // The two preorder adds merged into one preorder line.
        self::assertSame(3, (int) $preorder['qty']);
        // show() surfaces the flag for the storefront.
        $shown = $this->carts->show($cartId, (string) $cart['access_token']);
        $shownLines = is_array($shown['lines'] ?? null) ? $shown['lines'] : [];
        $flagged = array_values(array_filter($shownLines, static fn (array $l): bool => ((int) ($l['is_preorder'] ?? 0)) === 1));
        self::assertCount(1, $flagged);
    }

    public function testQuoteSnapshotCarriesTheFlagInLinesJson(): void
    {
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-pre-1', 1, null, true);
        $this->quotes->quote($cartId);
        $snapshot = Database::connection()->prepare('SELECT lines_json FROM pricing_snapshots WHERE owner_type = ? AND owner_id = ? ORDER BY created_at DESC LIMIT 1');
        $snapshot->execute(['cart', $cartId]);
        $row = $snapshot->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        $stored = json_decode((string) ($row['lines_json'] ?? ''), true);
        self::assertIsArray($stored);
        self::assertCount(1, $stored);
        self::assertSame(1, (int) ($stored[0]['is_preorder'] ?? 0));
    }

    /**
     * HARD GATE (throwaway place): mixed cart through the real place flow.
     */
    public function testMixedCartPlaceSkipsReservationForPreorderLineOnly(): void
    {
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-pre-1', 2, null, true);
        $this->carts->addLine($cartId, 'v-norm-1', 2);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, 'preorder-flag-key-1', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        self::assertSame('awaiting_payment', $placed['state'] ?? null);

        $orderLines = (new OrderRepository())->lines($orderId);
        self::assertCount(2, $orderLines);
        $byVariant = [];
        foreach ($orderLines as $line) $byVariant[(string) $line['variant_id']] = $line;
        self::assertSame(1, (int) ($byVariant['v-pre-1']['is_preorder'] ?? 0));
        self::assertSame(0, (int) ($byVariant['v-norm-1']['is_preorder'] ?? 0));

        // No reservation row of any state for the preorder variant.
        self::assertSame(0, Reservation::query()->where('variant_id', 'v-pre-1')->count());
        // The normal line reserved and committed: on_hand 10 -> 8.
        self::assertSame(1, Reservation::query()->where('variant_id', 'v-norm-1')->where('state', 'committed')->count());
        $item = (new InventoryRepository())->findItem('v-norm-1', 'default');
        self::assertNotNull($item);
        self::assertSame(8, (int) ($item['on_hand'] ?? -1));
        // The preorder variant was never touched in inventory.
        self::assertNull((new InventoryRepository())->findItem('v-pre-1', 'default'));
    }

    public function testPreorderOnlyPlaceSucceedsWithZeroStock(): void
    {
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-pre-1', 1, null, true);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, 'preorder-flag-key-2', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        self::assertNotSame('', (string) ($placed['id'] ?? ''));
        self::assertSame(0, Reservation::query()->where('variant_id', 'v-pre-1')->count());
    }

    public function testNormalLineWithZeroStockStillThrowsOutOfStock(): void
    {
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-pre-1', 1);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Out of stock');
        $this->checkout->place($cartId, 'preorder-flag-key-3', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
    }

    public function testSnapshotInvalidatedWhenFlagFlipsAfterQuote(): void
    {
        // Quoted as preorder, then the flag is cleared: the snapshot must
        // no longer match, so place takes the normal reserve path and the
        // zero-stock variant throws.
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-pre-1', 1, null, true);
        $this->quotes->quote($cartId);
        $line = CartLine::query()->where('cart_id', $cartId)->first();
        self::assertNotNull($line);
        $line->update(['is_preorder' => 0]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Out of stock');
        $this->checkout->place($cartId, 'preorder-flag-key-4', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
    }

    public function testSnapshotInvalidatedWhenFlagAppearsAfterQuote(): void
    {
        // Quoted as a normal in-stock line, then flagged preorder: the
        // snapshot must no longer match, so place skips the reservation
        // and the created order line carries the flag.
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-norm-1', 1);
        $this->quotes->quote($cartId);
        $line = CartLine::query()->where('cart_id', $cartId)->first();
        self::assertNotNull($line);
        $line->update(['is_preorder' => 1]);
        $placed = $this->checkout->place($cartId, 'preorder-flag-key-5', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        self::assertSame(0, Reservation::query()->where('variant_id', 'v-norm-1')->count());
        $orderLine = OrderLine::query()->where('order_id', $orderId)->first();
        self::assertNotNull($orderLine);
        self::assertSame(1, (int) ($orderLine->toArray()['is_preorder'] ?? 0));
    }

    public function testBookingProductCannotBeAddedAsPreorder(): void
    {
        $prodId = 'p-book-1';
        Product::create(['id' => $prodId, 'name' => 'SHOW', 'slug' => 'show-preorder-flag', 'type' => 'booking', 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']);
        (new CartRepository())->createVariant(['id' => 'v-book-1', 'product_id' => $prodId, 'sku' => 'BOOK-001', 'price_minor' => 50000]);
        $cart = $this->carts->open(null, 'VND');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Booking products cannot be preordered');
        $this->carts->addLine((string) $cart['id'], 'v-book-1', 1, null, true);
    }
}
