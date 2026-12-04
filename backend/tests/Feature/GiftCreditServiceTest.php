<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Promotion\Application\GiftCreditService;
use Siro\Core\Database;
use Tests\TestCase;

/** GiftCreditService — issue/redeem/expire entry points + lookup failure arms. */
final class GiftCreditServiceTest extends TestCase
{
    private GiftCreditService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GiftCreditService();
    }

    public function testIssueAndReplay(): void
    {
        $issued = $this->service->issue('cust-1', 50000, 'vnd', 'key-issue-1');
        self::assertSame('cust-1', $issued['owner_customer_id']);
        self::assertSame(50000, (int) $issued['balance_minor']);
        self::assertSame('VND', $issued['currency']);
        self::assertSame('active', $issued['state']);
        self::assertStringStartsWith('GC-', (string) $issued['code']);

        $replay = $this->service->issue('cust-1', 50000, 'vnd', 'key-issue-1');
        self::assertSame($issued['id'], $replay['id']);
        self::assertSame($issued['code'], $replay['code']);
    }

    public function testIssueEmptyOwnerIsUnbound(): void
    {
        $issued = $this->service->issue('', 10000, 'USD', 'key-issue-2');
        self::assertNull($issued['owner_customer_id']);
    }

    public function testRedeemByIdAndExhaust(): void
    {
        $issued = $this->service->issue('cust-1', 10000, 'VND', 'key-redeem-1');
        $after = $this->service->redeem((string) $issued['id'], 'cust-1', 4000, 'VND', 'key-redeem-2');
        self::assertSame(6000, (int) $after['balance_minor']);
        self::assertSame('active', $after['state']);
        $exhausted = $this->service->redeem((string) $issued['id'], 'cust-1', 6000, 'VND', 'key-redeem-3');
        self::assertSame(0, (int) $exhausted['balance_minor']);
        self::assertSame('exhausted', $exhausted['state']);
    }

    public function testRedeemGuards(): void
    {
        $issued = $this->service->issue('cust-1', 10000, 'VND', 'key-redeem-4');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Credit belongs to another customer');
        $this->service->redeem((string) $issued['id'], 'cust-2', 1000, 'VND', 'key-redeem-5');
    }

    public function testRedeemInsufficientBalance(): void
    {
        $issued = $this->service->issue('cust-1', 1000, 'VND', 'key-redeem-6');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Insufficient credit balance');
        $this->service->redeem((string) $issued['id'], 'cust-1', 2000, 'VND', 'key-redeem-7');
    }

    public function testRedeemUnknownCredit(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Credit not found');
        $this->service->redeem('no-such-credit', 'cust-1', 1000, 'VND', 'key-redeem-8');
    }

    public function testRedeemExpiredCreditMarksItExpired(): void
    {
        $issued = $this->service->issueCredit(null, 'cust-1', 'gift', 10000, 'VND', 'key-exp-1', '2020-01-01 00:00:00');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Credit has expired');
        try {
            $this->service->redeem((string) $issued['id'], 'cust-1', 1000, 'VND', 'key-exp-2');
        } finally {
            $row = Database::connection()->query("SELECT state FROM gift_credits WHERE id = '" . $issued['id'] . "'")->fetch();
            self::assertSame('expired', $row['state']);
        }
    }

    public function testExpire(): void
    {
        $issued = $this->service->issue('cust-1', 10000, 'VND', 'key-expire-1');
        $expired = $this->service->expire((string) $issued['id'], 'key-expire-2');
        self::assertSame('expired', $expired['state']);
        $again = $this->service->expire((string) $issued['id'], 'key-expire-3');
        self::assertSame('expired', $again['state']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Credit not found');
        $this->service->expire('no-such-credit', 'key-expire-4');
    }

    public function testLookupsReturnNullWhenTablesAreMissing(): void
    {
        // The byCode/byId/byKey lookups swallow query failures and return
        // null instead of bubbling the database error.
        Database::connection()->exec('DROP TABLE gift_credits');
        self::assertNull($this->service->balance('GC-ANYTHING'));
        Database::connection()->exec('DROP TABLE gift_credit_ledger');
        self::assertNull($this->service->findByKey('any-key'));
    }
}
