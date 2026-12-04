<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ConfigurationController;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: ConfigurationController update() number-field validation
 * and values read-back through index()/showSection().
 *
 * VERIFIED UNTESTABLE (see PROGRESS-21.md):
 * - color validation (188): no registered ConfigurationRegistry field has
 *   type 'color', so the branch can never fire.
 */
final class ConfigurationControllerCoverageTest extends TestCase
{
    private ConfigurationController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ConfigurationController();
    }

    public function testUpdateSavesNumberField(): void
    {
        $response = $this->update('catalog', 'inventory', ['out_of_stock_threshold' => 5]);

        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(1, $data['version'] ?? null);
    }

    public function testIndexReturnsSavedValues(): void
    {
        $this->update('catalog', 'inventory', ['out_of_stock_threshold' => 5]);

        $response = $this->controller->index(
            new Request('GET', '/configuration', [], [], [], '127.0.0.1')
        );

        self::assertSame(200, $response->statusCode());
        $values = $response->payload()['data']['values'] ?? null;
        self::assertIsArray($values);
        self::assertSame(5, $values['catalog.inventory.out_of_stock_threshold'] ?? null);
    }

    public function testShowSectionReturnsSavedValuesAndVersion(): void
    {
        $this->update('catalog', 'inventory', ['out_of_stock_threshold' => 5]);

        $request = new Request('GET', '/configuration/catalog/inventory', [], [], [], '127.0.0.1');
        $request->setParams(['group' => 'catalog', 'section' => 'inventory']);
        $response = $this->controller->showSection($request);

        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(5, $data['values']['out_of_stock_threshold'] ?? null);
        self::assertSame(1, $data['version'] ?? null);
    }

    /** @param array<string, mixed> $values */
    private function update(string $group, string $section, array $values): \Siro\Core\Response
    {
        $request = new Request('POST', '/configuration', [], [], ['values' => $values], '127.0.0.1');
        $request->setParams(['group' => $group, 'section' => $section]);

        return $this->controller->update($request);
    }
}
