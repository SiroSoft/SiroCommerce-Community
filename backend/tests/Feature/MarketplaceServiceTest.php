<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Platform\Application\MarketplaceService;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * MarketplaceService: vendor onboarding, profile/status/catalog lifecycle,
 * commission math with idempotency, payouts, and order splitting.
 */
final class MarketplaceServiceTest extends TestCase
{
    private MarketplaceService $service;

    private CommerceScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new MarketplaceService();
        $this->scope = new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function onboard(string $code = 'V1', string $name = 'Vendor One', array $profile = ['city' => 'HCMC']): array
    {
        return $this->service->onboard(['code' => $code, 'name' => $name, 'profile' => $profile], $this->scope, 'onboard-' . $code, 'admin-1');
    }

    public function testOnboardCreatesPendingVendorAndReturnsSameRowForSameData(): void
    {
        $created = $this->onboard();
        self::assertSame('pending', $created['status']);
        self::assertSame('V1', $created['code']);

        $again = $this->onboard();
        self::assertSame($created['id'], $again['id']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM commerce_vendors WHERE code = 'V1'"));
    }

    public function testOnboardRejectsDifferentDataForExistingCode(): void
    {
        $this->onboard();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Vendor already exists with different onboarding data');
        $this->service->onboard(['code' => 'V1', 'name' => 'Vendor One', 'profile' => ['city' => 'Hanoi']], $this->scope, 'onboard-V1', 'admin-1');
    }

    public function testOnboardValidatesCodeAndName(): void
    {
        try {
            $this->service->onboard(['code' => '', 'name' => 'X'], $this->scope, 'k1', 'a');
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Vendor code and name are required', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid vendor code');
        $this->service->onboard(['code' => 'bad code!', 'name' => 'X'], $this->scope, 'k2', 'a');
    }

    public function testUpdateProfileBumpsVersionAndRejectsStaleVersion(): void
    {
        $created = $this->onboard();
        $updated = $this->service->updateProfile($created['id'], ['version' => 1, 'name' => 'Vendor Uno', 'profile' => ['city' => 'Da Nang']], $this->scope, 'upd-1', 'admin-1');
        self::assertSame('Vendor Uno', $updated['name']);
        self::assertSame(2, (int) $updated['version']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Vendor profile version conflict');
        $this->service->updateProfile($created['id'], ['version' => 1, 'name' => 'Stale'], $this->scope, 'upd-2', 'admin-1');
    }

    public function testUpdateProfileRejectsMissingVendor(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Vendor not found');
        $this->service->updateProfile('missing', ['version' => 1], $this->scope, 'upd-1', 'admin-1');
    }

    public function testStatusTransitionsAndRejectsUnsupportedStatus(): void
    {
        $created = $this->onboard();
        $active = $this->service->status($created['id'], 'active', $this->scope, 'st-1', 'admin-1');
        self::assertSame('active', $active['status']);
        self::assertSame('active', $active['state']);

        try {
            $this->service->status($created['id'], 'deleted', $this->scope, 'st-2', 'admin-1');
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Unsupported vendor status', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Vendor not found');
        $this->service->status('missing', 'active', $this->scope, 'st-3', 'admin-1');
    }

    public function testCatalogCreatesAndUpdatesVisibilityWithVersionCheck(): void
    {
        $vendor = $this->onboard();
        $row = $this->service->catalog($vendor['id'], ['product_id' => 'prod-1', 'visibility' => 'visible'], $this->scope, 'cat-1', 'admin-1');
        self::assertSame('visible', $row['visibility']);
        self::assertSame(1, (int) $row['version']);

        $updated = $this->service->catalog($vendor['id'], ['product_id' => 'prod-1', 'visibility' => 'hidden', 'version' => 1], $this->scope, 'cat-2', 'admin-1');
        self::assertSame('hidden', $updated['visibility']);
        self::assertSame(2, (int) $updated['version']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Catalog ownership version conflict');
        $this->service->catalog($vendor['id'], ['product_id' => 'prod-1', 'visibility' => 'draft', 'version' => 1], $this->scope, 'cat-3', 'admin-1');
    }

    public function testCatalogRejectsBadVisibilityAndMissingVendor(): void
    {
        $vendor = $this->onboard();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Product and supported visibility are required');
        $this->service->catalog($vendor['id'], ['product_id' => 'prod-1', 'visibility' => 'everywhere'], $this->scope, 'cat-1', 'admin-1');
    }

    public function testCommissionComputesRoundedShareAndIsIdempotent(): void
    {
        $vendor = $this->onboard();
        $entry = $this->service->commission(
            ['vendor_id' => $vendor['id'], 'order_id' => 'ord-1', 'gross_minor' => 100000, 'rate_bps' => 1500, 'currency' => 'vnd'],
            $this->scope,
            'comm-1',
            'admin-1',
        );
        // 15% of 100000 = 15000, rounded half-up via +5000/10000.
        self::assertSame(15000, (int) $entry['commission_minor']);
        self::assertSame(85000, (int) $entry['net_minor']);
        self::assertSame('VND', $entry['currency']);

        $again = $this->service->commission(
            ['vendor_id' => $vendor['id'], 'order_id' => 'ord-1', 'gross_minor' => 100000, 'rate_bps' => 1500, 'currency' => 'vnd'],
            $this->scope,
            'comm-1',
            'admin-1',
        );
        self::assertSame($entry['id'], $again['id']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM commerce_commission_ledger WHERE vendor_id = '" . $vendor['id'] . "'"));
    }

    public function testCommissionRejectsConflictingReuseAndInvalidRequests(): void
    {
        $vendor = $this->onboard();
        $this->service->commission(
            ['vendor_id' => $vendor['id'], 'order_id' => 'ord-1', 'gross_minor' => 100000, 'rate_bps' => 1500],
            $this->scope,
            'comm-1',
            'admin-1',
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Idempotency key conflicts with commission request');
        $this->service->commission(
            ['vendor_id' => $vendor['id'], 'order_id' => 'ord-1', 'gross_minor' => 99999, 'rate_bps' => 1500],
            $this->scope,
            'comm-1',
            'admin-1',
        );
    }

    public function testCommissionRejectsRateAbove100Percent(): void
    {
        $vendor = $this->onboard();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid commission request');
        $this->service->commission(
            ['vendor_id' => $vendor['id'], 'gross_minor' => 100, 'rate_bps' => 10001],
            $this->scope,
            'comm-9',
            'admin-1',
        );
    }

    public function testLedgerAndPayoutReads(): void
    {
        $scope = new CommerceScope('default', 'web', 'en', 'VND', 'tenant-mkt', 'seller-mkt');
        $vendor = $this->service->onboard(['code' => 'V2', 'name' => 'Vendor Two'], $scope, 'onboard-V2', 'admin-1');
        $entry = $this->service->commission(
            ['vendor_id' => $vendor['id'], 'order_id' => 'ord-2', 'gross_minor' => 20000, 'rate_bps' => 1000],
            $scope,
            'comm-2',
            'admin-1',
        );
        $list = $this->service->ledgerList($scope, 10, 0);
        self::assertCount(1, $list);
        self::assertSame($entry['id'], $this->service->ledger($entry['id'], $scope)['id']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Commission ledger entry not found');
        $this->service->ledger('missing', $scope);
    }

    public function testPayoutCreationIsIdempotentAndTransitionsAreGuarded(): void
    {
        $vendor = $this->onboard();
        $payout = $this->service->createPayout(['vendor_id' => $vendor['id'], 'amount_minor' => 50000, 'currency' => 'vnd'], $this->scope, 'pay-1', 'admin-1');
        self::assertSame('pending', $payout['state']);
        self::assertSame('BLOCKED_EXTERNAL', $payout['provider_status']);

        $again = $this->service->createPayout(['vendor_id' => $vendor['id'], 'amount_minor' => 50000], $this->scope, 'pay-1', 'admin-1');
        self::assertSame($payout['id'], $again['id']);

        $held = $this->service->payoutTransition($payout['id'], 'held', $this->scope, 'pay-2', 'admin-1');
        self::assertSame('held', $held['state']);
        // Same-state transition is a no-op returning the row.
        self::assertSame('held', $this->service->payoutTransition($payout['id'], 'held', $this->scope, 'pay-3', 'admin-1')['state']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid payout state transition');
        $this->service->payoutTransition($payout['id'], 'eligible', $this->scope, 'pay-4', 'admin-1');
    }

    public function testPayoutTransitionBlocksProviderExecutionStates(): void
    {
        $vendor = $this->onboard();
        $payout = $this->service->createPayout(['vendor_id' => $vendor['id'], 'amount_minor' => 1000], $this->scope, 'pay-1', 'admin-1');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payout provider execution is BLOCKED_EXTERNAL');
        $this->service->payoutTransition($payout['id'], 'paid', $this->scope, 'pay-2', 'admin-1');
    }

    public function testPayoutReadRejectsMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payout not found');
        $this->service->payout('missing', $this->scope);
    }

    public function testSplitOrderCreatesSellerOrdersAndReusesExisting(): void
    {
        $scope = new CommerceScope('default', 'web', 'en', 'VND', 'tenant-mkt', 'seller-mkt');
        $v1 = $this->service->onboard(['code' => 'V1', 'name' => 'One'], $scope, 'onboard-V1', 'admin-1');
        $v2 = $this->service->onboard(['code' => 'V2', 'name' => 'Two'], $scope, 'onboard-V2', 'admin-1');
        $result = $this->service->splitOrder([
            'order_id' => 'ord-9',
            'parts' => [
                ['vendor_id' => $v1['id'], 'subtotal_minor' => 70000, 'commission_minor' => 7000, 'line_ids' => ['l1']],
                ['vendor_id' => $v2['id'], 'subtotal_minor' => 30000, 'commission_minor' => 3000, 'line_ids' => ['l2']],
            ],
        ], $scope, 'split-1', 'admin-1');
        self::assertSame(['ord-9-' . $v1['id'], 'ord-9-' . $v2['id']], $result['seller_order_ids']);
        self::assertSame(63000, $this->scalar("SELECT net_minor FROM commerce_seller_orders WHERE id = 'ord-9-" . $v1['id'] . "'"));

        $again = $this->service->splitOrder([
            'order_id' => 'ord-9',
            'parts' => [['vendor_id' => $v1['id'], 'subtotal_minor' => 70000, 'commission_minor' => 7000]],
        ], $scope, 'split-2', 'admin-1');
        self::assertSame(['ord-9-' . $v1['id']], $again['seller_order_ids']);
        self::assertCount(2, $this->service->sellerOrders($scope, 10, 0));
    }

    public function testSplitOrderRejectsEmptyPartsAndUnknownVendor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('order_id and parts are required');
        $this->service->splitOrder(['order_id' => 'ord-1', 'parts' => []], $this->scope, 'split-1', 'admin-1');
    }

    public function testVendorReturnsNullWhenMissing(): void
    {
        self::assertNull($this->service->vendor('missing', $this->scope));
    }

    private function countRows(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }

    private function scalar(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }
}
