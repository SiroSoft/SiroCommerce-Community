<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Modules\Auth\Application\AuthService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/** C1 per-list saved filters: GET/POST/DELETE /api/v2/admin/saved-filters. */
final class SavedFiltersApiTest extends TestCase
{
    public function testAnonymousAccessIsRejected(): void
    {
        $response = $this->dispatch('GET', '/api/v2/admin/saved-filters?resource=products', [], []);
        self::assertSame(401, $response['status']);
    }

    public function testResourceIsRequired(): void
    {
        $headers = $this->headers('filters-admin@example.test', 'admin');
        $response = $this->dispatch('GET', '/api/v2/admin/saved-filters', $headers, []);
        self::assertSame(422, $response['status']);
    }

    public function testSaveListAndDeleteRoundTrip(): void
    {
        $headers = $this->headers('filters-roundtrip@example.test', 'admin');
        $created = $this->dispatch('POST', '/api/v2/admin/saved-filters', $headers, [
            'name' => 'Draft products',
            'resource' => 'products',
            'filters' => ['status' => 'draft'],
            'columns' => ['name', 'status'],
        ]);
        self::assertSame(201, $created['status']);
        /** @var array<string, mixed> $filter */
        $filter = $created['json']['data'] ?? [];
        self::assertNotSame('', $filter['id'] ?? '');
        self::assertSame('Draft products', $filter['name'] ?? null);
        self::assertSame(['status' => 'draft'], $filter['filters'] ?? null);
        self::assertSame(['name', 'status'], $filter['columns'] ?? null);

        $list = $this->dispatch('GET', '/api/v2/admin/saved-filters?resource=products', $headers, []);
        self::assertSame(200, $list['status']);
        self::assertCount(1, $list['json']['data'] ?? []);

        $otherResource = $this->dispatch('GET', '/api/v2/admin/saved-filters?resource=orders', $headers, []);
        self::assertSame(200, $otherResource['status']);
        self::assertSame([], $otherResource['json']['data'] ?? null);

        $deleted = $this->dispatch('DELETE', '/api/v2/admin/saved-filters/' . (string) ($filter['id'] ?? ''), $headers, []);
        self::assertSame(200, $deleted['status']);
        $after = $this->dispatch('GET', '/api/v2/admin/saved-filters?resource=products', $headers, []);
        self::assertSame([], $after['json']['data'] ?? null);
    }

    public function testFiltersArePerUserAndPerScope(): void
    {
        $owner = $this->headers('filters-owner@example.test', 'admin');
        $other = $this->headers('filters-other@example.test', 'admin');
        $created = $this->dispatch('POST', '/api/v2/admin/saved-filters', $owner, [
            'name' => 'Mine', 'resource' => 'products', 'filters' => ['status' => 'active'],
        ]);
        self::assertSame(201, $created['status']);
        $id = (string) (($created['json']['data']['id'] ?? ''));

        $otherList = $this->dispatch('GET', '/api/v2/admin/saved-filters?resource=products', $other, []);
        self::assertSame([], $otherList['json']['data'] ?? null);
        $otherDelete = $this->dispatch('DELETE', '/api/v2/admin/saved-filters/' . $id, $other, []);
        self::assertSame(404, $otherDelete['status']);

        $otherScope = $owner;
        $otherScope['X-Store-Id'] = 'store-b';
        $scopedList = $this->dispatch('GET', '/api/v2/admin/saved-filters?resource=products', $otherScope, []);
        self::assertSame([], $scopedList['json']['data'] ?? null);
    }

    public function testInvalidPayloadIsRejected(): void
    {
        $headers = $this->headers('filters-invalid@example.test', 'admin');
        $missingFilters = $this->dispatch('POST', '/api/v2/admin/saved-filters', $headers, ['name' => 'X', 'resource' => 'products']);
        self::assertSame(422, $missingFilters['status']);
        $missingName = $this->dispatch('POST', '/api/v2/admin/saved-filters', $headers, ['resource' => 'products', 'filters' => []]);
        self::assertSame(422, $missingName['status']);
    }

    public function testViewerCannotSaveFilters(): void
    {
        $headers = $this->headers('filters-viewer@example.test', 'viewer');
        $response = $this->dispatch('POST', '/api/v2/admin/saved-filters', $headers, ['name' => 'X', 'resource' => 'products', 'filters' => []]);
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
