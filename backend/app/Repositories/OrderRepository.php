<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderTransitionRecord;
use App\Models\GuestOrderAccess;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\OrderTimelineEvent;
use App\Repositories\Concerns\CreatesModels;
use App\Support\Ids;
use App\Support\CommerceScope;
use App\Support\PaginationBounds;
use App\Support\Arr;
use Siro\Core\Database;
use Siro\Core\Env;

final class OrderRepository
{
    use CreatesModels;

    /** @var array<string, string> Tokens issued during this process, never persisted. */
    private array $issuedGuestTokens = [];

    /** @return array<string, mixed>|null */
    public function findByIdempotency(string $key): ?array
    {
        $row = Order::query()->where('idempotency_key', $key)->first();
        if ($row === null) {
            return null;
        }
        /** @var array<string, mixed> $out */
        $out = $row->toArray();
        unset($out['guest_access_token']);
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $row = Order::find($id);
        if ($row === null) {
            return null;
        }
        /** @var array<string, mixed> $out */
        $out = $row->toArray();
        unset($out['guest_access_token']);
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function findInScope(string $id, CommerceScope $scope): ?array
    {
        $query = Order::query()->where('id', $id);
        $this->applyScope($query, $scope);
        $row = $query->first();
        if ($row === null) return null;
        $out = $row->toArray(); unset($out['guest_access_token']); return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createOrder(array $data): array
    {
        $token = isset($data['guest_access_token']) && is_string($data['guest_access_token']) ? $data['guest_access_token'] : null;
        unset($data['guest_access_token']);
        $order = self::createRow(Order::class, $data);
        if ($token !== null && $token !== '') {
            $orderId = is_string($order['id'] ?? null) ? $order['id'] : throw new \RuntimeException('Order ID missing after create');
            $this->issuedGuestTokens[$orderId] = $token;
            self::createRow(GuestOrderAccess::class, [
                'id' => Ids::new(),
                'order_id' => $orderId,
                'token_hash' => hash('sha256', $token),
                'expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400),
                'revoked_at' => null,
            ]);
            $order['guest_access_token'] = $token;
        }
        return $order;
    }

    public function issuedGuestToken(string $orderId): ?string { return $this->issuedGuestTokens[$orderId] ?? null; }

    public function guestTokenIsValid(string $orderId, string $token, ?CommerceScope $scope = null): bool
    {
        if ($token === '') return false;
        if ($scope !== null && $this->findInScope($orderId, $scope) === null) return false;
        // M1: an order may hold several live access rows (one per mint —
        // place + each recovery / post-order mail). A token is valid when
        // ANY live row matches; the old single-row read broke as soon as
        // a second token was minted for the order.
        foreach (GuestOrderAccess::query()->where('order_id', $orderId)->get() as $access) {
            $row = $access->toArray();
            $hash = is_string($row['token_hash'] ?? null) ? $row['token_hash'] : '';
            $expiresAt = is_string($row['expires_at'] ?? null) ? $row['expires_at'] : null;
            if ($hash !== '' && hash_equals($hash, hash('sha256', $token))
                && ($row['revoked_at'] ?? null) === null
                && ($expiresAt === null || strtotime($expiresAt) > time())) {
                return true;
            }
        }
        return false;
    }

    public function revokeGuestToken(string $orderId): void
    {
        // M1: revoke EVERY row for the order, not just the first —
        // minting appends rows now, so a single-row revoke would leave
        // other mailed tokens working.
        GuestOrderAccess::query()->where('order_id', $orderId)->update(['revoked_at' => date('Y-m-d H:i:s')]);
    }

    /** @return array{order_id: string, token: string, expires_at: string}|null */
    public function recoverGuestAccess(string $number, string $email, ?CommerceScope $scope = null): ?array
    {
        /** @var array{order_id: string, token: string, expires_at: string}|null $result */
        $result = Database::transaction(function () use ($number, $email, $scope): ?array {
            $query = Order::query()->where('number', strtoupper(trim($number)))->where('guest_email', strtolower(trim($email)))->whereNull('customer_id');
            if ($scope !== null) $this->applyScope($query, $scope);
            // Lock the order row for the transaction so concurrent
            // recoveries for the same order serialize instead of
            // interleaving their prune-and-mint sequences. This restores
            // the row lock the M1 append rework dropped (it used to lock
            // the single access row before rotating it). No-op on
            // SQLite, FOR UPDATE on MySQL.
            $order = $query->lockForUpdate()->first();
            $orderId = Arr::str(Arr::row($order), 'id');
            if ($orderId === '') return null;
            $token = bin2hex(random_bytes(32));
            // M1: minting APPENDS a row instead of rotating the order's
            // single row — previously issued tokens (place response,
            // older mails) keep working until they expire. The minted
            // token lives 7 days, matching createOrder (recovery used
            // to mint 24h tokens, so a mailed link died a day after the
            // mail even when nothing else rotated it). Expired rows are
            // pruned on mint so the table does not grow without bound.
            $now = date('Y-m-d H:i:s');
            Database::table('guest_order_access')->where('order_id', $orderId)->where('expires_at', '<', $now)->delete();
            $expires = date('Y-m-d H:i:s', time() + 7 * 86400);
            self::createRow(GuestOrderAccess::class, ['id' => Ids::new(), 'order_id' => $orderId, 'token_hash' => hash('sha256', $token), 'expires_at' => $expires, 'revoked_at' => null]);
            return ['order_id' => $orderId, 'token' => $token, 'expires_at' => date('c', time() + 7 * 86400)];
        });
        return $result;
    }

    /** @return array{token: string, expires_at: string}|null */
    public function mintGuestAccessToken(string $orderId, string $sourceKey): ?array
    {
        $sourceKey = trim($sourceKey);
        $secret = trim((string) Env::get('JWT_SECRET', ''));
        if ($sourceKey === '' || $secret === '') return null;

        $result = Database::transaction(function () use ($orderId, $sourceKey, $secret): ?array {
            $order = Order::query()->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null) return null;
            $orderRow = Arr::row($order);
            if (($orderRow['customer_id'] ?? null) !== null) return null;

            // Stripe success callbacks can be retried. Derive a high-entropy
            // order token with the server secret and session id, then persist
            // only its hash. Replays return the same token without appending
            // another access row.
            $token = hash_hmac('sha256', 'guest-order-stripe-v1|' . $orderId . '|' . $sourceKey, $secret);
            $tokenHash = hash('sha256', $token);
            $existing = GuestOrderAccess::query()->where('order_id', $orderId)->where('token_hash', $tokenHash)->first();
            $expires = date('Y-m-d H:i:s', time() + 7 * 86400);
            if ($existing !== null) {
                $row = Arr::row($existing);
                if (($row['revoked_at'] ?? null) !== null) return null;
                $existingExpiry = is_string($row['expires_at'] ?? null) ? $row['expires_at'] : '';
                if ($existingExpiry === '' || strtotime($existingExpiry) <= time()) {
                    Database::table('guest_order_access')->where('id', Arr::str($row, 'id'))->update(['expires_at' => $expires]);
                } else {
                    $expires = $existingExpiry;
                }
            } else {
                self::createRow(GuestOrderAccess::class, [
                    'id' => Ids::new(),
                    'order_id' => $orderId,
                    'token_hash' => $tokenHash,
                    'expires_at' => $expires,
                    'revoked_at' => null,
                ]);
            }

            return ['token' => $token, 'expires_at' => date('c', strtotime($expires) ?: time())];
        });
        if (!is_array($result) || !is_string($result['token'] ?? null) || !is_string($result['expires_at'] ?? null)) return null;

        return ['token' => $result['token'], 'expires_at' => $result['expires_at']];
    }

    /** @return array<string, mixed>|null */
    public function findTransitionByIdempotency(string $orderId, string $key): ?array
    {
        $row = OrderTransitionRecord::query()->where('order_id', $orderId)->where('idempotency_key', $key)->first();
        return $row === null ? null : Arr::row($row);
    }

    /** @param array<string, mixed> $data */
    public function logTransitionRecord(array $data): void { self::createRow(OrderTransitionRecord::class, $data); }

    /** @param array<string, mixed> $data */
    public function addLine(array $data): void
    {
        self::createRow(OrderLine::class, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createPayment(array $data): array
    {
        return self::createRow(Payment::class, $data);
    }

    public function setPaymentState(string $id, string $state, ?string $providerRef = null): void
    {
        $row = Payment::find($id);
        if ($row !== null) {
            $row->setAttribute('state', $state);
            if ($providerRef !== null) $row->setAttribute('provider_ref', $providerRef);
            $row->save();
        }
    }

    public function markPaymentsCaptured(string $orderId): void
    {
        foreach (Payment::query()->where('order_id', $orderId)->get() as $payment) {
            $data = $payment->toArray();
            $state = is_string($data['state'] ?? null) ? $data['state'] : '';
            if (!in_array($state, ['pending', 'authorized'], true)) continue;
            $payment->setAttribute('state', 'captured');
            $payment->setAttribute('captured_amount_minor', is_numeric($data['amount_minor'] ?? null) ? (int) $data['amount_minor'] : 0);
            $payment->save();
        }
    }

    public function setState(string $id, string $state): void
    {
        $row = Order::find($id);
        if ($row !== null) {
            $row->setAttribute('state', $state);
            $row->save();
        }
    }

    /** @param array<string, mixed> $data */
    public function updateOrderRow(string $id, array $data): void
    {
        $row = Order::find($id);
        if ($row !== null) {
            $row->fill($data);
            $row->save();
        }
    }

    public function updateLineQty(string $lineId, int $qty): void
    {
        $line = OrderLine::find($lineId);
        if ($line !== null) {
            $line->setAttribute('qty', $qty);
            $line->save();
        }
    }

    public function deleteLine(string $lineId): void
    {
        $line = OrderLine::find($lineId);
        if ($line !== null) $line->delete();
    }

    public function logTransition(string $orderId, string $from, string $to, string $actor, string $reason = ''): void
    {
        self::createRow(OrderTransitionRecord::class, [
            'id' => bin2hex(random_bytes(13)),
            'order_id' => $orderId,
            'from_state' => $from,
            'to_state' => $to,
            'actor' => $actor,
            'reason' => $reason,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function transitions(string $orderId): array
    {
        $rows = OrderTransitionRecord::query()->where('order_id', $orderId)->get();
        return array_map(static function ($m): array {
            /** @var array<string, mixed> $out */
            $out = $m->toArray();
            return $out;
        }, $rows);
    }

    /** @param array<string, mixed> $data */
    public function addTimelineEvent(array $data): void { self::createRow(OrderTimelineEvent::class, $data); }

    /** @return array<int, array<string, mixed>> */
    public function timeline(string $orderId, ?CommerceScope $scope = null): array
    {
        $query = OrderTimelineEvent::query()->where('order_id', $orderId)->orderBy('created_at', 'asc')->orderBy('id', 'asc');
        if ($scope !== null) $query->where('store_id', $scope->storeId)->where('channel_id', $scope->channelId);
        $events = array_map(static fn ($row): array => $row->toArray(), $query->get());
        // State transitions live in order_transitions, not the timeline table;
        // without merging them a fresh order's audit timeline reads empty.
        foreach (OrderTransitionRecord::query()->where('order_id', $orderId)->orderBy('created_at', 'asc')->orderBy('id', 'asc')->get() as $transition) {
            /** @var array<string, mixed> $row */
            $row = $transition->toArray();
            $events[] = [
                'id' => $row['id'] ?? null,
                'order_id' => $orderId,
                'event_type' => 'order.' . \App\Support\Arr::str($row, 'to_state', 'transitioned'),
                'state' => $row['to_state'] ?? null,
                'actor' => $row['actor'] ?? null,
                'payload_json' => json_encode(['from' => $row['from_state'] ?? null, 'to' => $row['to_state'] ?? null, 'reason' => $row['reason'] ?? null], JSON_THROW_ON_ERROR),
                'created_at' => $row['created_at'] ?? null,
            ];
        }
        usort($events, static fn (array $a, array $b): int => strcmp(self::timelineStamp($a), self::timelineStamp($b)));
        return $events;
    }

    /** @param array<string, mixed> $event */
    private static function timelineStamp(array $event): string
    {
        $value = $event['created_at'] ?? '';
        if ($value instanceof \DateTimeInterface) return $value->format('Y-m-d H:i:s');
        if (is_array($value)) return \App\Support\Arr::str(\App\Support\Arr::row($value), 'date');
        return is_string($value) ? $value : (is_numeric($value) ? (string) $value : '');
    }

    /** @param array<string, string> $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function paginateLatest(int $page, int $perPage, ?CommerceScope $scope = null, array $filters = [], bool $withCustomerIdentity = false): array
    {
        $page = PaginationBounds::page($page);
        $perPage = PaginationBounds::perPage($perPage);
        $query = Order::query(); if ($scope !== null) $this->applyScope($query, $scope);
        $status = is_string($filters['status'] ?? null) ? trim($filters['status']) : '';
        $customerId = is_string($filters['customer_id'] ?? null) ? trim($filters['customer_id']) : '';
        $from = is_string($filters['from'] ?? null) ? trim($filters['from']) : '';
        $to = is_string($filters['to'] ?? null) ? trim($filters['to']) : '';
        $search = is_string($filters['q'] ?? null) ? trim($filters['q']) : '';
        if ($status !== '') $query->where('state', $status);
        if ($customerId !== '') $query->where('customer_id', $customerId);
        if ($from !== '') $query->whereDate('created_at', '>=', $from);
        if ($to !== '') $query->whereDate('created_at', '<=', $to);
        if ($search !== '') $query->whereRaw('(number LIKE :order_search OR guest_email LIKE :order_search_email)', ['order_search' => '%' . $search . '%', 'order_search_email' => '%' . $search . '%']);
        $result = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')->paginate($perPage, $page);
        $data = [];
        foreach ($result['data'] as $m) {
            /** @var array<string, mixed> $row */
            $row = $m->toArray();
            unset($row['guest_access_token']);
            $customerId = $row['customer_id'] ?? null;
            $identity = is_string($customerId) ? $customerId : (is_numeric($customerId) ? (string) $customerId : \App\Support\Arr::str($row, 'guest_email'));
            $row['customer_ref'] = $identity === '' ? null : substr(hash('sha256', $identity), 0, 12);
            if (!$withCustomerIdentity) {
                unset($row['guest_email'], $row['customer_email'], $row['user_name']);
            }
            $data[] = $row;
        }
        if ($withCustomerIdentity && $data !== []) {
            // Staff console surface: resolve member name/email in one query so
            // the orders list never reads "Unknown customer" for member orders.
            $ids = [];
            foreach ($data as $row) {
                $cid = $row['customer_id'] ?? null;
                if (is_numeric($cid)) $ids[(int) $cid] = true;
            }
            $users = [];
            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $statement = Database::connection()->prepare("SELECT id, name, email FROM users WHERE id IN ({$placeholders})");
                $statement->execute(array_keys($ids));
                foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $user) {
                    $userRow = \App\Support\Arr::row($user);
                    $users[\App\Support\Arr::int($userRow, 'id')] = $userRow;
                }
            }
            foreach ($data as $i => $row) {
                $cid = $row['customer_id'] ?? null;
                $user = is_numeric($cid) ? ($users[(int) $cid] ?? null) : null;
                $data[$i]['user_name'] = is_array($user) ? \App\Support\Arr::str($user, 'name') : '';
                $data[$i]['customer_email'] = is_array($user) ? \App\Support\Arr::str($user, 'email') : \App\Support\Arr::str($row, 'guest_email');
            }
        }
        /** @var array<string, mixed> $meta */
        $meta = $result['meta'];
        return [
            'data' => $data,
            'meta' => [
                'page' => \App\Support\Arr::int($meta, 'page', $page),
                'per_page' => \App\Support\Arr::int($meta, 'per_page', $perPage),
                'total' => \App\Support\Arr::int($meta, 'total'),
                'last_page' => \App\Support\Arr::int($meta, 'last_page', 1),
            ],
        ];
    }

    public function existsForCustomerInScope(string $customerId, CommerceScope $scope): bool
    {
        $query = Order::query()->where('customer_id', $customerId);
        $this->applyScope($query, $scope);

        return $query->first() !== null;
    }

    /** @param list<string> $aliasIds
     * @return array{data: array<int, array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}} */
    public function paginateForCustomer(string $customerId, int $page, int $perPage, ?CommerceScope $scope = null, array $aliasIds = []): array
    {
        $page = PaginationBounds::page($page);
        $perPage = PaginationBounds::perPage($perPage);
        $ids = array_values(array_unique(array_merge([$customerId], $aliasIds)));
        $query = Order::query()->whereIn('customer_id', $ids); if ($scope !== null) $this->applyScope($query, $scope);
        $result = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')->paginate($perPage, $page);
        $data = [];
        foreach ($result['data'] as $model) {
            /** @var array<string, mixed> $row */
            $row = $model->toArray();
            unset($row['guest_access_token']);
            $data[] = $row;
        }
        /** @var array<string, mixed> $meta */
        $meta = $result['meta'];
        return ['data' => $data, 'meta' => [
            'page' => \App\Support\Arr::int($meta, 'page', $page),
            'per_page' => \App\Support\Arr::int($meta, 'per_page', $perPage),
            'total' => \App\Support\Arr::int($meta, 'total'),
            'last_page' => \App\Support\Arr::int($meta, 'last_page', 1),
        ]];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createRefund(array $data): array
    {
        $data['id'] = \App\Support\Arr::str($data, 'id', Ids::new());
        return self::createRow(Refund::class, $data);
    }

    /** @return array<string, mixed>|null */
    public function findRefundByIdempotency(string $key): ?array
    {
        $row = Refund::query()->where('idempotency_key', $key)->first();
        return $row === null ? null : $row->toArray();
    }

    public function refundedTotal(string $orderId): int
    {
        $total = 0;
        foreach (Refund::query()->where('order_id', $orderId)->get() as $row) {
            /** @var array<string, mixed> $refund */
            $refund = $row->toArray();
            $total += \App\Support\Arr::int($refund, 'amount_minor');
        }
        return $total;
    }

    /** @return array<int, array<string, mixed>> */
    public function payments(string $orderId): array
    {
        $rows = Payment::query()->where('order_id', $orderId)->get();
        return array_map(static function ($m): array {
            /** @var array<string, mixed> $out */
            $out = $m->toArray();
            return $out;
        }, $rows);
    }

    private function applyScope(mixed $query, CommerceScope $scope): void
    {
        $query->where('store_id', $scope->storeId)->where('channel_id', $scope->channelId);
        foreach (['tenant_id' => $scope->tenantId, 'seller_id' => $scope->sellerId, 'site_id' => $scope->siteId] as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function lines(string $orderId): array
    {
        $rows = OrderLine::query()->where('order_id', $orderId)->get();
        return array_map(static function ($m): array {
            /** @var array<string, mixed> $out */
            $out = $m->toArray();
            return $out;
        }, $rows);
    }
}
