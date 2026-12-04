<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\OpsAlertController;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: OpsAlertService degrades gracefully when the
 * ops_anomaly_alerts table is gone (list() -> [], ack() -> false).
 * Own file: it drops the table.
 */
final class OpsAlertControllerDbFailureTest extends TestCase
{
    public function testIndexReturnsEmptyWhenTableIsGone(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ops_anomaly_alerts');
        $response = (new OpsAlertController())->index(
            new Request('GET', '/ops-alerts', [], [], [], '127.0.0.1')
        );

        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data'] ?? null);
    }

    public function testAckReturns404WhenTableIsGone(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ops_anomaly_alerts');
        $request = new Request('POST', '/ops-alerts/ack', [], [], [], '127.0.0.1');
        $request->setParams(['kind' => 'refund_spike']);
        $response = (new OpsAlertController())->ack($request);

        self::assertSame(404, $response->statusCode());
    }
}
