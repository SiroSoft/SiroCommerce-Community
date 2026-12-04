<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ConfigurationController;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: ConfigurationController silent DB-failure catches
 * (allValues 220, valuesForSection 237, sectionVersion 259, idempotency
 * lookup 118). Own file: it drops the configuration_values table.
 */
final class ConfigurationControllerDbFailureTest extends TestCase
{
    public function testIndexReturnsEmptyValuesWhenTableIsGone(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS configuration_values');
        $response = (new ConfigurationController())->index(
            new Request('GET', '/configuration', [], [], [], '127.0.0.1')
        );

        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']['values'] ?? null);
    }

    public function testShowSectionReturnsDefaultsWhenTableIsGone(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS configuration_values');
        $request = new Request('GET', '/configuration/catalog/inventory', [], [], [], '127.0.0.1');
        $request->setParams(['group' => 'catalog', 'section' => 'inventory']);
        $response = (new ConfigurationController())->showSection($request);

        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(0, $data['values']['out_of_stock_threshold'] ?? null);
        self::assertSame(0, $data['version'] ?? null);
    }

    public function testUpdateWithIdempotencyKeyFailsWhenTableIsGone(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS configuration_values');
        $this->expectException(\PDOException::class);
        $request = new Request('POST', '/configuration', [], ['Idempotency-Key' => 'cov-key-1'], ['values' => ['out_of_stock_threshold' => 5]], '127.0.0.1');
        $request->setParams(['group' => 'catalog', 'section' => 'inventory']);
        (new ConfigurationController())->update($request);
    }
}
