<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ParityController;
use App\Modules\Platform\Application\MarketplaceService;
use App\Modules\Platform\Application\ParityService;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class ParityControllerTest extends TestCase
{
    private ParityController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ParityController(new ParityService(), new MarketplaceService());
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $body @param array<string, string> $headers @param array<string, string> $params @param array<string, mixed>|null $user */
    private function request(string $method, string $path, array $query = [], array $body = [], array $headers = [], ?string $id = null, ?string $vendor = null, array $params = [], ?array $user = null): Request
    {
        $request = new Request($method, $path, $query, $headers, $body);
        $request->setUser($user ?? ['id' => '1', 'email' => 'admin@example.com']);
        if ($id !== null) $params['id'] = $id;
        if ($vendor !== null) $params['vendor'] = $vendor;
        if ($params !== []) $request->setParams($params);
        return $request;
    }

    /** @return array<string, string> */
    private function tenantScopeHeaders(): array
    {
        return array_merge($this->scopeHeaders(), ['X-Tenant-Id' => 't1', 'X-Seller-Id' => 's1']);
    }

    /** @return array<string, mixed> */
    private function tenantUser(): array
    {
        return ['id' => '1', 'email' => 'admin@example.com', 'tenant_ids' => ['t1'], 'seller_ids' => ['s1']];
    }

    /** @param array<string, string> $extra */
    private function keyed(array $extra = []): array
    {
        return array_merge($this->scopeHeaders(), ['Idempotency-Key' => 'key-' . uniqid()], $extra);
    }

    private function enqueueJob(string $key, string $name = 'sync-products'): array
    {
        $response = $this->controller->enqueue($this->request('POST', '/parity/jobs', [], [
            'name' => $name, 'payload' => ['a' => 1],
        ], $this->keyed(['Idempotency-Key' => $key])));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        return $response->payload()['data'];
    }

    private function onboardVendor(string $code = 'V1'): array
    {
        $response = $this->controller->onboardVendor($this->request('POST', '/parity/vendors', [], [
            'code' => $code, 'name' => 'Vendor One', 'profile' => ['city' => 'HCMC'],
        ], $this->keyed(['Idempotency-Key' => 'onboard-' . $code])));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        return $response->payload()['data'];
    }

    private function seedSources(): void
    {
        foreach (['src-a' => 'wh-a', 'src-b' => 'wh-b'] as $id => $warehouse) {
            Database::execute(
                'INSERT INTO inventory_sources (id, source_id, warehouse_id, store_id, site_id) VALUES (?,?,?,?,?)',
                ['inv-src-' . $id, $id, $warehouse, 'default', null],
            );
        }
        Database::execute(
            'INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)',
            ['item-from', 'var-1', 'src-a', 10, 0],
        );
        Database::execute(
            'INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)',
            ['item-to', 'var-1', 'src-b', 0, 0],
        );
    }

    public function testEnqueueCreatesJob(): void
    {
        $row = $this->enqueueJob('enq-1');
        self::assertSame('sync-products', $row['name']);
        self::assertSame('queued', $row['state']);
    }

    public function testEnqueueConflictOnDifferentPayload(): void
    {
        $this->enqueueJob('enq-conflict');
        $response = $this->controller->enqueue($this->request('POST', '/parity/jobs', [], [
            'name' => 'sync-products', 'payload' => ['a' => 2],
        ], $this->keyed(['Idempotency-Key' => 'enq-conflict'])));
        self::assertSame(409, $response->statusCode());
        self::assertSame('CONFLICT', $response->payload()['meta']['error_code']);
    }

    public function testEnqueueValidationFailureSurfacesAs409(): void
    {
        // ValidationException extends RuntimeException, and enqueue() catches
        // RuntimeException first, so a missing name is a 409, not a 422.
        $response = $this->controller->enqueue($this->request('POST', '/parity/jobs', [], [], $this->keyed(['Idempotency-Key' => 'enq-noval'])));
        self::assertSame(409, $response->statusCode());
    }

    public function testEnqueueMissingIdempotencyKeyIs422(): void
    {
        $response = $this->controller->enqueue($this->request('POST', '/parity/jobs', [], ['name' => 'sync-products'], $this->scopeHeaders()));
        self::assertSame(422, $response->statusCode());
    }

    public function testJobFoundAndMissing(): void
    {
        $row = $this->enqueueJob('enq-job');
        $found = $this->controller->job($this->request('GET', '/parity/jobs/' . $row['id'], [], [], $this->scopeHeaders(), $row['id']));
        self::assertSame(200, $found->statusCode());
        self::assertSame($row['id'], $found->payload()['data']['id']);
        $missing = $this->controller->job($this->request('GET', '/parity/jobs/nope', [], [], $this->scopeHeaders(), 'nope'));
        self::assertSame(404, $missing->statusCode());
    }

    public function testJobScopeErrorIs403(): void
    {
        $response = $this->controller->job($this->request('GET', '/parity/jobs/x', [], [], [], 'x'));
        self::assertSame(403, $response->statusCode());
    }

    public function testChangeCancelsAndRejectsTerminalCancel(): void
    {
        $row = $this->enqueueJob('enq-change');
        $cancelled = $this->controller->change($this->request('POST', '/parity/jobs/change', [], [], $this->scopeHeaders(), $row['id'], null, ['action' => 'cancel']));
        self::assertSame(200, $cancelled->statusCode(), json_encode($cancelled->payload()));
        self::assertSame('cancelled', $cancelled->payload()['data']['state']);
        $again = $this->controller->change($this->request('POST', '/parity/jobs/change', [], [], $this->scopeHeaders(), $row['id'], null, ['action' => 'cancel']));
        self::assertSame(409, $again->statusCode());
    }

    public function testChangeUnknownActionIs422AndMissingJobIs409(): void
    {
        $row = $this->enqueueJob('enq-change-2');
        $bad = $this->controller->change($this->request('POST', '/parity/jobs/change', [], [], $this->scopeHeaders(), $row['id'], null, ['action' => 'explode']));
        self::assertSame(422, $bad->statusCode());
        $missing = $this->controller->change($this->request('POST', '/parity/jobs/change', [], [], $this->scopeHeaders(), 'job-nope', null, ['action' => 'cancel']));
        self::assertSame(409, $missing->statusCode());
    }

    public function testTransferMovesStock(): void
    {
        $this->seedSources();
        $response = $this->controller->transfer($this->request('POST', '/parity/transfer', [], [
            'from_source_id' => 'src-a', 'to_source_id' => 'src-b', 'qty' => 4, 'variant_id' => 'var-1',
        ], $this->keyed(['Idempotency-Key' => 'transfer-1'])));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('completed', $response->payload()['data']['state']);
        $to = Database::select("SELECT on_hand FROM inventory_items WHERE id = 'item-to'");
        self::assertSame(4, (int) $to[0]['on_hand']);
    }

    public function testTransferUnknownSourceIs409(): void
    {
        $this->seedSources();
        $response = $this->controller->transfer($this->request('POST', '/parity/transfer', [], [
            'from_source_id' => 'src-a', 'to_source_id' => 'nope', 'qty' => 1, 'variant_id' => 'var-1',
        ], $this->keyed(['Idempotency-Key' => 'transfer-2'])));
        self::assertSame(409, $response->statusCode());
    }

    public function testAuditListsEvents(): void
    {
        $this->enqueueJob('enq-audit');
        $response = $this->controller->audit($this->request('GET', '/parity/audit', ['limit' => 10], [], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode());
        self::assertNotSame([], $response->payload()['data']);
    }

    public function testReserveAndRelease(): void
    {
        Database::execute(
            'INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)',
            ['item-res', 'var-res', 'default', 10, 0],
        );
        $reserved = $this->controller->reserve($this->request('POST', '/parity/reserve', [], [
            'variant_id' => 'var-res', 'qty' => 3, 'cart_id' => 'cart-1', 'ttl_seconds' => 900,
        ], $this->keyed(['Idempotency-Key' => 'reserve-1'])));
        self::assertSame(201, $reserved->statusCode(), json_encode($reserved->payload()));
        $rows = Database::select("SELECT id FROM reservations WHERE variant_id = 'var-res' AND state = 'held'");
        self::assertCount(1, $rows);
        $released = $this->controller->release($this->request('POST', '/parity/release', [], [], $this->scopeHeaders(), (string) $rows[0]['id']));
        self::assertSame(200, $released->statusCode());
        self::assertSame('released', $released->payload()['data']['state']);
        $missing = $this->controller->release($this->request('POST', '/parity/release', [], [], $this->scopeHeaders(), 'res-nope'));
        self::assertSame(409, $missing->statusCode());
    }

    public function testReserveNonPositiveQtyIs422(): void
    {
        $response = $this->controller->reserve($this->request('POST', '/parity/reserve', [], [
            'variant_id' => 'var-res', 'qty' => 0, 'cart_id' => 'cart-1',
        ], $this->keyed(['Idempotency-Key' => 'reserve-0'])));
        self::assertSame(422, $response->statusCode());
    }

    public function testNotificationsAndAuditExport(): void
    {
        $notifications = $this->controller->notifications($this->request('GET', '/parity/notifications', [], [], $this->scopeHeaders()));
        self::assertSame(200, $notifications->statusCode());
        self::assertSame([], $notifications->payload()['data']);
        $export = $this->controller->auditExport($this->request('GET', '/parity/audit/export', [], [], $this->scopeHeaders()));
        self::assertSame(200, $export->statusCode());
        self::assertSame('json', $export->payload()['data']['format']);
    }

    public function testVendorsAndVendor(): void
    {
        $vendor = $this->onboardVendor('V1');
        $list = $this->controller->vendors($this->request('GET', '/parity/vendors', [], [], $this->scopeHeaders()));
        self::assertSame(200, $list->statusCode());
        self::assertCount(1, $list->payload()['data']);
        $found = $this->controller->vendor($this->request('GET', '/parity/vendors/' . $vendor['id'], [], [], $this->scopeHeaders(), $vendor['id']));
        self::assertSame(200, $found->statusCode());
        self::assertSame('Vendor One', $found->payload()['data']['name']);
        $missing = $this->controller->vendor($this->request('GET', '/parity/vendors/nope', [], [], $this->scopeHeaders(), 'nope'));
        self::assertSame(404, $missing->statusCode());
    }

    public function testOnboardVendorConflictIs409(): void
    {
        $this->onboardVendor('V1');
        $response = $this->controller->onboardVendor($this->request('POST', '/parity/vendors', [], [
            'code' => 'V1', 'name' => 'Different Name',
        ], $this->keyed(['Idempotency-Key' => 'onboard-dup'])));
        self::assertSame(409, $response->statusCode());
    }

    public function testUpdateVendorAndStaleVersion(): void
    {
        $vendor = $this->onboardVendor('V1');
        $updated = $this->controller->updateVendor($this->request('POST', '/parity/vendors/update', [], [
            'name' => 'Vendor Uno', 'version' => 1,
        ], $this->keyed(['Idempotency-Key' => 'upd-v1']), $vendor['id']));
        self::assertSame(200, $updated->statusCode(), json_encode($updated->payload()));
        self::assertSame('Vendor Uno', $updated->payload()['data']['name']);
        $stale = $this->controller->updateVendor($this->request('POST', '/parity/vendors/update', [], [
            'name' => 'Vendor Dos', 'version' => 1,
        ], $this->keyed(['Idempotency-Key' => 'upd-v1-stale']), $vendor['id']));
        self::assertSame(409, $stale->statusCode());
        $missing = $this->controller->updateVendor($this->request('POST', '/parity/vendors/update', [], [
            'name' => 'Nobody', 'version' => 1,
        ], $this->keyed(['Idempotency-Key' => 'upd-missing']), 'vendor-nope'));
        self::assertSame(409, $missing->statusCode());
    }

    public function testVendorStatusTransitions(): void
    {
        $vendor = $this->onboardVendor('V1');
        $response = $this->controller->vendorStatus($this->request('POST', '/parity/vendors/status', [], [
            'status' => 'active',
        ], $this->keyed(['Idempotency-Key' => 'status-1']), $vendor['id']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('active', $response->payload()['data']['status']);
        $bad = $this->controller->vendorStatus($this->request('POST', '/parity/vendors/status', [], [
            'status' => 'bogus',
        ], $this->keyed(['Idempotency-Key' => 'status-2']), $vendor['id']));
        self::assertSame(422, $bad->statusCode());
    }

    public function testVendorCatalog(): void
    {
        $vendor = $this->onboardVendor('V1');
        $response = $this->controller->vendorCatalog($this->request('POST', '/parity/vendors/catalog', [], [
            'product_id' => 'prod-1', 'visibility' => 'visible',
        ], $this->keyed(['Idempotency-Key' => 'cat-1']), null, $vendor['id']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $bad = $this->controller->vendorCatalog($this->request('POST', '/parity/vendors/catalog', [], [
            'product_id' => 'prod-1', 'visibility' => 'everywhere',
        ], $this->keyed(['Idempotency-Key' => 'cat-2']), null, $vendor['id']));
        self::assertSame(422, $bad->statusCode());
        $conflict = $this->controller->vendorCatalog($this->request('POST', '/parity/vendors/catalog', [], [
            'product_id' => 'prod-1', 'visibility' => 'draft', 'version' => 99,
        ], $this->keyed(['Idempotency-Key' => 'cat-3']), null, $vendor['id']));
        self::assertSame(409, $conflict->statusCode());
    }

    public function testCommissionAndLedger(): void
    {
        // ledgerList() filters `tenant_id = ? AND seller_id = ?`, which never
        // matches a NULL tenant/seller, so the whole flow runs under a
        // tenant+seller scope here.
        $tenantHeaders = $this->tenantScopeHeaders();
        $tenantUser = $this->tenantUser();
        $onboarded = $this->controller->onboardVendor($this->request('POST', '/parity/vendors', [], [
            'code' => 'V1', 'name' => 'Vendor One', 'profile' => ['city' => 'HCMC'],
        ], array_merge($tenantHeaders, ['Idempotency-Key' => 'onboard-V1-t']), null, null, [], $tenantUser));
        self::assertSame(201, $onboarded->statusCode(), json_encode($onboarded->payload()));
        $vendor = $onboarded->payload()['data'];
        $created = $this->controller->commission($this->request('POST', '/parity/commissions', [], [
            'vendor_id' => $vendor['id'], 'gross_minor' => 100000, 'rate_bps' => 1500,
            'currency' => 'VND', 'order_id' => 'ord-1',
        ], array_merge($tenantHeaders, ['Idempotency-Key' => 'comm-1']), null, null, [], $tenantUser));
        self::assertSame(201, $created->statusCode(), json_encode($created->payload()));
        self::assertSame(15000, (int) $created->payload()['data']['commission_minor']);
        self::assertSame(85000, (int) $created->payload()['data']['net_minor']);
        $list = $this->controller->commissions($this->request('GET', '/parity/commissions', [], [], $tenantHeaders, null, null, [], $tenantUser));
        self::assertSame(200, $list->statusCode());
        self::assertCount(1, $list->payload()['data']);
        $entry = $this->controller->commissionEntry($this->request('GET', '/parity/commissions/' . $created->payload()['data']['id'], [], [], $tenantHeaders, $created->payload()['data']['id'], null, [], $tenantUser));
        self::assertSame(200, $entry->statusCode());
        $missing = $this->controller->commissionEntry($this->request('GET', '/parity/commissions/nope', [], [], $tenantHeaders, 'nope', null, [], $tenantUser));
        self::assertSame(404, $missing->statusCode());
    }

    public function testCommissionRateAbove100PercentIs422(): void
    {
        $vendor = $this->onboardVendor('V1');
        $response = $this->controller->commission($this->request('POST', '/parity/commissions', [], [
            'vendor_id' => $vendor['id'], 'gross_minor' => 100000, 'rate_bps' => 10001, 'currency' => 'VND',
        ], $this->keyed(['Idempotency-Key' => 'comm-bad'])));
        self::assertSame(422, $response->statusCode());
    }

    public function testCreatePayoutAndTransitions(): void
    {
        $vendor = $this->onboardVendor('V1');
        $created = $this->controller->createPayout($this->request('POST', '/parity/payouts', [], [
            'vendor_id' => $vendor['id'], 'amount_minor' => 50000, 'currency' => 'VND',
        ], $this->keyed(['Idempotency-Key' => 'payout-1'])));
        self::assertSame(201, $created->statusCode(), json_encode($created->payload()));
        self::assertSame('pending', $created->payload()['data']['state']);
        $payoutId = $created->payload()['data']['id'];
        $read = $this->controller->payout($this->request('GET', '/parity/payouts/' . $payoutId, [], [], $this->scopeHeaders(), $payoutId));
        self::assertSame(200, $read->statusCode());
        $held = $this->controller->payoutTransition($this->request('POST', '/parity/payouts/transition', [], [
            'state' => 'held',
        ], $this->keyed(['Idempotency-Key' => 'payout-held']), $payoutId));
        self::assertSame(200, $held->statusCode());
        self::assertSame('held', $held->payload()['data']['state']);
        $blocked = $this->controller->payoutTransition($this->request('POST', '/parity/payouts/transition', [], [
            'state' => 'processing',
        ], $this->keyed(['Idempotency-Key' => 'payout-proc']), $payoutId));
        self::assertSame(503, $blocked->statusCode());
        self::assertSame('BLOCKED_EXTERNAL', $blocked->payload()['meta']['error_code']);
        $bad = $this->controller->payoutTransition($this->request('POST', '/parity/payouts/transition', [], [
            'state' => 'bogus',
        ], $this->keyed(['Idempotency-Key' => 'payout-bad']), $payoutId));
        self::assertSame(422, $bad->statusCode());
        $missing = $this->controller->payout($this->request('GET', '/parity/payouts/nope', [], [], $this->scopeHeaders(), 'nope'));
        self::assertSame(404, $missing->statusCode());
    }

    public function testCreatePayoutMissingVendorIs409(): void
    {
        $response = $this->controller->createPayout($this->request('POST', '/parity/payouts', [], [
            'vendor_id' => 'vendor-nope', 'amount_minor' => 50000, 'currency' => 'VND',
        ], $this->keyed(['Idempotency-Key' => 'payout-nope'])));
        self::assertSame(409, $response->statusCode());
    }

    public function testSplitOrderAndSellerOrders(): void
    {
        // sellerOrders() has the same `tenant_id = ? AND seller_id = ?`
        // filter as ledgerList.
        $tenantHeaders = $this->tenantScopeHeaders();
        $tenantUser = $this->tenantUser();
        $onboarded = $this->controller->onboardVendor($this->request('POST', '/parity/vendors', [], [
            'code' => 'V1', 'name' => 'Vendor One', 'profile' => ['city' => 'HCMC'],
        ], array_merge($tenantHeaders, ['Idempotency-Key' => 'onboard-V1-t']), null, null, [], $tenantUser));
        self::assertSame(201, $onboarded->statusCode(), json_encode($onboarded->payload()));
        $vendor = $onboarded->payload()['data'];
        $split = $this->controller->splitOrder($this->request('POST', '/parity/split-order', [], [
            'order_id' => 'ord-1', 'currency' => 'VND',
            'parts' => [['vendor_id' => $vendor['id'], 'subtotal_minor' => 100000, 'commission_minor' => 15000, 'line_ids' => ['ol-1']]],
        ], array_merge($tenantHeaders, ['Idempotency-Key' => 'split-1']), 'ord-1', null, [], $tenantUser));
        self::assertSame(201, $split->statusCode(), json_encode($split->payload()));
        self::assertSame(['ord-1-' . $vendor['id']], $split->payload()['data']['seller_order_ids']);
        $list = $this->controller->sellerOrders($this->request('GET', '/parity/seller-orders', [], [], $tenantHeaders, null, null, [], $tenantUser));
        self::assertSame(200, $list->statusCode());
        self::assertCount(1, $list->payload()['data']);
    }

    public function testSplitOrderEmptyPartsIs422AndUnknownVendorIs409(): void
    {
        $empty = $this->controller->splitOrder($this->request('POST', '/parity/split-order', [], [
            'order_id' => 'ord-1', 'currency' => 'VND', 'parts' => [],
        ], $this->keyed(['Idempotency-Key' => 'split-empty']), 'ord-1'));
        self::assertSame(422, $empty->statusCode());
        $unknown = $this->controller->splitOrder($this->request('POST', '/parity/split-order', [], [
            'order_id' => 'ord-1', 'currency' => 'VND',
            'parts' => [['vendor_id' => 'vendor-nope', 'subtotal_minor' => 1000]],
        ], $this->keyed(['Idempotency-Key' => 'split-unknown']), 'ord-1'));
        self::assertSame(409, $unknown->statusCode());
    }
}
