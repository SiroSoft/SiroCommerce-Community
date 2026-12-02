<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Modules\Auth\Application\AuthService;
use App\Modules\Customer\Application\CustomerService;
use App\Modules\Platform\Infrastructure\CustomerStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/** F3 impersonation: issue a one-time token, exchange it for a shopper session. */
final class ImpersonationApiTest extends TestCase
{
    public function testIssueAndExchangeRoundTrip(): void
    {
        $admin = $this->headers('imp-admin@example.test', 'admin');
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customer = (new CustomerService(new CustomerStoreAdapter()))->register('imp-shopper@example.test', 'Shopper', $scope);
        $this->registerUser('imp-shopper@example.test', 'customer');

        $issued = $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/impersonate', $admin, []);
        self::assertSame(200, $issued['status']);
        $token = (string) ($issued['json']['data']['token'] ?? '');
        self::assertNotSame('', $token);
        self::assertSame((string) $customer['id'], (string) ($issued['json']['data']['customer_id'] ?? ''));

        // Only the hash is stored — the raw token must not appear in the DB.
        $row = Database::table('customer_impersonation_tokens')->where('customer_id', (string) $customer['id'])->first();
        self::assertIsArray($row);
        self::assertSame(hash('sha256', $token), (string) ($row['token_hash'] ?? ''));
        self::assertNotSame($token, (string) ($row['token_hash'] ?? ''));

        $exchanged = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => $token]);
        self::assertSame(200, $exchanged['status']);
        self::assertTrue((bool) ($exchanged['json']['data']['impersonated'] ?? false));
        self::assertSame('imp-shopper@example.test', (string) ($exchanged['json']['data']['user']['email'] ?? ''));
        self::assertNotSame('', (string) ($exchanged['json']['data']['token'] ?? ''));
        self::assertNotSame('', (string) ($exchanged['json']['data']['refresh_token'] ?? ''));

        // Single-use: the same token is refused the second time.
        $replay = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => $token]);
        self::assertSame(422, $replay['status']);
    }

    public function testUnknownExpiredAndStaffTokensAreRefused(): void
    {
        $admin = $this->headers('imp-guards@example.test', 'admin');
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customers = new CustomerService(new CustomerStoreAdapter());

        $unknown = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => 'no-such-token']);
        self::assertSame(422, $unknown['status']);

        // Expired token: issue, then move expires_at into the past.
        $customer = $customers->register('imp-expired@example.test', 'Expired', $scope);
        $this->registerUser('imp-expired@example.test', 'customer');
        $issued = $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/impersonate', $admin, []);
        $token = (string) ($issued['json']['data']['token'] ?? '');
        Database::table('customer_impersonation_tokens')->where('token_hash', hash('sha256', $token))->update(['expires_at' => '2000-01-01 00:00:00']);
        $expired = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => $token]);
        self::assertSame(422, $expired['status']);

        // Staff account: the shopper row shares an admin's email — refused.
        $staffCustomer = $customers->register('imp-guards@example.test', 'Staff Twin', $scope);
        $staffIssued = $this->dispatch('POST', '/api/admin/customers/' . (string) $staffCustomer['id'] . '/impersonate', $admin, []);
        self::assertSame(200, $staffIssued['status']);
        $staffToken = (string) ($staffIssued['json']['data']['token'] ?? '');
        $staffExchange = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => $staffToken]);
        self::assertSame(422, $staffExchange['status']);

        // Shopper without a sign-in account — refused.
        $noAccount = $customers->register('imp-noaccount@example.test', 'No Account', $scope);
        $noAccountIssued = $this->dispatch('POST', '/api/admin/customers/' . (string) $noAccount['id'] . '/impersonate', $admin, []);
        $noAccountExchange = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => (string) ($noAccountIssued['json']['data']['token'] ?? '')]);
        self::assertSame(422, $noAccountExchange['status']);
    }

    public function testImpersonatedSessionCannotChangePassword(): void
    {
        $admin = $this->headers('imp-pw-admin@example.test', 'admin');
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customer = (new CustomerService(new CustomerStoreAdapter()))->register('imp-pw-shopper@example.test', 'Shopper', $scope);
        $this->registerUser('imp-pw-shopper@example.test', 'customer');

        $issued = $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/impersonate', $admin, []);
        self::assertSame(200, $issued['status']);
        $exchanged = $this->dispatch('POST', '/api/account/impersonate/exchange', [], ['token' => (string) ($issued['json']['data']['token'] ?? '')]);
        self::assertSame(200, $exchanged['status']);
        $access = (string) ($exchanged['json']['data']['token'] ?? '');
        $refreshToken = (string) ($exchanged['json']['data']['refresh_token'] ?? '');
        self::assertNotSame('', $access);
        self::assertNotSame('', $refreshToken);

        // Token-level attempt: the exchanged access token is rejected.
        $impersonatedHeaders = ['Authorization' => 'Bearer ' . $access];
        $blocked = $this->dispatch('PUT', '/api/profile/password', $impersonatedHeaders, ['current_password' => 'secret123', 'new_password' => 'hacked-password-1']);
        self::assertSame(403, $blocked['status']);

        // The password is unchanged: the old password still signs in.
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        self::assertNotNull($auth->login('imp-pw-shopper@example.test', 'secret123'));

        // Refresh must not launder the session: the refreshed access token
        // is still impersonated and still blocked.
        $refreshed = $this->dispatch('POST', '/api/auth/refresh', [], ['refresh_token' => $refreshToken]);
        self::assertSame(200, $refreshed['status']);
        $freshAccess = (string) ($refreshed['json']['data']['token'] ?? '');
        self::assertNotSame('', $freshAccess);
        $stillBlocked = $this->dispatch('PUT', '/api/profile/password', ['Authorization' => 'Bearer ' . $freshAccess], ['current_password' => 'secret123', 'new_password' => 'hacked-password-1']);
        self::assertSame(403, $stillBlocked['status']);
    }

    public function testNormalSessionCanStillChangePassword(): void
    {
        $this->registerUser('imp-pw-normal@example.test', 'customer');
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $token = $auth->login('imp-pw-normal@example.test', 'secret123')->access;
        $changed = $this->dispatch('PUT', '/api/profile/password', ['Authorization' => 'Bearer ' . (string) $token], ['current_password' => 'secret123', 'new_password' => 'new-password-1']);
        self::assertSame(200, $changed['status']);
        self::assertNotNull($auth->login('imp-pw-normal@example.test', 'new-password-1'));
    }

    public function testIssueRequiresOwnerOrAdmin(): void
    {
        $scope = new CommerceScope('default', 'default', 'en', 'VND');
        $customer = (new CustomerService(new CustomerStoreAdapter()))->register('imp-authz@example.test', 'Authz', $scope);

        $anonymous = $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/impersonate', [], []);
        self::assertSame(401, $anonymous['status']);

        $viewer = $this->headers('imp-viewer@example.test', 'viewer');
        self::assertSame(403, $this->dispatch('POST', '/api/admin/customers/' . (string) $customer['id'] . '/impersonate', $viewer, [])['status']);

        $admin = $this->headers('imp-404@example.test', 'admin');
        self::assertSame(404, $this->dispatch('POST', '/api/admin/customers/no-such-customer/impersonate', $admin, [])['status']);
    }

    private function registerUser(string $email, string $role): void
    {
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => $role, 'email' => $email, 'password' => 'secret123', 'role' => $role]);
    }

    /** @return array<string, string> */
    private function headers(string $email, string $role): array
    {
        $this->registerUser($email, $role);
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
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
