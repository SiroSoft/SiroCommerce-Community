<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\CouponRepository;
use App\Repositories\OrderRepository;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * PLATFORM-BUG-6 (28 Nov 2026): POST /api/promotions/preview returned 200
 * "Coupon valid" for a valid coupon, but the success payload carried no
 * `eligibility` (or `status`) field. The storefront normalizer
 * (apps/storefront/src/purchase/api-adapter.ts) reads
 * `item.eligibility ?? item.status` and defaults to "unknown", so
 * PurchaseService.previewVoucher() threw "This voucher cannot be applied"
 * for EVERY valid voucher in the UI — even though the API place path with
 * the same code worked. The fix adds 'eligibility' => 'eligible' to the
 * promotion-preview success payload (PromotionService::evaluate()).
 *
 * Same-file follow-up: the Order `created_at` mass-assignment warning that
 * prefixes POST /api/checkout/place bodies (REVERIFY-REPORT-3 §6.2) is the
 * same one-line $fillable pattern as PLATFORM-BUG-5 — PlaceOrderService
 * passes 'created_at' on every create and Order::$timestamps is false, so
 * nothing else sets it. Fixed here by adding 'created_at' to
 * Order::$fillable; the persisted value changes from NULL (column is
 * nullable, no default) to the timestamp the place flow already supplies.
 */
final class PromotionPreviewEligibilityTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';

        $coupons = new CouponRepository();
        // VND fixed burn-style coupon, mirroring the loyalty burn rules.
        $coupons->store(['code' => 'PTS-B6TEST', 'rules' => '{"type":"fixed","value":5000,"currency":"VND"}', 'state' => 'active']);
        $coupons->store(['code' => 'PCT10', 'rules' => '{"type":"percent","value":10,"currency":"VND"}', 'state' => 'active']);
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers @return array{status: int, json: mixed} */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $e) {
            $response = $e->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        /** @var array{status: int, json: mixed} $out */
        $out = ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
        return $out;
    }

    public function testPreviewSuccessCarriesEligibilityEligible(): void
    {
        // Minimal VND call: no lines, no context — the branch that
        // previously returned only discount_minor + coupon_id.
        $preview = $this->call('POST', '/api/promotions/preview', [
            'code' => 'PTS-B6TEST',
            'subtotal_minor' => 25000,
            'currency' => 'VND',
        ]);
        self::assertSame(200, $preview['status']);
        /** @var array<string, mixed> $data */
        $data = is_array($preview['json']['data'] ?? null) ? $preview['json']['data'] : [];
        self::assertSame('eligible', $data['eligibility'] ?? null, 'A successful preview must carry eligibility "eligible" for the storefront normalizer');
        self::assertSame(5000, $data['discount_minor'] ?? null);
        self::assertSame('Coupon valid', $preview['json']['message'] ?? null);
    }

    public function testPreviewSuccessCarriesEligibilityWithLinesAndContext(): void
    {
        $preview = $this->call('POST', '/api/promotions/preview', [
            'code' => 'PCT10',
            'subtotal_minor' => 100000,
            'currency' => 'VND',
            'lines' => [['product_id' => 'p-1', 'variant_id' => 'v-1', 'qty' => 2, 'unit_price_minor' => 50000]],
            'customer_group_id' => '',
        ]);
        self::assertSame(200, $preview['status']);
        /** @var array<string, mixed> $data */
        $data = is_array($preview['json']['data'] ?? null) ? $preview['json']['data'] : [];
        self::assertSame('eligible', $data['eligibility'] ?? null);
        self::assertSame(10000, $data['discount_minor'] ?? null);
        self::assertSame('PCT10', $data['code'] ?? null);
    }

    public function testPreviewErrorIsNotEligible(): void
    {
        $preview = $this->call('POST', '/api/promotions/preview', [
            'code' => 'NOPE',
            'subtotal_minor' => 25000,
            'currency' => 'VND',
        ]);
        self::assertSame(422, $preview['status']);
        /** @var array<string, mixed> $data */
        $data = is_array($preview['json']['data'] ?? null) ? $preview['json']['data'] : [];
        self::assertNotSame('eligible', $data['eligibility'] ?? null, 'A rejected preview must never claim eligibility "eligible"');
    }

    public function testOrderCreateEmitsNoWarningWithDebugOnAndPersistsCreatedAt(): void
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
        $createdAt = '2026-11-28 04:30:00';
        try {
            $order = (new OrderRepository())->createOrder([
                'id' => 'ord-b6test',
                'number' => 'SC-B6TEST01',
                'customer_id' => '2',
                'currency' => 'VND',
                'minor_unit' => 0,
                'tax_inclusive' => 0,
                'tax_evidence_json' => '{}',
                'promotion_evidence_json' => '[]',
                'subtotal_minor' => 25000,
                'discount_minor' => 0,
                'shipping_minor' => 0,
                'tax_minor' => 0,
                'grand_total_minor' => 25000,
                'state' => 'pending',
                'idempotency_key' => 'b6test-key-1',
                'created_at' => $createdAt,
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
        self::assertSame([], $warnings, 'Order creation must not trigger a mass-assignment warning');
        $returnedAt = $order['created_at'] ?? null;
        $returnedAtStr = $returnedAt instanceof \DateTimeInterface ? $returnedAt->format('Y-m-d H:i:s') : (string) $returnedAt;
        self::assertSame($createdAt, $returnedAtStr, 'The created order row must carry the supplied created_at');
        $row = Database::table('orders')->where('id', 'ord-b6test')->first();
        self::assertNotNull($row);
        self::assertSame($createdAt, (string) ($row['created_at'] ?? ''), 'The persisted order row must have created_at set');
    }
}
