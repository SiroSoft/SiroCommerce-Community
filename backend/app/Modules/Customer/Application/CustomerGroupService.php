<?php

declare(strict_types=1);

namespace App\Modules\Customer\Application;

use App\Models\CustomerGroup;
use App\Repositories\Concerns\CreatesModels;
use App\Support\Arr;
use App\Support\Ids;
use Siro\Core\Audit;

/**
 * F1 customer groups: the pricing lever (PricingService already reads
 * customer_group_id when quoting; pricing_customer_group_prices holds the
 * per-group prices). Groups are archived, never deleted — prices may
 * reference them.
 */
final class CustomerGroupService
{
    use CreatesModels;

    /** @return array<int, array<string, mixed>> */
    public function list(?string $state = null): array
    {
        $query = CustomerGroup::query()->orderBy('name', 'asc');
        if ($state !== null && $state !== '') $query->where('state', $state);
        $rows = [];
        foreach ($query->get() as $model) {
            $row = $this->row($model);
            if ($row !== null) $rows[] = $row;
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        return $this->row(CustomerGroup::find($id));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $code = trim(Arr::requiredStr($data, 'code'));
        $name = trim(Arr::requiredStr($data, 'name'));
        if ($code === '' || strlen($code) > 64) throw new \InvalidArgumentException('Group code is required (max 64 characters)');
        if ($name === '' || strlen($name) > 128) throw new \InvalidArgumentException('Group name is required (max 128 characters)');
        if (CustomerGroup::query()->where('code', $code)->first() !== null) throw new \InvalidArgumentException('Group code is already in use');
        $id = Ids::new();
        self::createRow(CustomerGroup::class, [
            'id' => $id,
            'code' => $code,
            'name' => $name,
            'state' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        Audit::log('commerce.admin.customer_group.created', ['id' => $id, 'code' => $code]);
        return $this->find($id) ?? throw new \RuntimeException('Customer group was not persisted');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(string $id, array $data): array
    {
        $group = CustomerGroup::find($id) ?? throw new \RuntimeException('Customer group not found');
        if (array_key_exists('name', $data)) {
            $name = trim(Arr::str($data, 'name'));
            if ($name === '' || strlen($name) > 128) throw new \InvalidArgumentException('Group name is required (max 128 characters)');
            $group->setAttribute('name', $name);
        }
        if (array_key_exists('state', $data)) {
            $state = Arr::str($data, 'state');
            if (!in_array($state, ['active', 'archived'], true)) throw new \InvalidArgumentException('Group state must be active or archived');
            $group->setAttribute('state', $state);
        }
        $group->save();
        Audit::log('commerce.admin.customer_group.updated', ['id' => $id]);
        return $this->find($id) ?? throw new \RuntimeException('Customer group not found');
    }

    /**
     * @return array<string, mixed>
     */
    public function archive(string $id): array
    {
        return $this->update($id, ['state' => 'archived']);
    }

    /** @return array<string, mixed>|null */
    private function row(mixed $model): ?array
    {
        if (!is_object($model) || !method_exists($model, 'toArray')) return null;
        /** @var array<string, mixed> $row */
        $row = $model->toArray();
        return $row;
    }
}
