<?php

declare(strict_types=1);

namespace Tests\Workflow;

use PHPUnit\Framework\TestCase;

final class RemainingOperationsTest extends TestCase
{
    public function testLocalSafetyMarkersArePresent(): void
    {
        $service = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Modules/Payment/Application/PaymentReconciliationService.php');
        self::assertStringContainsString('provider_operation_skipped', $service);
        $repository = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Repositories/OrderRepository.php');
        self::assertStringContainsString('lockForUpdate', $repository);
    }

    public function testGuestRecoveryLocksTheOrderRow(): void
    {
        // Regression: the M1 append rework dropped the only
        // lockForUpdate() in OrderRepository, so concurrent guest
        // recoveries for one order could interleave their
        // prune-and-mint sequences. The lock must live on the
        // order-row read inside recoverGuestAccess(), not just
        // anywhere in the file.
        $repository = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Repositories/OrderRepository.php');
        $start = strpos($repository, 'function recoverGuestAccess');
        self::assertNotFalse($start);
        $end = strpos($repository, 'function findTransitionByIdempotency', $start);
        self::assertNotFalse($end);
        $method = substr($repository, $start, $end - $start);
        self::assertStringContainsString('lockForUpdate', $method);
    }
}
