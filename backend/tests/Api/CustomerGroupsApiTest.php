<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Modules\Auth\Application\AuthService;
use App\Modules\Customer\Application\CustomerService;
use App\Modules\Platform\Infrastructure\CustomerStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/** F1 customer groups + customers list: /api/admin/customer-groups, /api/admin/customers. */
final class CustomerGroupsApiTest extends TestCase
{
    public function testGroupCrudAndArchive(): void
    {
        $headers = $this->headers('groups-admin@example.test', 'admin');
        $created = $this->dispatch('POST', '/api/admin/customer-groups', $headers, ['code' => 'vip', 'name' => 'VIP']);
        self::assertSame(201, $created['status']);
        $id = (string) ($created['json']['data']['id'] ?? '');
        self::assertNotSame('', $id);
        self::assertSame('active', $created['json']['data']['state'] ?? null);

        $duplicate = $this->dispatch('POST', '/api/admin/customer-groups', $headers, ['code' => 'vip', 'name' => 'VIP again']);
        self::assertSame(422, $duplicate['status']);

        $renamed = $this->dispatch('PUT', '/api/admin/customer-groups/' . $id, $headers, ['name' => 'Very Important']);
        self::assertSame(200, $renamed['status']);
        self::assertSame('Very Important', $renamed['json']['data']['name'] ?? null);

        $archived = $this->dispatch('POST', '/api/admin/customer-groups/' . $id . '/archive', $headers, []);
        self::assertSame(200, $archived['status']);
        self::assertSame('archived', $archived['json']['data']['state'] ?? null);

        $list = $this->dispatch('GET', '/api/admin/customer-groups', $headers, []);
        self::assertSame(200, $list['status']);
        $active = $this->dispatch('GET', '/api/admin/customer-groups?state=active', $headers, []);
        self::assertSame([], $active['json']['data'] ?? null);
    }

    public function testCustomerListAssignAndUnassignGroup(): void
    {
        $headers = $this->headers('groups-customers@example.test', 'admin');
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customers = new CustomerService(new CustomerStoreAdapter());
        $a = $customers->register('group-a@example.test', 'Group A', $scope);
        $b = $customers->register('group-b@example.test', 'Group B', $scope);
        $group = $this->dispatch('POST', '/api/admin/customer-groups', $headers, ['code' => 'wholesale', 'name' => 'Wholesale']);
        self::assertSame(201, $group['status']);
        $groupId = (string) ($group['json']['data']['id'] ?? '');

        $list = $this->dispatch('GET', '/api/admin/customers', $headers, []);
        self::assertSame(200, $list['status']);
        self::assertSame(2, $list['json']['meta']['total'] ?? null);

        $assigned = $this->dispatch('POST', '/api/admin/customers/' . (string) $a['id'] . '/group', $headers, ['group_id' => $groupId]);
        self::assertSame(200, $assigned['status']);
        self::assertSame($groupId, $assigned['json']['data']['group_id'] ?? null);
        self::assertSame('Wholesale', $assigned['json']['data']['group']['name'] ?? null);

        $filtered = $this->dispatch('GET', '/api/admin/customers?group_id=' . $groupId, $headers, []);
        self::assertSame(1, $filtered['json']['meta']['total'] ?? null);

        $searched = $this->dispatch('GET', '/api/admin/customers?q=group-b', $headers, []);
        self::assertSame(1, $searched['json']['meta']['total'] ?? null);

        $show = $this->dispatch('GET', '/api/admin/customers/' . (string) $a['id'], $headers, []);
        self::assertSame(200, $show['status']);
        self::assertSame('Wholesale', $show['json']['data']['group']['name'] ?? null);

        $removed = $this->dispatch('POST', '/api/admin/customers/' . (string) $a['id'] . '/group', $headers, ['group_id' => null]);
        self::assertSame(200, $removed['status']);
        self::assertArrayHasKey('group_id', $removed['json']['data'] ?? []);
        self::assertNull($removed['json']['data']['group_id']);
        self::assertArrayHasKey('group', $removed['json']['data'] ?? []);
        self::assertNull($removed['json']['data']['group']);

        // __none__ lists only ungrouped customers (both, after the unassign).
        $ungrouped = $this->dispatch('GET', '/api/admin/customers?group_id=__none__', $headers, []);
        self::assertSame(2, $ungrouped['json']['meta']['total'] ?? null);
    }

    /**
     * Registered column: created_at must serialize as a 'Y-m-d H:i:s' string
     * on BOTH list and detail. A model `datetime` cast makes toArray() carry
     * a DateTime object, which json_encode turns into {"date": ...} — the
     * admin page then renders "[object Ob". This test fails on that shape.
     */
    public function testCustomerCreatedAtSerializesAsString(): void
    {
        $headers = $this->headers('groups-dates@example.test', 'admin');
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customer = (new CustomerService(new CustomerStoreAdapter()))->register('group-dates@example.test', 'Dates', $scope);

        $list = $this->dispatch('GET', '/api/admin/customers', $headers, []);
        self::assertSame(200, $list['status']);
        $row = $list['json']['data'][0] ?? [];
        self::assertIsString($row['created_at'] ?? null);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ($row['created_at'] ?? ''));

        $show = $this->dispatch('GET', '/api/admin/customers/' . (string) $customer['id'], $headers, []);
        self::assertSame(200, $show['status']);
        self::assertIsString($show['json']['data']['created_at'] ?? null);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ($show['json']['data']['created_at'] ?? ''));
    }

    public function testAssignUnknownOrArchivedGroupIsRejected(): void
    {
        $headers = $this->headers('groups-guards@example.test', 'admin');
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customer = (new CustomerService(new CustomerStoreAdapter()))->register('group-guard@example.test', 'Guard', $scope);
        $unknown = $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/group', $headers, ['group_id' => 'no-such-group']);
        self::assertSame(422, $unknown['status']);

        $group = $this->dispatch('POST', '/api/admin/customer-groups', $headers, ['code' => 'retired', 'name' => 'Retired']);
        $groupId = (string) ($group['json']['data']['id'] ?? '');
        self::assertSame(200, $this->dispatch('POST', '/api/admin/customer-groups/' . $groupId . '/archive', $headers, [])['status']);
        $archived = $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/group', $headers, ['group_id' => $groupId]);
        self::assertSame(422, $archived['status']);

        $missing = $this->dispatch('POST', '/api/admin/customers/no-such-customer/group', $headers, ['group_id' => $groupId]);
        self::assertSame(404, $missing['status']);

        $viewer = $this->headers('groups-viewer@example.test', 'viewer');
        self::assertSame(403, $this->dispatch('POST', '/api/admin/customer-groups', $viewer, ['code' => 'x', 'name' => 'X'])['status']);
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
