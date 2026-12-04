<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CampaignAutomationController;
use App\Modules\Platform\Application\CampaignAutomationService;
use Siro\Core\Request;
use Tests\TestCase;

/** Lane-A round 21: CampaignAutomationController show/update + scope arms. */
final class CampaignAutomationControllerCoverageTest extends TestCase
{
    private CampaignAutomationController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new CampaignAutomationController(new CampaignAutomationService());
    }

    public function testShowReturnsDefaults(): void
    {
        $response = $this->controller->show(
            new Request('GET', '/campaign-automation', [], self::scopeHeaders(), [], '127.0.0.1')
        );

        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertFalse($data['enabled'] ?? null);
        self::assertSame(1000, $data['max_messages_per_day'] ?? null);
    }

    public function testUpdatePersistsSettings(): void
    {
        $request = new Request('POST', '/campaign-automation', [], self::scopeHeaders(), ['enabled' => true, 'max_messages_per_day' => 100], '127.0.0.1');
        $request->setUser(['email' => 'admin@example.com']);
        $response = $this->controller->update($request);

        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertTrue($data['enabled'] ?? null);
        self::assertSame(100, $data['max_messages_per_day'] ?? null);
        self::assertNotNull($data['updated_at'] ?? null);
    }

    public function testUpdateRejectsOutOfRangeLimit(): void
    {
        $response = $this->controller->update(
            new Request('POST', '/campaign-automation', [], self::scopeHeaders(), ['max_messages_per_day' => -1], '127.0.0.1')
        );

        self::assertSame(422, $response->statusCode());
    }

    public function testShowReturns403ForUnauthorizedTenantScope(): void
    {
        $response = $this->controller->show(
            new Request('GET', '/campaign-automation', ['tenant_id' => 't1'], self::scopeHeaders(), [], '127.0.0.1')
        );

        self::assertSame(403, $response->statusCode());
    }

    public function testUpdateReturns403ForUnauthorizedTenantScope(): void
    {
        $response = $this->controller->update(
            new Request('POST', '/campaign-automation', ['tenant_id' => 't1'], self::scopeHeaders(), ['enabled' => true], '127.0.0.1')
        );

        self::assertSame(403, $response->statusCode());
    }

    /** @return array<string, string> */
    private static function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }
}
