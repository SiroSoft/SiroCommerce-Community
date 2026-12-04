<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Application\ProductLifecycleService;
use App\Modules\Catalog\Domain\CatalogConflict;
use App\Support\Ids;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * ProductLifecycleService coverage: lifecycle transitions (guards,
 * version conflicts, scheduled/archived paths), approvals, version
 * history, and voucher code creation (format, duplicates, idempotency).
 */
final class ProductLifecycleServiceTest extends TestCase
{
    private ProductLifecycleService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ProductLifecycleService();
    }

    private function seedProduct(string $type = 'simple'): string
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Product ' . $id, 'slug' => 'product-' . $id,
            'status' => 'draft', 'type' => $type, 'bundle_pricing_mode' => 'component_sum',
            'publish_state' => 'draft', 'approval_status' => 'pending', 'version' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    /** @return array<string, mixed> */
    private function productRow(string $id): array
    {
        $rows = Database::select('SELECT * FROM products WHERE id = ?', [$id]);
        self::assertCount(1, $rows);
        return $rows[0];
    }

    // ------------------------------------------------------------- transition

    public function testTransitionNotFound(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Product not found');
        $this->service->transition('no-such-product', ['state' => 'published']);
    }

    public function testTransitionRejectsInvalidState(): void
    {
        $id = $this->seedProduct();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported product lifecycle state');
        $this->service->transition($id, ['state' => 'flying']);
    }

    public function testTransitionScheduledRequiresPublishAt(): void
    {
        $id = $this->seedProduct();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Scheduled products require publish_at');
        $this->service->transition($id, ['state' => 'scheduled']);
    }

    public function testTransitionPublishedRejectsBadPublishAt(): void
    {
        $id = $this->seedProduct();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid publish_at');
        $this->service->transition($id, ['state' => 'published', 'publish_at' => 'not-a-date']);
    }

    public function testTransitionPublishesButVersionInsertFails(): void
    {
        // PRODUCTION BUG (verified 3 Dec 2026): ProductVersion does not
        // disable timestamps, so ProductVersion::create() always throws
        // "table product_versions has no column named updated_at" AFTER
        // the product row was already updated (no transaction wraps the
        // two writes). The transition therefore fails AND leaves the
        // product moved with no version history. Pinned as-is.
        $id = $this->seedProduct();
        try {
            $this->service->transition($id, ['state' => 'published']);
            self::fail('transition() should throw on the version insert');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no column named updated_at', $e->getMessage());
        }
        $row = $this->productRow($id);
        self::assertSame('active', $row['status']);
        self::assertSame(2, (int) $row['version']);
        self::assertSame([], Database::select('SELECT id FROM product_versions WHERE product_id = ?', [$id]));
    }

    public function testTransitionArchivesButVersionInsertFails(): void
    {
        $id = $this->seedProduct();
        try {
            $this->service->transition($id, ['state' => 'archived']);
            self::fail('transition() should throw on the version insert');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no column named updated_at', $e->getMessage());
        }
        $row = $this->productRow($id);
        self::assertSame('archived', $row['status']);
        self::assertNotEmpty($row['archived_at']);
    }

    public function testTransitionSchedulesButVersionInsertFails(): void
    {
        $id = $this->seedProduct();
        try {
            $this->service->transition($id, ['state' => 'scheduled', 'publish_at' => '2026-12-25 10:00:00']);
            self::fail('transition() should throw on the version insert');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no column named updated_at', $e->getMessage());
        }
        $row = $this->productRow($id);
        self::assertSame('scheduled', $row['publish_state']);
        self::assertSame('draft', $row['status']);
        self::assertSame('2026-12-25 10:00:00', $row['publish_at']);
    }

    public function testTransitionVersionConflict(): void
    {
        $id = $this->seedProduct();
        $this->expectException(CatalogConflict::class);
        $this->service->transition($id, ['state' => 'published', 'version' => 99]);
    }

    public function testTransitionWithExplicitMatchingVersion(): void
    {
        $id = $this->seedProduct();
        try {
            $this->service->transition($id, ['state' => 'published', 'version' => 1]);
            self::fail('transition() should throw on the version insert');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no column named updated_at', $e->getMessage());
        }
        self::assertSame(2, (int) $this->productRow($id)['version']);
    }

    // ---------------------------------------------------------------- approve

    public function testApproveRejectsInvalidStatus(): void
    {
        $id = $this->seedProduct();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported approval status');
        $this->service->approve($id, ['approval_status' => 'maybe']);
    }

    public function testApproveNotFound(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Product not found');
        $this->service->approve('no-such-product', ['approval_status' => 'approved']);
    }

    public function testApproveUpdatesRowButVersionInsertFails(): void
    {
        // Same ProductVersion timestamp bug as transition(): the approve
        // update lands, then the version-history insert throws.
        $id = $this->seedProduct();
        try {
            $this->service->transition($id, ['state' => 'published']);
        } catch (\PDOException) {
            // Expected: product moved to v2, no version row.
        }
        // transition()'s query-builder update does not refresh the model
        // identity map, so approve() would read the stale v1 row and
        // throw a spurious version conflict.
        \App\Models\Product::clearIdentityMap();
        try {
            $this->service->approve($id, ['approval_status' => 'approved']);
            self::fail('approve() should throw on the version insert');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no column named updated_at', $e->getMessage());
        }
        $row = $this->productRow($id);
        self::assertSame('approved', $row['approval_status']);
        self::assertSame(3, (int) $row['version']);
        self::assertSame([], $this->service->versions($id));
    }

    public function testApproveVersionConflict(): void
    {
        $id = $this->seedProduct();
        $this->expectException(CatalogConflict::class);
        $this->service->approve($id, ['approval_status' => 'approved', 'version' => 42]);
    }

    public function testVersionsEmptyForNewProduct(): void
    {
        $id = $this->seedProduct();
        self::assertSame([], $this->service->versions($id));
    }

    // --------------------------------------------------------------- vouchers

    public function testAddVoucherRequiresKey(): void
    {
        $id = $this->seedProduct('voucher');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency-Key is required');
        $this->service->addVoucher($id, ['code' => 'ABCD-1234'], '');
    }

    public function testAddVoucherRejectsNonVoucherProduct(): void
    {
        $id = $this->seedProduct('simple');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Product is not a voucher');
        $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-1');
    }

    public function testAddVoucherRejectsBadFormat(): void
    {
        $id = $this->seedProduct('voucher');
        foreach (['ab', 'AB!D-1234'] as $code) {
            try {
                $this->service->addVoucher($id, ['code' => $code], 'key-' . $code);
                self::fail('code ' . $code . ' should have been rejected');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Voucher code format is invalid', $e->getMessage());
            }
        }
    }

    public function testAddVoucherHappyPathAndMask(): void
    {
        $id = $this->seedProduct('voucher');
        $row = $this->service->addVoucher($id, ['code' => 'abcd-1234', 'expires_at' => '2027-01-01 00:00:00'], 'key-v-1');
        self::assertSame(hash('sha256', 'ABCD-1234'), $row['code_hash']);
        self::assertSame('AB*****34', $row['code_mask']);
        self::assertSame('available', $row['state']);
        self::assertSame('2027-01-01 00:00:00', $row['expires_at']);
    }

    public function testAddVoucherShortCodeMaskedFully(): void
    {
        $id = $this->seedProduct('voucher');
        $row = $this->service->addVoucher($id, ['code' => 'ABCD'], 'key-v-short');
        self::assertSame('****', $row['code_mask']);
    }

    public function testAddVoucherDuplicateCodeRejected(): void
    {
        $id = $this->seedProduct('voucher');
        $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-v-dup-1');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Voucher code already exists');
        $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-v-dup-2');
    }

    public function testAddVoucherIdempotencyReplay(): void
    {
        $id = $this->seedProduct('voucher');
        $first = $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-v-replay');
        $second = $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-v-replay');
        self::assertSame($first['id'], $second['id']);
        self::assertSame(1, count(Database::select('SELECT id FROM product_voucher_codes WHERE product_id = ?', [$id])));
    }

    public function testAddVoucherKeyReuseWithDifferentCodeRejected(): void
    {
        $id = $this->seedProduct('voucher');
        $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-v-shared');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency key already used');
        $this->service->addVoucher($id, ['code' => 'WXYZ-9999'], 'key-v-shared');
    }

    public function testVouchersList(): void
    {
        $id = $this->seedProduct('voucher');
        $this->service->addVoucher($id, ['code' => 'ABCD-1234'], 'key-v-list-1');
        $this->service->addVoucher($id, ['code' => 'WXYZ-9999'], 'key-v-list-2');
        $list = $this->service->vouchers($id);
        self::assertCount(2, $list);
        self::assertSame('AB*****34', $list[0]['code_mask']);
        self::assertSame('available', $list[0]['state']);
        self::assertNull($list[0]['redeemed_by']);
        self::assertSame([], $this->service->vouchers('no-such-product'));
    }
}
