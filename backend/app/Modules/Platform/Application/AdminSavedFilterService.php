<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Audit;
use Siro\Core\Database;

/**
 * C1 per-list saved filters: first-class replacement for Quick Filters
 * reusing the Workbench saved-views endpoint. Same shape as saved views
 * (per-user, per-scope, per-resource) but a dedicated table, so list
 * presets never mix with workbench dashboard views.
 */
final class AdminSavedFilterService
{
    /** @return array<int, array<string, mixed>> */
    public function list(CommerceScope $scope, int $userId, string $resource): array
    {
        $q = Database::connection()->prepare('SELECT * FROM admin_saved_filters WHERE user_id=? AND store_id=? AND channel_id=? AND resource=? ORDER BY name');
        $q->execute([$userId, $scope->storeId, $scope->channelId, $resource]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = array_map(fn ($r): array => $this->decode($r), $q->fetchAll() ?: []);
        return $rows;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, int $userId, array $data): array
    {
        $name = trim(Arr::requiredStr($data, 'name'));
        $resource = trim(Arr::requiredStr($data, 'resource'));
        if ($name === '' || strlen($name) > 128 || $resource === '' || strlen($resource) > 64 || !is_array($data['filters'] ?? null)) throw new \InvalidArgumentException('A filter name, resource and filters are required');
        $columns = $data['columns'] ?? [];
        if (!is_array($columns)) throw new \InvalidArgumentException('Columns must be an array of strings');
        foreach ($columns as $column) {
            if (!is_string($column)) throw new \InvalidArgumentException('Columns must be an array of strings');
        }
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        Database::connection()->prepare('INSERT INTO admin_saved_filters (id,user_id,store_id,channel_id,resource,name,filters_json,columns_json,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$id, $userId, $scope->storeId, $scope->channelId, $resource, $name, json_encode($data['filters'], JSON_THROW_ON_ERROR), json_encode($columns, JSON_THROW_ON_ERROR), $now, $now]);
        Audit::log('commerce.admin.saved_filter.created', ['id' => $id, 'resource' => $resource, 'scope' => $scope->key(), 'actor_id' => $userId]);
        return $this->find($id, $scope, $userId) ?? throw new \RuntimeException('Saved filter was not persisted');
    }

    public function delete(string $id, CommerceScope $scope, int $userId): void
    {
        $statement = Database::connection()->prepare('DELETE FROM admin_saved_filters WHERE id=? AND user_id=? AND store_id=? AND channel_id=?');
        $statement->execute([$id, $userId, $scope->storeId, $scope->channelId]);
        if ($statement->rowCount() !== 1) throw new \InvalidArgumentException('Saved filter not found');
        Audit::log('commerce.admin.saved_filter.deleted', ['id' => $id, 'scope' => $scope->key(), 'actor_id' => $userId]);
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, CommerceScope $scope, int $userId): ?array
    {
        $q = Database::connection()->prepare('SELECT * FROM admin_saved_filters WHERE id=? AND user_id=? AND store_id=? AND channel_id=?');
        $q->execute([$id, $userId, $scope->storeId, $scope->channelId]);
        $r = $q->fetch();
        return is_array($r) ? $this->decode($r) : null;
    }

    /** @return array<string, mixed> */
    private function decode(mixed $row): array
    {
        if (!is_array($row)) return [];
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($row as $key => $value) { if (is_string($key)) $out[$key] = $value; }
        foreach (['filters_json' => 'filters', 'columns_json' => 'columns'] as $from => $to) {
            if (array_key_exists($from, $out)) {
                $raw = $out[$from];
                $out[$to] = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
                unset($out[$from]);
            }
        }
        return $out;
    }
}
