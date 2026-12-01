<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\OrderRepository;
use Tests\TestCase;

final class RemainingOperationsTest extends TestCase
{
    public function testGuestRecoveryMintsWithoutRotatingTheExistingToken(): void
    {
        $orders = new OrderRepository();
        $orders->createOrder(['id' => 'recover-order', 'number' => 'REC-1', 'guest_email' => 'guest@example.test', 'currency' => 'VND', 'subtotal_minor' => 100, 'grand_total_minor' => 100, 'state' => 'pending', 'idempotency_key' => 'recover-order-key']);
        $first = $orders->recoverGuestAccess('REC-1', 'guest@example.test');
        $second = $orders->recoverGuestAccess('REC-1', 'guest@example.test');
        self::assertNotSame($first['token'], $second['token']);
        // M1: recovery appends a row instead of rotating — both tokens
        // stay valid until they expire, so a link in an older mail keeps
        // working after a newer mail is sent.
        self::assertTrue($orders->guestTokenIsValid('recover-order', $first['token']));
        self::assertTrue($orders->guestTokenIsValid('recover-order', $second['token']));
        // The minted token lives 7 days, matching the place-time token
        // (recovery used to mint 24h tokens).
        $expires = strtotime((string) $second['expires_at']);
        self::assertGreaterThan(time() + 6 * 86400, $expires);
        self::assertLessThanOrEqual(time() + 7 * 86400 + 120, $expires);
    }
}
