<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Modules\Auth\Application\AuthService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\ProductRepository;
use App\Repositories\UserRepository;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/** C3 bulk product edit: POST /api/admin/products/bulk. */
final class BulkProductsApiTest extends TestCase
{
    public function testAnonymousAccessIsRejected(): void
    {
        $response = $this->dispatch('POST', '/api/admin/products/bulk', [], ['ids' => ['p1'], 'patch' => ['status' => 'active']]);
        self::assertSame(401, $response['status']);
    }

    public function testAdminBulkEditsStatusForManyProducts(): void
    {
        $headers = $this->headers('bulk-admin@example.test', 'admin');
        $products = new ProductRepository();
        $products->store(['id' => 'bulk-p1', 'name' => 'Bulk One', 'slug' => 'bulk-one', 'status' => 'draft', 'store_id' => 'default', 'channel_id' => 'default', 'locale' => 'en', 'currency' => 'VND']);
        $products->store(['id' => 'bulk-p2', 'name' => 'Bulk Two', 'slug' => 'bulk-two', 'status' => 'draft', 'store_id' => 'default', 'channel_id' => 'default', 'locale' => 'en', 'currency' => 'VND']);

        $response = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1', 'bulk-p2'], 'patch' => ['status' => 'active']]);
        self::assertSame(200, $response['status']);
        self::assertTrue($response['json']['success'] ?? false);
        /** @var array<string, mixed> $data */
        $data = $response['json']['data'] ?? [];
        self::assertSame(['bulk-p1', 'bulk-p2'], $data['succeeded'] ?? null);
        self::assertSame([], $data['failed'] ?? null);
        self::assertSame('active', $products->findBySlug('bulk-one')['status'] ?? null);
        self::assertSame('active', $products->findBySlug('bulk-two')['status'] ?? null);
    }

    public function testBulkPriceAndStockApplyToFirstVariant(): void
    {
        $headers = $this->headers('bulk-price@example.test', 'admin');
        $products = new ProductRepository();
        $products->store(['id' => 'bulk-p3', 'name' => 'Bulk Three', 'slug' => 'bulk-three', 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'default', 'locale' => 'en', 'currency' => 'VND']);
        $products->storeVariant(['id' => 'bulk-p3-v1', 'product_id' => 'bulk-p3', 'sku' => 'BULK-3', 'price_minor' => 10000, 'status' => 'active']);

        $response = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p3'], 'patch' => ['price_minor' => 25000, 'compare_price_minor' => 30000, 'stock' => 7]]);
        self::assertSame(200, $response['status']);
        /** @var array<string, mixed> $data */
        $data = $response['json']['data'] ?? [];
        self::assertSame(['bulk-p3'], $data['succeeded'] ?? null);
        self::assertSame([], $data['failed'] ?? null);
        $variants = $products->variants('bulk-p3');
        self::assertCount(1, $variants);
        self::assertSame(25000, $variants[0]['price_minor'] ?? null);
        self::assertSame(30000, $variants[0]['compare_price_minor'] ?? null);
        self::assertSame(7, $products->variantOnHand('bulk-p3-v1'));
    }

    public function testUnknownIdIsReportedPerItemWithoutAbortingTheBatch(): void
    {
        $headers = $this->headers('bulk-partial@example.test', 'admin');
        $products = new ProductRepository();
        $products->store(['id' => 'bulk-p4', 'name' => 'Bulk Four', 'slug' => 'bulk-four', 'status' => 'draft', 'store_id' => 'default', 'channel_id' => 'default', 'locale' => 'en', 'currency' => 'VND']);

        $response = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p4', 'bulk-missing'], 'patch' => ['status' => 'active']]);
        self::assertSame(200, $response['status']);
        /** @var array<string, mixed> $data */
        $data = $response['json']['data'] ?? [];
        self::assertSame(['bulk-p4'], $data['succeeded'] ?? null);
        self::assertCount(1, $data['failed'] ?? []);
        self::assertSame('bulk-missing', $data['failed'][0]['id'] ?? null);
    }

    public function testInvalidPatchIsRejected(): void
    {
        $headers = $this->headers('bulk-invalid@example.test', 'admin');
        $empty = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1'], 'patch' => []]);
        self::assertSame(422, $empty['status']);
        $unknown = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1'], 'patch' => ['nope' => 1]]);
        self::assertSame(422, $unknown['status']);
        $negative = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1'], 'patch' => ['price_minor' => -5]]);
        self::assertSame(422, $negative['status']);
        $compareBelowPrice = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1'], 'patch' => ['price_minor' => 5000, 'compare_price_minor' => 1000]]);
        self::assertSame(422, $compareBelowPrice['status']);
    }

    public function testIdempotencyKeyIsRequired(): void
    {
        $headers = $this->headers('bulk-key@example.test', 'admin');
        unset($headers['Idempotency-Key']);
        $response = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1'], 'patch' => ['status' => 'active']]);
        self::assertSame(422, $response['status']);
    }

    public function testViewerCannotBulkEdit(): void
    {
        $headers = $this->headers('bulk-viewer@example.test', 'viewer');
        $response = $this->dispatch('POST', '/api/admin/products/bulk', $headers, ['ids' => ['bulk-p1'], 'patch' => ['status' => 'active']]);
        self::assertSame(403, $response['status']);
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
            'Idempotency-Key' => 'bulk-test-' . $role,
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
