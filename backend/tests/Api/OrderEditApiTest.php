<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Models\TaxRule;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Support\Ids;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/** D2 order edit: PUT /api/admin/orders/{id} (pending orders only). */
final class OrderEditApiTest extends TestCase
{
    public function testAnonymousAccessIsRejected(): void
    {
        $response = $this->dispatch('PUT', '/api/admin/orders/edit-anon', [], ['shipping_minor' => 1]);
        self::assertSame(401, $response['status']);
    }

    public function testAdminEditsPendingOrderAndTotalsAreRecomputed(): void
    {
        $headers = $this->headers('edit-admin@example.test', 'admin');
        $this->seedPendingOrder('edit-1', 'EDIT-1');
        $response = $this->dispatch('PUT', '/api/admin/orders/edit-1', $headers, [
            'lines' => [['id' => 'edit-1-line1', 'qty' => 3], ['id' => 'edit-1-line2', 'qty' => 0]],
            'shipping_minor' => 500,
            'admin_note' => 'VIP — hold for pickup',
            'reason' => 'customer called in',
        ]);
        self::assertSame(200, $response['status']);
        /** @var array<string, mixed> $data */
        $data = $response['json']['data'] ?? [];
        // 3 × 10000 = 30000 subtotal; tax (2000, kept — no tax evidence on
        // this legacy seed) + shipping 500 = 32500.
        self::assertSame(30000, $data['subtotal_minor'] ?? null);
        self::assertSame(2000, $data['tax_minor'] ?? null);
        self::assertSame(500, $data['shipping_minor'] ?? null);
        self::assertSame(32500, $data['grand_total_minor'] ?? null);
        self::assertSame('VIP — hold for pickup', $data['admin_note'] ?? null);
        $lines = (new OrderRepository())->lines('edit-1');
        self::assertCount(1, $lines);
        self::assertSame(3, $lines[0]['qty'] ?? null);
    }

    public function testAdminEditRecomputesTaxFromCheckoutEvidence(): void
    {
        $headers = $this->headers('edit-tax@example.test', 'admin');
        $this->seedTaxedPendingOrder('edit-tax', 'EDIT-TAX', false);
        $response = $this->dispatch('PUT', '/api/admin/orders/edit-tax', $headers, [
            'lines' => [['id' => 'edit-tax-line1', 'qty' => 3], ['id' => 'edit-tax-line2', 'qty' => 0]],
            'shipping_minor' => 500,
            'reason' => 'customer changed quantities',
        ]);
        self::assertSame(200, $response['status']);
        /** @var array<string, mixed> $data */
        $data = $response['json']['data'] ?? [];
        // 3 × 10000 = 30000 subtotal; VN 10% on the edited lines = 3000 tax;
        // 30000 + 3000 + 500 shipping = 33500.
        self::assertSame(30000, $data['subtotal_minor'] ?? null);
        self::assertSame(3000, $data['tax_minor'] ?? null);
        self::assertSame(33500, $data['grand_total_minor'] ?? null);
        // The stored evidence is refreshed to the recomputed lines.
        $stored = (new OrderRepository())->find('edit-tax');
        self::assertIsArray($stored);
        $evidence = json_decode((string) ($stored['tax_evidence_json'] ?? '[]'), true);
        self::assertIsArray($evidence);
        self::assertCount(1, $evidence);
        self::assertSame('edit-variant-1', $evidence[0]['variant_id'] ?? null);
        self::assertSame(3000, $evidence[0]['tax_minor'] ?? null);
    }

    public function testTaxInclusiveEditDoesNotDoubleCountTax(): void
    {
        $headers = $this->headers('edit-tax-incl@example.test', 'admin');
        $this->seedTaxedPendingOrder('edit-tax-incl', 'EDIT-TAX-INCL', true);
        $response = $this->dispatch('PUT', '/api/admin/orders/edit-tax-incl', $headers, [
            'lines' => [['id' => 'edit-tax-incl-line1', 'qty' => 3], ['id' => 'edit-tax-incl-line2', 'qty' => 0]],
            'shipping_minor' => 500,
        ]);
        self::assertSame(200, $response['status']);
        /** @var array<string, mixed> $data */
        $data = $response['json']['data'] ?? [];
        // Tax-inclusive: 30000 × 10% extracted = 2727 tax, already inside
        // the subtotal — grand is 30000 + 500 shipping = 30500, NOT +2727.
        self::assertSame(30000, $data['subtotal_minor'] ?? null);
        self::assertSame(2727, $data['tax_minor'] ?? null);
        self::assertSame(30500, $data['grand_total_minor'] ?? null);
    }

    public function testNonPendingOrderCannotBeEdited(): void
    {
        $headers = $this->headers('edit-state@example.test', 'admin');
        $orders = new OrderRepository();
        $orders->createOrder(['id' => 'edit-delivered', 'number' => 'EDIT-D', 'currency' => 'VND', 'subtotal_minor' => 100, 'grand_total_minor' => 100, 'state' => 'delivered', 'store_id' => 'default', 'channel_id' => 'default', 'idempotency_key' => 'edit-delivered']);
        $response = $this->dispatch('PUT', '/api/admin/orders/edit-delivered', $headers, ['shipping_minor' => 1]);
        self::assertSame(422, $response['status']);
    }

    public function testDiscountAboveSubtotalAndUnknownLineAreRejected(): void
    {
        $headers = $this->headers('edit-invalid@example.test', 'admin');
        $this->seedPendingOrder('edit-2', 'EDIT-2');
        $overDiscount = $this->dispatch('PUT', '/api/admin/orders/edit-2', $headers, ['discount_minor' => 999999]);
        self::assertSame(422, $overDiscount['status']);
        $unknownLine = $this->dispatch('PUT', '/api/admin/orders/edit-2', $headers, ['lines' => [['id' => 'no-such-line', 'qty' => 1]]]);
        self::assertSame(422, $unknownLine['status']);
    }

    public function testViewerCannotEditOrders(): void
    {
        $headers = $this->headers('edit-viewer@example.test', 'viewer');
        $response = $this->dispatch('PUT', '/api/admin/orders/edit-1', $headers, ['shipping_minor' => 1]);
        self::assertSame(403, $response['status']);
    }

    public function testEditIsRecordedOnTheOrderTimeline(): void
    {
        $headers = $this->headers('edit-timeline@example.test', 'admin');
        $this->seedPendingOrder('edit-3', 'EDIT-3');
        $edit = $this->dispatch('PUT', '/api/admin/orders/edit-3', $headers, ['shipping_minor' => 700, 'reason' => 'courier surcharge']);
        self::assertSame(200, $edit['status']);
        $timeline = $this->dispatch('GET', '/api/admin/orders/edit-3/timeline', $headers);
        self::assertSame(200, $timeline['status']);
        $events = $timeline['json']['data'] ?? [];
        self::assertIsArray($events);
        $types = array_column($events, 'event_type');
        self::assertContains('order.edited', $types);
    }

    /**
     * Pending order with a VN 10% standard tax rule and the checkout tax
     * evidence the real place-order path stores (destination + tax class
     * per line). Exclusive seed: subtotal 25000, tax 2500, shipping 1000,
     * grand 28500. Inclusive seed: tax 2273 embedded, grand 26000.
     */
    private function seedTaxedPendingOrder(string $id, string $number, bool $taxInclusive): void
    {
        TaxRule::create([
            'id' => 'rule-vn-10', 'code' => 'vn-standard', 'destination_country' => 'VN',
            'tax_class' => 'standard', 'rate_basis_points' => 1000, 'source' => 'tax-authority',
            'evidence' => 'published VAT schedule', 'priority' => 1, 'state' => 'active',
        ]);
        $evidence = function (string $variant, int $taxMinor): array {
            return [
                'variant_id' => $variant, 'tax_class' => 'standard', 'tax_minor' => $taxMinor, 'currency' => 'VND',
                'evidence' => [
                    'code' => 'vn-standard', 'rule_id' => 'rule-vn-10',
                    'destination' => ['country' => 'VN', 'region' => '', 'postal_code' => ''],
                    'tax_class' => 'standard', 'rate_basis_points' => 1000, 'rate' => 10,
                ],
            ];
        };
        $orders = new OrderRepository();
        $orders->createOrder([
            'id' => $id, 'number' => $number, 'currency' => 'VND',
            'subtotal_minor' => 25000, 'discount_minor' => 0, 'shipping_minor' => 1000,
            'tax_minor' => $taxInclusive ? 2273 : 2500,
            'grand_total_minor' => $taxInclusive ? 26000 : 28500,
            'tax_inclusive' => $taxInclusive ? 1 : 0,
            'tax_evidence_json' => json_encode([
                $evidence('edit-variant-1', $taxInclusive ? 1818 : 2000),
                $evidence('edit-variant-2', $taxInclusive ? 455 : 500),
            ], JSON_THROW_ON_ERROR),
            'state' => 'pending', 'store_id' => 'default', 'channel_id' => 'default', 'idempotency_key' => 'seed-' . $id,
        ]);
        $orders->addLine(['id' => $id . '-line1', 'order_id' => $id, 'variant_id' => 'edit-variant-1', 'name' => 'Line One', 'sku' => 'L1', 'qty' => 2, 'unit_price_minor' => 10000]);
        $orders->addLine(['id' => $id . '-line2', 'order_id' => $id, 'variant_id' => 'edit-variant-2', 'name' => 'Line Two', 'sku' => 'L2', 'qty' => 1, 'unit_price_minor' => 5000]);
    }

    private function seedPendingOrder(string $id, string $number): void
    {
        $orders = new OrderRepository();
        $orders->createOrder(['id' => $id, 'number' => $number, 'currency' => 'VND', 'subtotal_minor' => 25000, 'discount_minor' => 0, 'shipping_minor' => 1000, 'tax_minor' => 2000, 'grand_total_minor' => 28000, 'state' => 'pending', 'store_id' => 'default', 'channel_id' => 'default', 'idempotency_key' => 'seed-' . $id]);
        $orders->addLine(['id' => $id . '-line1', 'order_id' => $id, 'variant_id' => 'edit-variant-1', 'name' => 'Line One', 'sku' => 'L1', 'qty' => 2, 'unit_price_minor' => 10000]);
        $orders->addLine(['id' => $id . '-line2', 'order_id' => $id, 'variant_id' => 'edit-variant-2', 'name' => 'Line Two', 'sku' => 'L2', 'qty' => 1, 'unit_price_minor' => 5000]);
    }

    /** @return array<string, string> */
    private function headers(string $email, string $role): array
    {
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => $role, 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $token = $auth->login($email, 'secret123')->access;
        return [
            'Authorization' => 'Bearer ' . (string) $token,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'default',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     * @return array{status: int, json: array<string, mixed>}
     */
    private function dispatch(string $method, string $path, array $headers = [], array $body = []): array
    {
        $router = new Router();
        $app = new \stdClass();
        $app->router = $router;
        require dirname(__DIR__, 2) . '/routes/api.php';
        $parts = explode('?', $path, 2);
        parse_str($parts[1] ?? '', $query);
        try {
            $response = $router->dispatch(new Request($method, $parts[0], $query, $headers, $body, '127.0.0.1'));
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $json = json_decode((string) ob_get_clean(), true);
        return ['status' => $response->statusCode(), 'json' => is_array($json) ? $json : []];
    }
}
