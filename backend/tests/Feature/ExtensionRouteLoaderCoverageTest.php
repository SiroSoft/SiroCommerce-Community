<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ExtensionInterface;
use App\Extension\ExtensionRegistry;
use App\Models\Extension;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use Siro\Core\Router;
use Tests\TestCase;

/**
 * Lane-A round 21: coverage for ExtensionRouteLoader mount paths.
 * Uses the real siro/abandoned-cart extension (routes.php on disk) plus a
 * temp-base extension reached via chdir for the nested-routes.php arm.
 */
final class ExtensionRouteLoaderCoverageTest extends TestCase
{
    private string $base = '';

    private string $cwd = '';

    protected function setUp(): void
    {
        parent::setUp();
        ExtensionRegistry::reset();
        $this->base = (string) sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ext-route-cov-' . uniqid();
        mkdir($this->base, 0775, true);
        $this->cwd = (string) getcwd();
    }

    protected function tearDown(): void
    {
        if ($this->cwd !== '') {
            @chdir($this->cwd);
        }
        ExtensionRegistry::reset();
        $this->removeDir($this->base);
        parent::tearDown();
    }

    public function testMountRegistersEnabledExtensionRoutes(): void
    {
        Extension::create([
            'id' => 'siro/abandoned-cart',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $router = new Router();
        ExtensionRouteLoader::mount($router, []);

        $paths = [];
        foreach ($router->getRoutes() as $route) {
            $paths[$route['method'] . ' ' . $route['path']] = $route;
        }
        self::assertArrayHasKey('GET /api/ext/siro/abandoned-cart/admin/overview', $paths);
        self::assertArrayHasKey('GET /api/ext/siro/abandoned-cart/admin/snapshots', $paths);
        self::assertArrayHasKey('POST /api/ext/siro/abandoned-cart/coupons', $paths);

        // cap: tokens become auth middleware; POST also gets idempotency.
        // getRoutes() reports middleware as a comma-joined string.
        $overview = $paths['GET /api/ext/siro/abandoned-cart/admin/overview'];
        self::assertStringContainsString('auth', (string) $overview['middleware']);
        self::assertStringContainsString('throttle:60,1', (string) $overview['middleware']);
        $coupons = $paths['POST /api/ext/siro/abandoned-cart/coupons'];
        self::assertStringContainsString(\App\Middleware\ExtensionIdempotencyMiddleware::class, (string) $coupons['middleware']);
    }

    public function testMountSecondTimeLogsCollisionInsteadOfThrowing(): void
    {
        Extension::create([
            'id' => 'siro/abandoned-cart',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $router = new Router();
        ExtensionRouteLoader::mount($router, []);
        $first = count($router->getRoutes());

        // Same router, same routes: the collision throw is caught per id.
        ExtensionRouteLoader::mount($router, []);
        self::assertCount($first, $router->getRoutes());
        self::assertSame(4, $first);
    }

    public function testMountSkipsRegisteredExtensionWithoutRoutesFile(): void
    {
        ExtensionRegistry::register(new CovRouteStubExtension());
        Extension::create([
            'id' => 'cov/route-stub',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $router = new Router();
        ExtensionRouteLoader::mount($router, []);
        self::assertSame([], $router->getRoutes());
    }

    public function testMountSkipsUnknownExtensionId(): void
    {
        Extension::create([
            'id' => 'cov/route-ghost',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);
        $router = new Router();
        ExtensionRouteLoader::mount($router, []);
        self::assertSame([], $router->getRoutes());
    }

    public function testMountIgnoresRouterWithoutGroupMethod(): void
    {
        ExtensionRouteLoader::mount(new \stdClass(), []);
        self::assertTrue(true); // returns early, no throw
    }

    public function testMountFindsNestedRoutesFile(): void
    {
        // Fake extension under a temp base; the loader resolves the base from
        // getcwd(), so chdir there for the mount (restored in tearDown).
        $extDir = $this->base . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Extensions' . DIRECTORY_SEPARATOR . 'Cov' . DIRECTORY_SEPARATOR . 'Route';
        mkdir($extDir, 0775, true);
        $classFile = $extDir . DIRECTORY_SEPARATOR . 'Extension.php';
        file_put_contents($classFile, "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Extensions\\Cov\\Route;\n\nuse App\\Contracts\\ExtensionInterface;\n\nfinal class Extension implements ExtensionInterface\n{\n"
            . "    public static function id(): string { return 'cov/route-nested'; }\n"
            . "    public static function compatibleCore(): string { return '^1.0'; }\n"
            . "    public static function compatibleCommerce(): string { return '^0.3'; }\n"
            . "    public function config(): array { return []; }\n"
            . "    public function boot(): void {}\n"
            . "    public function shutdown(): void {}\n"
            . "    public function paymentGateways(): array { return []; }\n"
            . "    public function shippingProviders(): array { return []; }\n"
            . "}\n");
        require_once $classFile;

        // routes.php lives ONLY at the nested <Name>/<Name>/routes.php path.
        $nestedDir = $extDir . DIRECTORY_SEPARATOR . 'Route';
        mkdir($nestedDir, 0775, true);
        file_put_contents($nestedDir . DIRECTORY_SEPARATOR . 'routes.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    ['GET', 'ping', [\\Tests\\Feature\\CovRouteController::class, 'ping'], ['public']],\n];\n");

        Extension::create([
            'id' => 'cov/route-nested',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{}',
        ]);

        $router = new Router();
        try {
            chdir($this->base);
            ExtensionRouteLoader::mount($router, []);
        } finally {
            chdir($this->cwd);
        }

        $paths = [];
        foreach ($router->getRoutes() as $route) {
            $paths[$route['method'] . ' ' . $route['path']] = true;
        }
        self::assertArrayHasKey('GET /api/ext/cov/route-nested/ping', $paths);
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($item->isDir()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

final class CovRouteStubExtension implements ExtensionInterface
{
    public static function id(): string
    {
        return 'cov/route-stub';
    }

    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    public function config(): array
    {
        return [];
    }

    public function boot(): void
    {
    }

    public function shutdown(): void
    {
    }

    public function paymentGateways(): array
    {
        return [];
    }

    public function shippingProviders(): array
    {
        return [];
    }
}

final class CovRouteController
{
    public function ping(): void
    {
    }
}
