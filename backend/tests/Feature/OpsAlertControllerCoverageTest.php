<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\OpsAlertController;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: OpsAlertController index/ack + OpsAlertService list/ack.
 *
 * VERIFIED UNTESTABLE (see PROGRESS-21.md):
 * - OpsAlertController line 28 (empty-kind 422): DEAD — Arr::requiredParam()
 *   already throws InvalidArgumentException for ''/non-string, so the guard
 *   can never see an empty kind.
 */
final class OpsAlertControllerCoverageTest extends TestCase
{
    public function testIndexListsAllAlerts(): void
    {
        $this->insertAlert('refund_spike', 'open');
        $this->insertAlert('payment_fail_spike', 'acked');

        $response = (new OpsAlertController())->index(
            new Request('GET', '/ops-alerts', [], [], [], '127.0.0.1')
        );

        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertCount(2, $data);
    }

    public function testIndexFiltersByState(): void
    {
        $this->insertAlert('refund_spike', 'open');
        $this->insertAlert('payment_fail_spike', 'acked');

        $response = (new OpsAlertController())->index(
            new Request('GET', '/ops-alerts', ['state' => 'open'], [], [], '127.0.0.1')
        );

        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertCount(1, $data);
        self::assertSame('refund_spike', $data[0]['kind'] ?? null);
    }

    public function testAckAcknowledgesOpenAlert(): void
    {
        $this->insertAlert('refund_spike', 'open');

        $request = new Request('POST', '/ops-alerts/ack', [], [], [], '127.0.0.1');
        $request->setParams(['kind' => 'refund_spike']);
        $response = (new OpsAlertController())->ack($request);

        self::assertSame(200, $response->statusCode());
        $row = Database::table('ops_anomaly_alerts')->where('kind', 'refund_spike')->first();
        self::assertIsArray($row);
        self::assertSame('acked', $row['state'] ?? null);
        self::assertNotNull($row['acked_at'] ?? null);
    }

    public function testAckReturns404ForUnknownKind(): void
    {
        $request = new Request('POST', '/ops-alerts/ack', [], [], [], '127.0.0.1');
        $request->setParams(['kind' => 'no_such_alert']);
        $response = (new OpsAlertController())->ack($request);

        self::assertSame(404, $response->statusCode());
    }

    private function insertAlert(string $kind, string $state): void
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO ops_anomaly_alerts (id, kind, state, window_hours, observed, baseline_x100, ratio_x100, first_seen_at, last_seen_at, acked_at, computed_at) VALUES (?, ?, ?, 24, 10, 100, 1000, ?, ?, NULL, ?)'
        );
        $stmt->execute(['alert-' . $kind, $kind, $state, '2026-12-03 00:00:00', '2026-12-03 01:00:00', '2026-12-03 01:00:00']);
    }
}
