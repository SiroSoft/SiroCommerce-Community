<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminVendorPayoutController;
use App\Modules\Vendor\Application\PayoutCsvExportService;
use App\Modules\Vendor\Application\VendorPayoutService;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/** AdminVendorPayoutController gap arms: 404s, export catches, reconcile row-limit. */
final class AdminVendorPayoutControllerGapTest extends TestCase
{
    private AdminVendorPayoutController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $payouts = new VendorPayoutService();
        $this->controller = new AdminVendorPayoutController($payouts, new PayoutCsvExportService($payouts));
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    private function request(array $body = [], array $headers = [], string $id = ''): Request
    {
        $request = new Request('POST', '/api/admin/vendors', [], $headers, $body);
        if ($id !== '') {
            $request->setParams(['id' => $id]);
        }

        return $request;
    }

    public function testCreatePayoutUnknownVendorReturns404(): void
    {
        $response = $this->controller->createPayout($this->request(
            ['period_start' => '2026-01-01', 'period_end' => '2026-01-31'],
            ['Idempotency-Key' => 'gap-create-1'],
            'vendor-nope',
        ));
        self::assertSame(404, $response->statusCode());
    }

    public function testExportCsvMissingIdReturns422(): void
    {
        $response = $this->controller->exportCsv($this->request());
        self::assertSame(422, $response->statusCode());
    }

    public function testExportCsvPayoutsTableMissingReturns500(): void
    {
        Database::connection()->exec('DROP TABLE vendor_payouts');
        $response = $this->controller->exportCsv($this->request([], [], 'payout-1'));
        self::assertSame(500, $response->statusCode());
    }

    public function testReconcileOversizedCsvReturns422(): void
    {
        $lines = ['payout_id,status'];
        for ($i = 0; $i < 5001; $i++) {
            $lines[] = 'payout-' . $i . ',paid';
        }
        $response = $this->controller->reconcile($this->request(
            ['csv' => implode("\n", $lines)],
            ['Idempotency-Key' => 'gap-rec-1'],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('5,000 rows', (string) json_encode($response->payload()));
    }

    public function testCancelUnknownPayoutReturns404(): void
    {
        $response = $this->controller->cancel($this->request([], [], 'payout-nope'));
        self::assertSame(404, $response->statusCode());
    }
}
