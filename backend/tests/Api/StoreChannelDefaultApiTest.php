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

/** P1 channel/store defaults: POST /api/admin/stores/{store}/default, POST /api/admin/channels/{id}/default. */
final class StoreChannelDefaultApiTest extends TestCase
{
    public function testFirstStoreBecomesDefaultWhenNoneExists(): void
    {
        $headers = $this->headers('default-first@example.test', 'admin');
        $before = $this->dispatch('GET', '/api/admin/stores', $headers, []);
        if (count($before['json']['data'] ?? []) !== 0) {
            self::markTestSkipped('a store already exists in this database, so the first-store rule cannot be observed here');
        }
        $created = $this->dispatch('POST', '/api/admin/stores', $headers, ['code' => 'first-store', 'name' => 'First Store']);
        self::assertSame(201, $created['status']);
        self::assertTrue($created['json']['data']['is_default'] ?? false);
    }

    public function testSetDefaultStoreClearsThePreviousDefault(): void
    {
        $headers = $this->headers('default-stores@example.test', 'admin');
        $a = $this->createStore($headers, 'p1-store-a');
        $b = $this->createStore($headers, 'p1-store-b');
        $set = $this->dispatch('POST', '/api/admin/stores/' . $b . '/default', $headers, []);
        self::assertSame(200, $set['status']);
        self::assertTrue($set['json']['data']['is_default'] ?? false);
        $stores = $this->dispatch('GET', '/api/admin/stores', $headers, []);
        self::assertSame(200, $stores['status']);
        $defaults = array_values(array_filter($stores['json']['data'] ?? [], fn ($row): bool => ($row['is_default'] ?? false) === true));
        self::assertCount(1, $defaults);
        self::assertSame($b, $defaults[0]['id'] ?? null);
        $aRow = array_values(array_filter($stores['json']['data'] ?? [], fn ($row): bool => ($row['id'] ?? null) === $a));
        self::assertFalse($aRow[0]['is_default'] ?? true);
    }

    public function testSetDefaultChannelIsPerStore(): void
    {
        $headers = $this->headers('default-channels@example.test', 'admin');
        $storeA = $this->createStore($headers, 'p1-store-c');
        $storeB = $this->createStore($headers, 'p1-store-d');
        $c1 = $this->createChannel($headers, $storeA, 'p1-ch-1');
        $c2 = $this->createChannel($headers, $storeA, 'p1-ch-2');
        $d1 = $this->createChannel($headers, $storeB, 'p1-ch-3');
        self::assertSame(200, $this->dispatch('POST', '/api/admin/channels/' . $c2 . '/default', $headers, [])['status']);
        self::assertSame(200, $this->dispatch('POST', '/api/admin/channels/' . $d1 . '/default', $headers, [])['status']);
        $channelsA = $this->dispatch('GET', '/api/admin/stores/' . $storeA . '/channels', $headers, []);
        $defaultsA = array_values(array_filter($channelsA['json']['data'] ?? [], fn ($row): bool => ($row['is_default'] ?? false) === true));
        self::assertCount(1, $defaultsA);
        self::assertSame($c2, $defaultsA[0]['id'] ?? null);
        $c1Row = array_values(array_filter($channelsA['json']['data'] ?? [], fn ($row): bool => ($row['id'] ?? null) === $c1));
        self::assertFalse($c1Row[0]['is_default'] ?? true);
        $channelsB = $this->dispatch('GET', '/api/admin/stores/' . $storeB . '/channels', $headers, []);
        $defaultsB = array_values(array_filter($channelsB['json']['data'] ?? [], fn ($row): bool => ($row['is_default'] ?? false) === true));
        self::assertCount(1, $defaultsB);
        self::assertSame($d1, $defaultsB[0]['id'] ?? null);
    }

    public function testUnknownStoreAndViewerAreRejected(): void
    {
        $headers = $this->headers('default-guards@example.test', 'admin');
        self::assertSame(404, $this->dispatch('POST', '/api/admin/stores/no-such-store/default', $headers, [])['status']);
        self::assertSame(404, $this->dispatch('POST', '/api/admin/channels/no-such-channel/default', $headers, [])['status']);
        $viewer = $this->headers('default-viewer@example.test', 'viewer');
        $store = $this->createStore($headers, 'p1-store-e');
        self::assertSame(403, $this->dispatch('POST', '/api/admin/stores/' . $store . '/default', $viewer, [])['status']);
    }

    private function createStore(array $headers, string $code): string
    {
        $created = $this->dispatch('POST', '/api/admin/stores', $headers, ['code' => $code, 'name' => $code]);
        self::assertSame(201, $created['status']);
        return (string) ($created['json']['data']['id'] ?? '');
    }

    private function createChannel(array $headers, string $storeId, string $code): string
    {
        $created = $this->dispatch('POST', '/api/admin/channels', $headers, ['store_id' => $storeId, 'code' => $code, 'name' => $code]);
        self::assertSame(201, $created['status']);
        return (string) ($created['json']['data']['id'] ?? '');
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
