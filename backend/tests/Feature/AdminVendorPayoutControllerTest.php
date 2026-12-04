<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminVendorPayoutController;
use App\Modules\Vendor\Application\PayoutCsvExportService;
use App\Modules\Vendor\Application\VendorPayoutService;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class AdminVendorPayoutControllerTest extends TestCase
{
    private AdminVendorPayoutController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $payouts = new VendorPayoutService();
        $this->controller = new AdminVendorPayoutController($payouts, new PayoutCsvExportService($payouts));
    }

    private function seedVendor(string $id, string $slug): void
    {
        Database::table('vendors')->insert([
            'id' => $id, 'name' => 'Vendor ' . $id, 'slug' => $slug, 'status' => 'active',
            'commission_bps' => 1000, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedPayout(string $id, string $vendorId, string $state, string $key): void
    {
        Database::table('vendor_payouts')->insert([
            'id' => $id, 'vendor_id' => $vendorId, 'amount_minor' => 100000, 'currency' => 'VND',
            'state' => $state, 'period_start' => '2026-01-01 00:00:00', 'period_end' => '2026-01-31 23:59:59',
            'entries_count' => 0, 'idempotency_key' => $key,
        ]);
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $body @param array<string, string> $headers */
    private function request(array $query = [], array $body = [], array $headers = [], string $id = ''): Request
    {
        $request = new Request('GET', '/api/admin/vendors', $query, $headers, $body);
        if ($id !== '') {
            $request->setParams(['id' => $id]);
        }
        return $request;
    }

    public function testLedgerBadStateIs422AndUnknownVendorIs404(): void
    {
        $this->seedVendor('vendor-1', 'vendor-one');
        $badState = $this->controller->ledger($this->request(['state' => 'bogus'], [], [], 'vendor-1'));
        self::assertSame(422, $badState->statusCode());
        self::assertSame('state must be pending, available, paid, or void', $badState->payload()['message']);

        $missing = $this->controller->ledger($this->request([], [], [], 'missing'));
        self::assertSame(404, $missing->statusCode());
        self::assertSame('Vendor not found', $missing->payload()['message']);
    }

    public function testPayoutsUnknownVendorIs404(): void
    {
        $response = $this->controller->payouts($this->request([], [], [], 'missing'));
        self::assertSame(404, $response->statusCode());
        self::assertSame('Vendor not found', $response->payload()['message']);
    }

    public function testCreatePayoutConflictIs409AndReversedDatesIs422(): void
    {
        $this->seedVendor('vendor-1', 'vendor-one');
        $this->seedVendor('vendor-2', 'vendor-two');
        $this->seedPayout('pay-1', 'vendor-1', 'pending', 'shared-key');

        $conflict = $this->controller->createPayout($this->request(
            [], ['period_start' => '2026-01-01', 'period_end' => '2026-01-31'],
            ['Idempotency-Key' => 'shared-key'], 'vendor-2',
        ));
        self::assertSame(409, $conflict->statusCode());
        self::assertSame('Idempotency key conflicts with another vendor payout', $conflict->payload()['message']);

        $reversed = $this->controller->createPayout($this->request(
            [], ['period_start' => '2026-02-01', 'period_end' => '2026-01-01'],
            ['Idempotency-Key' => 'key-2'], 'vendor-1',
        ));
        self::assertSame(422, $reversed->statusCode());
        self::assertSame('period_start must be before period_end', $reversed->payload()['message']);
    }

    public function testExportCsvUnknownPayoutIs404(): void
    {
        $response = $this->controller->exportCsv($this->request([], [], [], 'missing'));
        self::assertSame(404, $response->statusCode());
        self::assertSame('Vendor payout not found', $response->payload()['message']);
    }

    public function testReconcileRequiresCsvAndKey(): void
    {
        $noCsv = $this->controller->reconcile($this->request([], [], ['Idempotency-Key' => 'rec-1']));
        self::assertSame(422, $noCsv->statusCode());
        self::assertSame('csv is required', $noCsv->payload()['message']);

        $noKey = $this->controller->reconcile($this->request([], ['csv' => "payout_id,status\npay-1,paid"]));
        self::assertSame(422, $noKey->statusCode());
        self::assertSame('A valid Idempotency-Key is required', $noKey->payload()['message']);
    }

    public function testReconcileHappyPath(): void
    {
        $this->seedVendor('vendor-1', 'vendor-one');
        $this->seedPayout('pay-1', 'vendor-1', 'pending', 'key-pay-1');
        $response = $this->controller->reconcile($this->request(
            [], ['csv' => "payout_id,status,amount_minor,currency\npay-1,paid,100000,VND"],
            ['Idempotency-Key' => 'rec-1'],
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertTrue($response->payload()['data']['ok']);
        self::assertSame('paid', Database::select('SELECT state FROM vendor_payouts WHERE id = ?', ['pay-1'])[0]['state']);
    }

    public function testCancelConflictIs409(): void
    {
        $this->seedVendor('vendor-1', 'vendor-one');
        $this->seedPayout('pay-1', 'vendor-1', 'paid', 'key-pay-1');
        $response = $this->controller->cancel($this->request([], [], [], 'pay-1'));
        self::assertSame(409, $response->statusCode());
        self::assertSame('Only pending payouts can be cancelled', $response->payload()['message']);
    }
}
