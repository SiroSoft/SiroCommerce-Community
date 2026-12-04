<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Extension\Application\ExtensionRouteLoader;
use Siro\Core\Database;
use Siro\Core\Router;
use Tests\TestCase;

/**
 * Lane-A round 21: ExtensionRouteLoader::mount() must skip cleanly when the
 * enabled-ids query fails (e.g. extensions table missing). Kept in its own
 * file because it drops the extensions table in this class's sqlite file.
 */
final class ExtensionRouteLoaderDbFailureTest extends TestCase
{
    public function testMountSkipsWhenEnabledIdsQueryFails(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS extensions');
        $router = new Router();
        // Must not throw: the failure is logged and mounting is skipped.
        ExtensionRouteLoader::mount($router, []);
        self::assertSame([], $router->getRoutes());
    }
}
