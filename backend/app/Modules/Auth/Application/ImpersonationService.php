<?php

declare(strict_types=1);

namespace App\Modules\Auth\Application;

use App\Modules\Auth\Contracts\UserStore;
use App\Modules\Customer\Application\CustomerService;
use App\Role;
use App\Support\Arr;
use App\Support\Ids;
use Siro\Core\Audit;
use Siro\Core\Database;

/**
 * F3 staff impersonation ("Login as customer").
 *
 * Flow: staff (owner/admin) issues a one-time token for a shopper
 * (POST /api/admin/customers/{id}/impersonate) → the admin UI opens the
 * storefront with ?impersonate=<token> → the storefront exchanges it
 * (POST /api/account/impersonate/exchange) for a real shopper session.
 *
 * Safety: only the SHA-256 hash is stored; the token is single-use, expires
 * after 15 minutes, and can never mint a staff (admin/owner) session — a
 * shopper whose email also belongs to a staff account is refused. Every
 * issue and exchange is audit-logged with both the staff and customer ids.
 */
final class ImpersonationService
{
    public const TTL_SECONDS = 900;

    public function __construct(
        private readonly CustomerService $customers,
        private readonly UserStore $users,
        private readonly AuthService $auth,
    ) {}

    /**
     * @return array{token: string, expires_at: string, customer_id: string}
     */
    public function issue(string $customerId, int $staffUserId): array
    {
        $customer = $this->customers->find($customerId);
        if ($customer === null) throw new \RuntimeException('Customer not found');
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        Database::table('customer_impersonation_tokens')->insert([
            'id' => Ids::new(),
            'customer_id' => $customerId,
            'staff_user_id' => $staffUserId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => date('Y-m-d H:i:s', time() + self::TTL_SECONDS),
            'used_at' => null,
            'created_at' => $now,
        ]);
        Audit::log('customer.impersonation.issued', ['customer_id' => $customerId, 'staff_user_id' => $staffUserId]);
        return ['token' => $token, 'expires_at' => date('Y-m-d H:i:s', time() + self::TTL_SECONDS), 'customer_id' => $customerId];
    }

    /**
     * @return array<string, mixed> AuthTokens::toArray() + impersonated: true
     */
    public function exchange(string $token): array
    {
        $row = Database::table('customer_impersonation_tokens')->where('token_hash', hash('sha256', $token))->first();
        if (!is_array($row)) throw new \RuntimeException('Invalid impersonation token');
        if (Arr::nullableStr($row, 'used_at') !== null) throw new \RuntimeException('Impersonation token already used');
        if (strtotime(Arr::str($row, 'expires_at')) <= time()) throw new \RuntimeException('Impersonation token expired');
        Database::table('customer_impersonation_tokens')->where('id', Arr::str($row, 'id'))->update(['used_at' => date('Y-m-d H:i:s')]);

        $customerId = Arr::str($row, 'customer_id');
        $customer = $this->customers->find($customerId);
        if ($customer === null) throw new \RuntimeException('Customer not found');
        $user = $this->users->findByEmail(strtolower(trim(Arr::str($customer, 'email'))));
        if ($user === null) throw new \RuntimeException('Customer has no sign-in account');
        $role = strtolower(Arr::str($user, 'role'));
        if ($role === strtolower(Role::ADMIN) || $role === strtolower(Role::OWNER)) {
            throw new \RuntimeException('Cannot impersonate a staff account');
        }
        // The minted session is flagged impersonated in the signed JWT
        // itself, so the password-change endpoint (and refresh) can enforce
        // it server-side — the flag is not just a response field.
        $tokens = $this->auth->issueForUser(Arr::requiredInt($user, 'id'), true);
        Audit::log('customer.impersonation.exchanged', [
            'customer_id' => $customerId,
            'staff_user_id' => Arr::int($row, 'staff_user_id'),
            'user_id' => Arr::requiredInt($user, 'id'),
        ]);
        return array_merge($tokens->toArray(), ['impersonated' => true]);
    }
}
