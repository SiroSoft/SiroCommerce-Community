<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Models\Address;
use App\Models\Customer;
use App\Modules\Customer\Contracts\CustomerStore;
use App\Repositories\Concerns\CreatesModels;
use App\Support\CommerceScope;

final class CustomerStoreAdapter implements CustomerStore
{
    use CreatesModels;

    public function find(string $id): ?array { return $this->row(Customer::find($id)); }
    public function findByEmail(string $email): ?array { return $this->row(Customer::query()->where('email', strtolower(trim($email)))->first()); }
    public function address(string $customerId, string $addressId): ?array { return $this->row(Address::query()->where('id', $addressId)->where('customer_id', $customerId)->first()); }
    public function create(array $data): array { $result = self::createRow(Customer::class, $data); return $this->map($result); }
    public function createAddress(array $data): array { $result = self::createRow(Address::class, $data); return $this->map($result); }

    /** @param array<string, string> $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function list(CommerceScope $scope, int $page, int $perPage, array $filters = []): array
    {
        $page = max($page, 1);
        $perPage = min(max($perPage, 1), 100);
        $query = Customer::query()->where('store_id', $scope->storeId)->where('channel_id', $scope->channelId);
        $q = is_string($filters['q'] ?? null) ? trim((string) $filters['q']) : '';
        if ($q !== '') $query->whereRaw('(email LIKE :cq OR name LIKE :cq)', ['cq' => '%' . $q . '%']);
        $groupId = is_string($filters['group_id'] ?? null) ? trim((string) $filters['group_id']) : '';
        if ($groupId === '__none__') $query->whereNull('group_id');
        elseif ($groupId !== '') $query->where('group_id', $groupId);
        $result = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')->paginate($perPage, $page);
        $data = [];
        foreach ($result['data'] as $model) {
            $row = $this->row($model);
            if ($row !== null) $data[] = $row;
        }
        /** @var array{page: int, per_page: int, total: int, last_page: int} $meta */
        $meta = $result['meta'];
        return ['data' => $data, 'meta' => $meta];
    }

    public function setGroupId(string $customerId, ?string $groupId): void
    {
        $customer = Customer::find($customerId);
        if ($customer !== null) {
            $customer->setAttribute('group_id', $groupId);
            $customer->save();
        }
    }
    public function addresses(string $customerId): array
    {
        $rows = [];
        foreach (Address::query()->where('customer_id', $customerId)->get() as $model) { $row = $this->row($model); if ($row !== null) $rows[] = $row; }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    private function row(mixed $model): ?array { return is_object($model) && method_exists($model, 'toArray') ? $this->map($model->toArray()) : null; }
    /** @return array<string, mixed> */
    private function map(mixed $value): array { $result = []; if (is_array($value)) foreach ($value as $key => $item) if (is_string($key)) $result[$key] = $item; return $result; }
}
