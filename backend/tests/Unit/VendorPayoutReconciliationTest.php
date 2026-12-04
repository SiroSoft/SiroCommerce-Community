<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Vendor\Application\VendorPayoutReconciliationService;
use App\Modules\Vendor\Application\VendorPayoutService;
use Siro\Core\Database;
use Tests\TestCase;

final class VendorPayoutReconciliationTest extends TestCase
{
    private VendorPayoutReconciliationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new VendorPayoutReconciliationService(new VendorPayoutService());
    }

    private function seedPayout(string $id, string $state, int $amountMinor = 100000, string $currency = 'VND'): void
    {
        Database::table('vendor_payouts')->insert([
            'id' => $id, 'vendor_id' => 'vendor-1', 'amount_minor' => $amountMinor,
            'currency' => $currency, 'state' => $state,
            'period_start' => '2026-01-01 00:00:00', 'period_end' => '2026-01-31 23:59:59',
            'entries_count' => 0, 'idempotency_key' => 'key-' . $id,
        ]);
    }

    private function stateOf(string $id): string
    {
        $rows = Database::select('SELECT state FROM vendor_payouts WHERE id = ?', [$id]);
        return (string) ($rows[0]['state'] ?? '');
    }

    private static function csv(array $rows): string
    {
        $lines = ['payout_id,status,amount_minor,currency,reference,reason'];
        foreach ($rows as $row) {
            $lines[] = implode(',', $row);
        }
        return implode("\n", $lines);
    }

    public function testEmptyCsvReturnsError(): void
    {
        foreach (['', "payout_id,status,amount_minor,currency,reference,reason", "id,state\np1,paid"] as $csv) {
            $result = $this->service->reconcile($csv);
            self::assertFalse($result['ok']);
            self::assertSame(1, $result['errors']);
            self::assertSame('CSV has no payout rows', $result['results'][0]['error']);
        }
    }

    public function testMissingPayoutIdOrStatusIsError(): void
    {
        $result = $this->service->reconcile(self::csv([['', 'paid', '100000', 'VND', '', '']]));
        self::assertFalse($result['ok']);
        self::assertSame(1, $result['errors']);
        self::assertSame('payout_id and status are required', $result['results'][0]['error']);
    }

    public function testPaidPendingMarksPaidAndDryRunDoesNot(): void
    {
        $this->seedPayout('pay-1', 'pending');
        $result = $this->service->reconcile(self::csv([['pay-1', 'paid', '100000', 'VND', 'REF-1', '']]));
        self::assertTrue($result['ok']);
        self::assertSame(1, $result['paid']);
        self::assertSame('marked_paid', $result['results'][0]['action']);
        self::assertSame('paid', $this->stateOf('pay-1'));

        $this->seedPayout('pay-2', 'pending');
        $dry = $this->service->reconcile(self::csv([['pay-2', 'settled', '100000', 'VND', '', '']]), true);
        self::assertTrue($dry['ok']);
        self::assertSame('would_mark_paid', $dry['results'][0]['action']);
        self::assertSame('pending', $this->stateOf('pay-2'));
    }

    public function testAlreadyPaidSkipsAndFailedAndReturnedHappyPaths(): void
    {
        $this->seedPayout('pay-3', 'paid');
        $this->seedPayout('pay-4', 'pending');
        $this->seedPayout('pay-5', 'paid');
        $result = $this->service->reconcile(self::csv([
            ['pay-3', 'paid', '100000', 'VND', '', ''],
            ['pay-4', 'rejected', '100000', 'VND', '', 'bank refused'],
            ['pay-5', 'reversed', '100000', 'VND', '', 'chargeback'],
        ]));
        self::assertTrue($result['ok']);
        self::assertSame(1, $result['skipped']);
        self::assertSame(1, $result['failed']);
        self::assertSame(1, $result['returned']);
        self::assertSame('already_paid', $result['results'][0]['action']);
        self::assertSame('marked_failed', $result['results'][1]['action']);
        self::assertSame('marked_returned', $result['results'][2]['action']);
        self::assertSame('failed', $this->stateOf('pay-4'));
        self::assertSame('returned', $this->stateOf('pay-5'));
    }

    public function testAmountAndCurrencyMismatchAreErrors(): void
    {
        $this->seedPayout('pay-6', 'pending', 100000, 'VND');
        $amount = $this->service->reconcile(self::csv([['pay-6', 'paid', '99999', 'VND', '', '']]));
        self::assertSame('Amount does not match the payout', $amount['results'][0]['error']);
        self::assertSame('pending', $this->stateOf('pay-6'));

        $currency = $this->service->reconcile(self::csv([['pay-6', 'paid', '100000', 'USD', '', '']]));
        self::assertSame('Currency does not match the payout', $currency['results'][0]['error']);
        self::assertSame('pending', $this->stateOf('pay-6'));
    }

    public function testIllegalTransitionsConflict(): void
    {
        $this->seedPayout('pay-7', 'failed');
        $this->seedPayout('pay-8', 'paid');
        $this->seedPayout('pay-9', 'pending');
        $result = $this->service->reconcile(self::csv([
            ['pay-7', 'paid', '100000', 'VND', '', ''],
            ['pay-8', 'failed', '100000', 'VND', '', ''],
            ['pay-9', 'returned', '100000', 'VND', '', ''],
        ]));
        self::assertFalse($result['ok']);
        self::assertSame(3, $result['errors']);
        self::assertSame('Cannot mark paid from state failed', $result['results'][0]['error']);
        self::assertSame('Cannot mark failed from state paid', $result['results'][1]['error']);
        self::assertSame('Cannot mark returned from state pending', $result['results'][2]['error']);
    }

    public function testUnknownPayoutAndUnsupportedStatusAreErrors(): void
    {
        $result = $this->service->reconcile(self::csv([
            ['missing', 'paid', '100000', 'VND', '', ''],
            ['also-missing', 'mystery', '100000', 'VND', '', ''],
        ]));
        self::assertFalse($result['ok']);
        self::assertSame('Payout not found', $result['results'][0]['error']);
        // An unknown payout id fails before the status is evaluated.
        $this->seedPayout('pay-10', 'pending');
        $unsupported = $this->service->reconcile(self::csv([['pay-10', 'mystery', '100000', 'VND', '', '']]));
        self::assertSame('Unsupported reconciliation status: mystery', $unsupported['results'][0]['error']);
    }
}
