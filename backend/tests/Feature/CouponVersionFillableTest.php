<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Coupon\Application\CouponService;
use App\Modules\Platform\Infrastructure\CouponStoreAdapter;
use App\Repositories\CouponRepository;
use Siro\Core\Controller;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Tests\TestCase;

/**
 * PLATFORM-BUG-5 (28 Nov 2026): creating a coupon with APP_DEBUG=true
 * prepended a PHP warning to the JSON response body, breaking strict
 * response.json() callers (the loyalty burn form showed "We couldn't issue
 * your points coupon" even though the code was issued server-side).
 *
 * Root cause: CouponRepository::store() sets 'version' => 1 on every
 * create, but 'version' was missing from Coupon::$fillable, so core
 * Model::fill() discarded it with an E_USER_WARNING. The fix adds
 * 'version' to the model's $fillable.
 */
final class CouponVersionFillableTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
        // Test-only route, mounted exactly like a real coupon-creating
        // endpoint would be (no auth: the warning fires inside the service,
        // before any response is built).
        $this->router->post('/api/test-coupon-version/coupons', [CouponVersionTestController::class, 'store']);
    }

    private function coupons(): CouponService
    {
        return new CouponService(new CouponStoreAdapter(new CouponRepository()));
    }

    public function testCouponCreateEmitsNoWarningWithDebugOn(): void
    {
        $previousEnv = $_ENV['APP_DEBUG'] ?? null;
        $previousGetenv = getenv('APP_DEBUG');
        putenv('APP_DEBUG=true');
        $_ENV['APP_DEBUG'] = 'true';
        /** @var list<string> $warnings */
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            if ($errno === E_USER_WARNING) $warnings[] = $errstr;
            return true;
        });
        try {
            $coupon = $this->coupons()->create([
                'code' => 'PTS-TEST1',
                'rules' => ['type' => 'fixed', 'value' => 5000, 'currency' => 'VND'],
                'state' => 'active',
            ]);
        } finally {
            restore_error_handler();
            if ($previousEnv === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $previousEnv;
            }
            if ($previousGetenv === false) {
                putenv('APP_DEBUG');
            } else {
                putenv('APP_DEBUG=' . $previousGetenv);
            }
        }
        self::assertSame([], $warnings, 'Coupon creation must not trigger a mass-assignment warning');
        self::assertSame(1, $coupon['version'] ?? null, 'The created coupon row must carry version 1');
        $row = Database::table('coupons')->where('code', 'PTS-TEST1')->first();
        self::assertNotNull($row);
        self::assertSame(1, (int) ($row['version'] ?? 0), 'The persisted coupon row must have version 1');
    }

    public function testCouponCreateResponseBodyIsCleanJsonWithDebugOn(): void
    {
        $previousEnv = $_ENV['APP_DEBUG'] ?? null;
        $previousGetenv = getenv('APP_DEBUG');
        $previousDisplayErrors = ini_get('display_errors');
        $previousHtmlErrors = ini_get('html_errors');
        putenv('APP_DEBUG=true');
        $_ENV['APP_DEBUG'] = 'true';
        // Mirror the live front controller (App.php:65): display_errors on.
        ini_set('display_errors', '1');
        ini_set('html_errors', '1');
        try {
            $request = new Request('POST', '/api/test-coupon-version/coupons', [], [], [
                'code' => 'PTS-TEST2',
                'rules' => '{"type":"fixed","value":5000,"currency":"VND"}',
            ], '127.0.0.1');
            ob_start();
            $response = $this->router->dispatch($request);
            $response->send();
            $output = (string) ob_get_clean();
        } finally {
            if ($previousEnv === null) {
                unset($_ENV['APP_DEBUG']);
            } else {
                $_ENV['APP_DEBUG'] = $previousEnv;
            }
            if ($previousGetenv === false) {
                putenv('APP_DEBUG');
            } else {
                putenv('APP_DEBUG=' . $previousGetenv);
            }
            ini_set('display_errors', $previousDisplayErrors === false ? '' : $previousDisplayErrors);
            ini_set('html_errors', $previousHtmlErrors === false ? '' : $previousHtmlErrors);
        }
        self::assertSame(201, $response->statusCode());
        self::assertStringStartsWith('{', ltrim($output), 'Response body must start with JSON, not a PHP warning');
        self::assertStringNotContainsString('Mass assignment discard', $output);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded, 'Response body must be strict-parseable JSON (as the burn form parses it)');
        self::assertSame(1, $decoded['data']['version'] ?? null, 'The created coupon in the response must carry version 1');
    }
}

final class CouponVersionTestController extends Controller
{
    public function store(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['code' => 'required|string', 'rules' => 'nullable|string']);
        $coupon = (new CouponService(new CouponStoreAdapter(new CouponRepository())))->create([
            'code' => $data['code'] ?? '',
            'rules' => $data['rules'] ?? '{}',
            'state' => 'active',
        ]);
        return $this->created($coupon, 'Coupon created');
    }
}
