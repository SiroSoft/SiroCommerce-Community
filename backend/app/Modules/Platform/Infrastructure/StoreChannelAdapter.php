<?php
declare(strict_types=1);
namespace App\Modules\Platform\Infrastructure;
use App\Models\Channel; use App\Models\Store; use App\Modules\StoreChannel\Contracts\StoreChannelStore; use App\Support\Arr; use App\Support\Ids; use App\Repositories\Concerns\CreatesModels; use Siro\Core\Database;
final class StoreChannelAdapter implements StoreChannelStore { use CreatesModels;
 /** @param array<string,mixed> $data
  * @return array<string,mixed> */ public function createStore(array $data): array { $data['id'] = Ids::new(); $row = self::createRow(Store::class, $data); if (Store::query()->count() === 1) { /* this is the first store: it becomes the default */ $this->setDefaultStore(Arr::requiredStr($row, 'id')); $row['is_default'] = true; } return $row; }
 /** @param array<string,mixed> $data
  * @return array<string,mixed> */ public function createChannel(array $data): array { $data['id'] = Ids::new(); $row = self::createRow(Channel::class, $data); $storeId = Arr::str($row, 'store_id'); if ($storeId !== '' && Channel::query()->where('store_id', $storeId)->count() === 1) { /* first channel of this store: it becomes the default */ $this->setDefaultChannel(Arr::requiredStr($row, 'id')); $row['is_default'] = true; } return $row; }
 /** @return array<int,array<string,mixed>> */ public function stores(): array { return $this->rows(Store::query()->get()); }
 /** @return array<int,array<string,mixed>> */ public function channels(string $storeId): array { return $this->rows(Channel::query()->where('store_id', $storeId)->get()); }
 /** @return array<string,mixed> */ public function setDefaultStore(string $id): array
 {
     /** @var array<string, mixed> $result */
     $result = Database::transaction(function () use ($id): array {
         $store = Store::find($id) ?? throw new \RuntimeException('Store not found');
         /** @var array<string, mixed> $row */
         $row = $store->toArray();
         Store::query()->where('is_default', 1)->update(['is_default' => 0]);
         // Query-builder update, not $store->save(): the model was loaded
         // before the clear above, so setAttribute(1) would not be dirty
         // when this store was already the default — and find() returns a
         // static identity-map instance, so re-finding would still be stale.
         Store::query()->where('id', $id)->update(['is_default' => 1]);
         $row['is_default'] = true;
         return $row;
     });
     return $result;
 }
 /** @return array<string,mixed> */ public function setDefaultChannel(string $id): array
 {
     /** @var array<string, mixed> $result */
     $result = Database::transaction(function () use ($id): array {
         $channel = Channel::find($id) ?? throw new \RuntimeException('Channel not found');
         /** @var array<string, mixed> $row */
         $row = $channel->toArray();
         $storeId = Arr::str($row, 'store_id');
         Channel::query()->where('store_id', $storeId)->where('is_default', 1)->update(['is_default' => 0]);
         Channel::query()->where('id', $id)->update(['is_default' => 1]);
         $row['is_default'] = true;
         return $row;
     });
     return $result;
 }
 /** @param iterable<int,mixed> $models
  * @return array<int,array<string,mixed>> */ private function rows(iterable $models): array { $rows=[]; foreach ($models as $model) if (is_object($model) && method_exists($model, 'toArray')) { $value=$model->toArray(); if (is_array($value)) { $row=[]; foreach ($value as $key=>$item) if (is_string($key)) $row[$key]=$item; $rows[]=$row; } } return $rows; }
}
