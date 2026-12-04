<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Platform\Application\CampaignAutomationService;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Tests\TestCase;

/** CampaignAutomationService — scope-owned automation settings. */
final class CampaignAutomationServiceTest extends TestCase
{
    private CampaignAutomationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CampaignAutomationService();
    }

    private static function scope(string $store = 'default'): CommerceScope
    {
        return new CommerceScope($store, 'default', 'en', 'VND');
    }

    public function testGetReturnsDefaultsWhenNoRowExists(): void
    {
        $result = $this->service->get(self::scope());
        self::assertFalse($result['enabled']);
        self::assertSame(1000, $result['max_messages_per_day']);
        self::assertSame(21, $result['quiet_hours_start']);
        self::assertSame(8, $result['quiet_hours_end']);
        self::assertSame(['email'], $result['allowed_channels']);
        self::assertNull($result['updated_at']);
        self::assertSame('default', $result['scope']['store_id']);
    }

    public function testUpdatePersistsAndUpserts(): void
    {
        $scope = self::scope();
        $first = $this->service->update($scope, [
            'enabled' => true, 'max_messages_per_day' => 500,
            'quiet_hours_start' => 22, 'quiet_hours_end' => 7,
            'allowed_channels' => ['email', 'sms'],
        ], 'admin@example.com');
        self::assertTrue($first['enabled']);
        self::assertSame(500, $first['max_messages_per_day']);
        self::assertSame(22, $first['quiet_hours_start']);
        self::assertSame(7, $first['quiet_hours_end']);
        self::assertSame(['email', 'sms'], $first['allowed_channels']);
        self::assertNotEmpty($first['updated_at']);

        $stored = Database::select('SELECT enabled, updated_by FROM campaign_automation_settings WHERE scope_key = ?', [$scope->key()]);
        self::assertSame(1, (int) $stored[0]['enabled']);
        self::assertSame('admin@example.com', $stored[0]['updated_by']);

        // A second update upserts the same row instead of inserting.
        $second = $this->service->update($scope, ['enabled' => false], 'admin@example.com');
        self::assertFalse($second['enabled']);
        self::assertSame(500, $second['max_messages_per_day']);
        self::assertSame(['email', 'sms'], $second['allowed_channels']);
        $rows = Database::select('SELECT COUNT(*) AS n FROM campaign_automation_settings WHERE scope_key = ?', [$scope->key()]);
        self::assertSame(1, (int) $rows[0]['n']);
    }

    public function testUpdatePartialKeepsCurrentValues(): void
    {
        $scope = self::scope();
        $this->service->update($scope, ['max_messages_per_day' => 250, 'allowed_channels' => ['sms']], 'admin');
        $result = $this->service->update($scope, ['quiet_hours_end' => 6], 'admin');
        self::assertFalse($result['enabled']);
        self::assertSame(250, $result['max_messages_per_day']);
        self::assertSame(21, $result['quiet_hours_start']);
        self::assertSame(6, $result['quiet_hours_end']);
        self::assertSame(['sms'], $result['allowed_channels']);
    }

    public function testScopesAreIsolated(): void
    {
        $this->service->update(self::scope('default'), ['enabled' => true], 'admin');
        $other = $this->service->get(self::scope('store-b'));
        self::assertFalse($other['enabled']);
        self::assertNull($other['updated_at']);
    }

    public function testGetCoercesStoredRowValues(): void
    {
        $scope = self::scope();
        Database::connection()->prepare(
            'INSERT INTO campaign_automation_settings (scope_key, enabled, max_messages_per_day, quiet_hours_start, quiet_hours_end, allowed_channels_json, updated_at, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$scope->key(), 1, '42', '20', '9', '["email", 7, "sms"]', '2026-01-01 00:00:00', 'admin']);
        $result = $this->service->get($scope);
        self::assertTrue($result['enabled']);
        self::assertSame(42, $result['max_messages_per_day']);
        self::assertSame(20, $result['quiet_hours_start']);
        self::assertSame(9, $result['quiet_hours_end']);
        // Non-string channel entries are filtered out on read — but get()
        // does not re-index (unlike update()), so keys are preserved.
        self::assertSame([0 => 'email', 2 => 'sms'], $result['allowed_channels']);
        self::assertSame('2026-01-01 00:00:00', $result['updated_at']);
    }

    public function testUpdateGuards(): void
    {
        $scope = self::scope();
        $cases = [
            [['max_messages_per_day' => -1], 'max_messages_per_day must be between 0 and 100000'],
            [['max_messages_per_day' => 100001], 'max_messages_per_day must be between 0 and 100000'],
            [['quiet_hours_start' => 24], 'Quiet hours must be whole hours from 0 to 23'],
            [['quiet_hours_end' => -1], 'Quiet hours must be whole hours from 0 to 23'],
            [['allowed_channels' => []], 'Only email and sms channels are supported'],
            [['allowed_channels' => ['push']], 'Only email and sms channels are supported'],
            [['allowed_channels' => 'email'], 'Only email and sms channels are supported'],
            [['enabled' => 'yes'], 'enabled must be boolean'],
        ];
        foreach ($cases as [$data, $message]) {
            try {
                $this->service->update($scope, $data, 'admin');
                self::fail('Expected InvalidArgumentException: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        // Nothing was persisted by the rejected updates.
        self::assertNull($this->service->get($scope)['updated_at']);
    }
}
