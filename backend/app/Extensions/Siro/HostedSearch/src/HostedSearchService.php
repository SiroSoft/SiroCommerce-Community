<?php

declare(strict_types=1);

namespace App\Extensions\Siro\HostedSearch;

use App\Modules\Search\Application\CatalogIndexDocumentBuilder;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;

/**
     * Hosted catalog search (Algolia / Typesense) scoped by store/channel.
 *
     * This complements — never replaces — core search: core ships a
     * Meilisearch adapter (CATALOG_SEARCH_PROVIDER=meili) with native SQL
     * fallback. This plugin adds the two hosted providers merchants ask for,
     * with per-scope settings, product index sync (full reindex +
     * incremental upsert/delete), and a public search contract that falls
     * back to the same native SQL catalog search core uses whenever the
     * provider is disabled, unconfigured, or errors. A provider outage must
     * never take storefront search down.
 *
     * Provider keys are stored encrypted (SecretBox) and only ever returned
     * masked. The transport closure mirrors MeiliCatalogSearchProvider so
     * tests inject a fake; no live provider call happens in tests.
     */
final class HostedSearchService
{
    public const PROVIDER_ALGOLIA = 'algolia';
    public const PROVIDER_TYPESENSE = 'typesense';
    public const BATCH_SIZE = 500;
    public const MAX_LIMIT = 50;

    private const COLUMNS = 'id, store_id, channel_id, enabled, provider, algolia_app_id, '
        . 'algolia_admin_key_enc, algolia_search_key_enc, algolia_index_name, typesense_host, '
        . 'typesense_api_key_enc, typesense_collection_name, last_sync_status, last_sync_count, '
        . 'last_error, last_sync_at, created_at, updated_at';

    private const PRODUCT_COLUMNS = 'id, name, slug, description, tags_json, category_id, brand_id, '
        . 'status, archived_at, store_id, channel_id, locale, currency, allow_backorder, min_tier';

    /** @var \Closure(string, string, array<string, string>, ?string): HttpResponse|null */
    private readonly ?\Closure $transport;

    /** @param \Closure(string, string, array<string, string>, ?string): HttpResponse|null $transport */
    public function __construct(?\Closure $transport = null)
    {
        $this->transport = $transport;
        // HttpResponse is declared in Http.php; load it so injected fake
        // transports can return the same type as the real sender.
        class_exists(\Siro\Core\Http::class);
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->find($scope);
        return $row !== null ? $this->present($row) : $this->defaults($scope);
    }

    /**
     * Idempotent upsert. Missing fields keep current values; a masked
     * placeholder (••••1234) for a key field also keeps the stored key,
     * so an admin form round-trip never wipes secrets. An empty string
     * clears a key/field explicitly.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->find($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, false),
            'provider' => $this->providerField($data, $current),
            'algolia_app_id' => $this->textField($data, 'algolia_app_id', $current, '/^[A-Za-z0-9]{6,20}$/', 'algolia_app_id must be 6-20 alphanumeric characters'),
            'algolia_index_name' => $this->textField($data, 'algolia_index_name', $current, '/^[A-Za-z0-9_-]{1,128}$/', 'algolia_index_name must be 1-128 letters, digits, dashes or underscores'),
            'typesense_host' => $this->hostField($data, $current),
            'typesense_collection_name' => $this->textField($data, 'typesense_collection_name', $current, '/^[A-Za-z0-9_-]{1,128}$/', 'typesense_collection_name must be 1-128 letters, digits, dashes or underscores'),
            'algolia_admin_key_enc' => $this->keyField($data, 'algolia_admin_api_key', $current, 'algolia_admin_key_enc'),
            'algolia_search_key_enc' => $this->keyField($data, 'algolia_search_api_key', $current, 'algolia_search_key_enc'),
            'typesense_api_key_enc' => $this->keyField($data, 'typesense_api_key', $current, 'typesense_api_key_enc'),
        ];

        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $this->updateRow($scope, $values, $now);
        } else {
            try {
                Database::table('ext_hosted_search')->insert(array_merge($values, [
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'last_sync_status' => 'never',
                    'last_sync_count' => 0,
                    'last_error' => '',
                    'last_sync_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } catch (\Throwable $exception) {
                if ($this->find($scope) === null) {
                    throw new \RuntimeException('Hosted search settings could not be saved', 0, $exception);
                }
                $this->updateRow($scope, $values, $now);
            }
        }

        $saved = $this->find($scope);
        if ($saved === null) {
            throw new \RuntimeException('Hosted search settings could not be saved');
        }
        return $this->present($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $row = $this->find($scope);
        return [
            'enabled' => $settings['enabled'],
            'provider' => $settings['provider'],
            'configured' => $row !== null && $this->isConfigured($row),
            'index_name' => $settings['provider'] === self::PROVIDER_TYPESENSE
                ? $settings['typesense_collection_name']
                : $settings['algolia_index_name'],
            'products_in_scope' => $this->countScopedProducts($scope),
            'last_sync_status' => $settings['last_sync_status'],
            'last_sync_count' => $settings['last_sync_count'],
            'last_sync_at' => $settings['last_sync_at'],
            'last_error' => $settings['last_error'],
        ];
    }

    /**
     * Full reindex: upsert every active, non-archived product in scope in
     * batches. Provider failures are recorded (last_sync_status=failed)
     * and reported in the result instead of throwing, so the admin sees
     * the partial outcome. Throws only when disabled/unconfigured.
     *
     * @return array{provider: string, indexed: int, failed: int, status: string, error: string}
     */
    public function reindex(CommerceScope $scope): array
    {
        $row = $this->requireConfigured($scope);
        $indexed = 0;
        $failed = 0;
        $error = '';
        $lastId = null;
        do {
            $products = $this->scopedProducts($scope, $lastId, self::BATCH_SIZE);
            if ($products === []) {
                break;
            }
            $lastId = Arr::str($products[count($products) - 1], 'id');
            $documents = $this->documentsFor($products);
            try {
                $this->pushDocuments($row, $documents);
                $indexed += count($documents);
            } catch (\Throwable $exception) {
                $failed += count($documents);
                $error = $this->safeError($exception);
            }
        } while (count($products) === self::BATCH_SIZE);

        $status = $failed === 0 ? 'ok' : 'failed';
        $this->recordSync($scope, $status, $indexed, $error);
        return [
            'provider' => Arr::str($row, 'provider'),
            'indexed' => $indexed,
            'failed' => $failed,
            'status' => $status,
            'error' => $error,
        ];
    }

    /**
     * Incremental sync for one product: upserts it when active in scope,
     * deletes it from the index when missing/inactive/archived.
     *
     * @return array{product_id: string, action: string, provider: string}
     */
    public function syncProduct(CommerceScope $scope, string $productId): array
    {
        $row = $this->requireConfigured($scope);
        $productId = trim($productId);
        if ($productId === '') {
            throw new \InvalidArgumentException('product_id is required');
        }
        $product = $this->scopedProduct($scope, $productId);
        if ($product === null || Arr::str($product, 'status') !== 'active' || Arr::str($product, 'archived_at') !== '') {
            $this->deleteDocuments($row, [$productId]);
            $this->recordSync($scope, 'ok', 0, '');
            return ['product_id' => $productId, 'action' => 'deleted', 'provider' => Arr::str($row, 'provider')];
        }
        $this->pushDocuments($row, $this->documentsFor([$product]));
        $this->recordSync($scope, 'ok', 1, '');
        return ['product_id' => $productId, 'action' => 'indexed', 'provider' => Arr::str($row, 'provider')];
    }

    /** @return array{product_id: string, action: string, provider: string} */
    public function deleteProduct(CommerceScope $scope, string $productId): array
    {
        $row = $this->requireConfigured($scope);
        $productId = trim($productId);
        if ($productId === '') {
            throw new \InvalidArgumentException('product_id is required');
        }
        $this->deleteDocuments($row, [$productId]);
        return ['product_id' => $productId, 'action' => 'deleted', 'provider' => Arr::str($row, 'provider')];
    }

    /**
     * Public search contract. Provider first; any disabled/unconfigured/
     * error state falls back to native SQL catalog search with
     * fallback=true so the storefront can tell (and tests can prove) the
     * degradation path. Empty query is a client error, never a fallback.
     *
     * @return array{query: string, provider: string, fallback: bool, total: int,
     *               ids: list<string>, items: list<array<string, mixed>>}
     */
    public function search(CommerceScope $scope, string $query, int $limit = 20, int $offset = 0): array
    {
        $query = trim($query);
        if ($query === '' || mb_strlen($query) > 80) {
            throw new \InvalidArgumentException('q must contain 1-80 characters');
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);

        $row = $this->find($scope);
        if ($row !== null && $this->boolValue($row['enabled'] ?? null) && $this->isConfigured($row)) {
            try {
                $result = Arr::str($row, 'provider') === self::PROVIDER_TYPESENSE
                    ? $this->typesenseSearch($row, $scope, $query, $limit, $offset)
                    : $this->algoliaSearch($row, $scope, $query, $limit, $offset);
                return ['query' => $query, 'provider' => Arr::str($row, 'provider'), 'fallback' => false] + $result;
            } catch (\Throwable) {
                // Provider outage: fall through to native search below.
            }
        }
        $result = $this->nativeSearch($scope, $query, $limit, $offset);
        return ['query' => $query, 'provider' => 'native', 'fallback' => true] + $result;
    }

    /**
     * Document mapping shared by both providers (Algolia adds objectID).
     * Reuses the core CatalogIndexDocumentBuilder so hosted documents
     * carry exactly the fields the Meilisearch index carries.
     *
     * @param array<string, mixed> $product
     * @param array<int, array<string, mixed>> $variants
     * @return array<string, mixed>
     */
    public function mapDocument(array $product, array $variants = [], string $category = '', bool $inStock = false): array
    {
        return (new CatalogIndexDocumentBuilder())->build($product, $variants, $category, $inStock);
    }

    /**
     * Algolia batch payload (addObject / deleteObject actions).
     *
     * @param list<array<string, mixed>> $documents
     * @return array{requests: list<array{action: string, body: array<string, mixed>}>}
     */
    public function algoliaBatchPayload(array $documents, string $action = 'addObject'): array
    {
        $requests = [];
        foreach ($documents as $document) {
            $id = Arr::str($document, 'id');
            $body = $action === 'deleteObject' ? ['objectID' => $id] : (['objectID' => $id] + $document);
            $requests[] = ['action' => $action, 'body' => $body];
        }
        return ['requests' => $requests];
    }

    /**
     * Typesense import payload: one JSON document per line (JSONL).
     *
     * @param list<array<string, mixed>> $documents
     */
    public function typesenseImportPayload(array $documents): string
    {
        $lines = [];
        foreach ($documents as $document) {
            $lines[] = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return implode("\n", $lines);
    }

    // -- provider calls -------------------------------------------------

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $documents
     */
    private function pushDocuments(array $row, array $documents): void
    {
        if ($documents === []) {
            return;
        }
        if (Arr::str($row, 'provider') === self::PROVIDER_TYPESENSE) {
            $url = $this->typesenseBase($row) . '/collections/'
                . rawurlencode(Arr::str($row, 'typesense_collection_name'))
                . '/documents/import?action=upsert';
            $response = $this->send('POST', $url, $this->typesenseHeaders($row), $this->typesenseImportPayload($documents));
            $this->assertOk($response, 'typesense import');
            // Import answers 200 with one JSON line per document; a line
            // with success=false is a per-document failure.
            foreach (explode("\n", trim($response->body())) as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded) && ($decoded['success'] ?? true) === false) {
                    throw new \RuntimeException('typesense import rejected a document');
                }
            }
            return;
        }
        $url = $this->algoliaBase($row, false) . '/1/indexes/'
            . rawurlencode(Arr::str($row, 'algolia_index_name')) . '/batch';
        $body = json_encode($this->algoliaBatchPayload($documents), JSON_THROW_ON_ERROR);
        $this->assertOk($this->send('POST', $url, $this->algoliaHeaders($row, true), $body), 'algolia batch');
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $ids
     */
    private function deleteDocuments(array $row, array $ids): void
    {
        if (Arr::str($row, 'provider') === self::PROVIDER_TYPESENSE) {
            foreach ($ids as $id) {
                $url = $this->typesenseBase($row) . '/collections/'
                    . rawurlencode(Arr::str($row, 'typesense_collection_name'))
                    . '/documents/' . rawurlencode($id);
                $response = $this->send('DELETE', $url, $this->typesenseHeaders($row), null);
                if ($response->status() !== 404) {
                    $this->assertOk($response, 'typesense delete');
                }
            }
            return;
        }
        $documents = array_map(static fn (string $id): array => ['id' => $id], $ids);
        $url = $this->algoliaBase($row, false) . '/1/indexes/'
            . rawurlencode(Arr::str($row, 'algolia_index_name')) . '/batch';
        $body = json_encode($this->algoliaBatchPayload($documents, 'deleteObject'), JSON_THROW_ON_ERROR);
        $this->assertOk($this->send('POST', $url, $this->algoliaHeaders($row, true), $body), 'algolia delete');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{total: int, ids: list<string>, items: list<array<string, mixed>>}
     */
    private function algoliaSearch(array $row, CommerceScope $scope, string $query, int $limit, int $offset): array
    {
        $url = $this->algoliaBase($row, true) . '/1/indexes/'
            . rawurlencode(Arr::str($row, 'algolia_index_name')) . '/query';
        $payload = [
            'query' => $query,
            'hitsPerPage' => $limit,
            'page' => intdiv($offset, $limit),
            'filters' => 'store_id:' . $scope->storeId . ' AND channel_id:' . $scope->channelId,
        ];
        $response = $this->send('POST', $url, $this->algoliaHeaders($row, false), json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertOk($response, 'algolia search');
        $decoded = $this->decode($response);
        $hits = is_array($decoded['hits'] ?? null) ? $decoded['hits'] : [];
        $items = [];
        foreach ($hits as $hit) {
            if (is_array($hit)) {
                $items[] = $this->presentHit($this->cleanRow($hit));
            }
        }
        $total = is_numeric($decoded['nbHits'] ?? null) ? (int) $decoded['nbHits'] : count($items);
        return ['total' => max(0, $total), 'ids' => array_map(static fn (array $item): string => Arr::str($item, 'id'), $items), 'items' => $items];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{total: int, ids: list<string>, items: list<array<string, mixed>>}
     */
    private function typesenseSearch(array $row, CommerceScope $scope, string $query, int $limit, int $offset): array
    {
        $params = http_build_query([
            'q' => $query,
            'query_by' => 'name,description,tags',
            'filter_by' => 'store_id:=' . $scope->storeId . ' && channel_id:=' . $scope->channelId,
            'per_page' => $limit,
            'page' => intdiv($offset, $limit) + 1,
        ]);
        $url = $this->typesenseBase($row) . '/collections/'
            . rawurlencode(Arr::str($row, 'typesense_collection_name'))
            . '/documents/search?' . $params;
        $response = $this->send('GET', $url, $this->typesenseHeaders($row), null);
        $this->assertOk($response, 'typesense search');
        $decoded = $this->decode($response);
        $hits = is_array($decoded['hits'] ?? null) ? $decoded['hits'] : [];
        $items = [];
        foreach ($hits as $hit) {
            if (is_array($hit) && is_array($hit['document'] ?? null)) {
                $items[] = $this->presentHit($this->cleanRow($hit['document']));
            }
        }
        $total = is_numeric($decoded['found'] ?? null) ? (int) $decoded['found'] : count($items);
        return ['total' => max(0, $total), 'ids' => array_map(static fn (array $item): string => Arr::str($item, 'id'), $items), 'items' => $items];
    }

    /**
     * Native SQL fallback — the same degradation core search uses when
     * Meilisearch is unavailable.
     *
     * @return array{total: int, ids: list<string>, items: list<array<string, mixed>>}
     */
    private function nativeSearch(CommerceScope $scope, string $query, int $limit, int $offset): array
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
        // MySQL string literals eat a backslash, so its ESCAPE clause needs
        // the doubled form; SQLite/Postgres take the single character.
        $escape = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? "'\\\\'" : "'\\'";
        $where = "store_id = ? AND channel_id = ? AND status = 'active' AND archived_at IS NULL "
            . "AND (name LIKE ? ESCAPE {$escape} OR description LIKE ? ESCAPE {$escape} OR tags_json LIKE ? ESCAPE {$escape})";
        $params = [$scope->storeId, $scope->channelId, $like, $like, $like];

        $countStmt = Database::connection()->prepare('SELECT COUNT(*) FROM products WHERE ' . $where);
        if (!$countStmt instanceof \PDOStatement) {
            throw new \RuntimeException('Native search failed');
        }
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            'SELECT id, name, slug, currency, '
            . '(SELECT MIN(price_minor) FROM product_variants WHERE product_id = products.id) AS price_minor '
            . 'FROM products WHERE ' . $where . ' ORDER BY name ASC, id ASC LIMIT ? OFFSET ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Native search failed');
        }
        $stmt->execute([...$params, $limit, $offset]);
        $items = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $items[] = $this->presentHit($this->cleanRow($row));
            }
        }
        return ['total' => $total, 'ids' => array_map(static fn (array $item): string => Arr::str($item, 'id'), $items), 'items' => $items];
    }

    /**
     * @param array<int|string, mixed> $row
     * @return array<string, mixed>
     */
    private function cleanRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * @param array<string, mixed> $hit
     * @return array<string, mixed>
     */
    private function presentHit(array $hit): array
    {
        return [
            'id' => Arr::str($hit, 'id') !== '' ? Arr::str($hit, 'id') : Arr::str($hit, 'objectID'),
            'name' => Arr::str($hit, 'name'),
            'slug' => Arr::str($hit, 'slug'),
            'price_minor' => Arr::int($hit, 'price_minor'),
            'currency' => Arr::str($hit, 'currency'),
            'in_stock' => ($hit['in_stock'] ?? false) === true || Arr::int($hit, 'in_stock') === 1,
        ];
    }

    // -- product loading --------------------------------------------------

    /**
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    private function documentsFor(array $products): array
    {
        $ids = array_map(static fn (array $p): string => Arr::str($p, 'id'), $products);
        $variantsByProduct = [];
        $variantIds = [];
        foreach ($this->rowsIn('SELECT id, product_id, price_minor FROM product_variants WHERE product_id IN (%s)', $ids) as $variant) {
            $variantsByProduct[Arr::str($variant, 'product_id')][] = $variant;
            $variantIds[] = Arr::str($variant, 'id');
        }
        $stockByVariant = [];
        foreach ($this->rowsIn('SELECT variant_id, on_hand, reserved FROM inventory_items WHERE variant_id IN (%s)', $variantIds) as $item) {
            $variantId = Arr::str($item, 'variant_id');
            $stockByVariant[$variantId] = ($stockByVariant[$variantId] ?? 0)
                + max(0, Arr::int($item, 'on_hand') - Arr::int($item, 'reserved'));
        }
        $categoryIds = array_values(array_unique(array_filter(
            array_map(static fn (array $p): string => Arr::str($p, 'category_id'), $products),
            static fn (string $id): bool => $id !== ''
        )));
        $categorySlugs = [];
        foreach ($this->rowsIn('SELECT id, slug FROM categories WHERE id IN (%s)', $categoryIds) as $category) {
            $categorySlugs[Arr::str($category, 'id')] = Arr::str($category, 'slug');
        }

        $documents = [];
        foreach ($products as $product) {
            $id = Arr::str($product, 'id');
            $variants = $variantsByProduct[$id] ?? [];
            $stock = 0;
            foreach ($variants as $variant) {
                $stock += $stockByVariant[Arr::str($variant, 'id')] ?? 0;
            }
            $inStock = Arr::int($product, 'allow_backorder') === 1 || $stock > 0;
            $documents[] = $this->mapDocument(
                $product,
                $variants,
                $categorySlugs[Arr::str($product, 'category_id')] ?? '',
                $inStock
            );
        }
        return $documents;
    }

    /**
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    private function rowsIn(string $sqlTemplate, array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== ''));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(sprintf($sqlTemplate, $placeholders));
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $clean = [];
                foreach ($row as $key => $value) {
                    if (is_string($key)) {
                        $clean[$key] = $value;
                    }
                }
                $rows[] = $clean;
            }
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function scopedProducts(CommerceScope $scope, ?string $afterId, int $limit): array
    {
        $sql = 'SELECT ' . self::PRODUCT_COLUMNS . " FROM products WHERE store_id = ? AND channel_id = ? "
            . "AND status = 'active' AND archived_at IS NULL";
        $params = [$scope->storeId, $scope->channelId];
        if ($afterId !== null && $afterId !== '') {
            $sql .= ' AND id > ?';
            $params[] = $afterId;
        }
        $sql .= ' ORDER BY id ASC LIMIT ?';
        $params[] = $limit;
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $clean = [];
                foreach ($row as $key => $value) {
                    if (is_string($key)) {
                        $clean[$key] = $value;
                    }
                }
                $rows[] = $clean;
            }
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    private function scopedProduct(CommerceScope $scope, string $productId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::PRODUCT_COLUMNS . ' FROM products WHERE id = ? AND store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$productId, $scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    private function countScopedProducts(CommerceScope $scope): int
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM products WHERE store_id = ? AND channel_id = ? AND status = 'active' AND archived_at IS NULL"
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        return (int) $stmt->fetchColumn();
    }

    // -- settings plumbing ------------------------------------------------

    /** @return array<string, mixed> */
    private function requireConfigured(CommerceScope $scope): array
    {
        $row = $this->find($scope);
        if ($row === null || !$this->boolValue($row['enabled'] ?? null)) {
            throw new \RuntimeException('Hosted search is disabled for this scope');
        }
        if (!$this->isConfigured($row)) {
            throw new \RuntimeException('Hosted search provider is not fully configured');
        }
        return $row;
    }

    /** @param array<string, mixed> $row */
    private function isConfigured(array $row): bool
    {
        if (Arr::str($row, 'provider') === self::PROVIDER_TYPESENSE) {
            return Arr::str($row, 'typesense_host') !== ''
                && Arr::str($row, 'typesense_collection_name') !== ''
                && SecretBox::decrypt(Arr::str($row, 'typesense_api_key_enc')) !== '';
        }
        return Arr::str($row, 'algolia_app_id') !== ''
            && Arr::str($row, 'algolia_index_name') !== ''
            && SecretBox::decrypt(Arr::str($row, 'algolia_admin_key_enc')) !== '';
    }

    private function recordSync(CommerceScope $scope, string $status, int $count, string $error): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_hosted_search SET last_sync_status = ?, last_sync_count = ?, last_error = ?, '
            . 'last_sync_at = ?, updated_at = ? WHERE store_id = ? AND channel_id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $now = date('Y-m-d H:i:s');
            $stmt->execute([$status, $count, substr($error, 0, 512), $now, $now, $scope->storeId, $scope->channelId]);
        }
    }

    /** @param array<string, mixed> $values */
    private function updateRow(CommerceScope $scope, array $values, string $now): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_hosted_search SET enabled = ?, provider = ?, algolia_app_id = ?, '
            . 'algolia_admin_key_enc = ?, algolia_search_key_enc = ?, algolia_index_name = ?, '
            . 'typesense_host = ?, typesense_api_key_enc = ?, typesense_collection_name = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Hosted search settings could not be saved');
        }
        $stmt->execute([
            ($values['enabled'] ?? false) === true ? 1 : 0,
            Arr::str($values, 'provider'),
            Arr::str($values, 'algolia_app_id'),
            Arr::str($values, 'algolia_admin_key_enc'),
            Arr::str($values, 'algolia_search_key_enc'),
            Arr::str($values, 'algolia_index_name'),
            Arr::str($values, 'typesense_host'),
            Arr::str($values, 'typesense_api_key_enc'),
            Arr::str($values, 'typesense_collection_name'),
            $now,
            $scope->storeId,
            $scope->channelId,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function find(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ext_hosted_search WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /** @return array<string, mixed> */
    private function defaults(CommerceScope $scope): array
    {
        return [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'provider' => self::PROVIDER_ALGOLIA,
            'algolia_app_id' => '',
            'algolia_admin_api_key' => '',
            'has_algolia_admin_api_key' => false,
            'algolia_search_api_key' => '',
            'has_algolia_search_api_key' => false,
            'algolia_index_name' => '',
            'typesense_host' => '',
            'typesense_api_key' => '',
            'has_typesense_api_key' => false,
            'typesense_collection_name' => '',
            'last_sync_status' => 'never',
            'last_sync_count' => 0,
            'last_error' => '',
            'last_sync_at' => null,
            'created_at' => null,
            'updated_at' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'provider' => Arr::str($row, 'provider'),
            'algolia_app_id' => Arr::str($row, 'algolia_app_id'),
            'algolia_admin_api_key' => SecretBox::mask(Arr::str($row, 'algolia_admin_key_enc')),
            'has_algolia_admin_api_key' => Arr::str($row, 'algolia_admin_key_enc') !== '',
            'algolia_search_api_key' => SecretBox::mask(Arr::str($row, 'algolia_search_key_enc')),
            'has_algolia_search_api_key' => Arr::str($row, 'algolia_search_key_enc') !== '',
            'algolia_index_name' => Arr::str($row, 'algolia_index_name'),
            'typesense_host' => Arr::str($row, 'typesense_host'),
            'typesense_api_key' => SecretBox::mask(Arr::str($row, 'typesense_api_key_enc')),
            'has_typesense_api_key' => Arr::str($row, 'typesense_api_key_enc') !== '',
            'typesense_collection_name' => Arr::str($row, 'typesense_collection_name'),
            'last_sync_status' => Arr::str($row, 'last_sync_status'),
            'last_sync_count' => Arr::int($row, 'last_sync_count'),
            'last_error' => Arr::str($row, 'last_error'),
            'last_sync_at' => is_string($row['last_sync_at'] ?? null) ? $row['last_sync_at'] : null,
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    // -- field normalization ----------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $field, ?array $current, bool $default): bool
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? $this->boolValue($current[$field] ?? null) : $default;
        }
        $value = $data[$field];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false'], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException($field . ' must be a boolean (true/false)');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function providerField(array $data, ?array $current): string
    {
        if (!array_key_exists('provider', $data)) {
            return $current !== null ? Arr::str($current, 'provider') : self::PROVIDER_ALGOLIA;
        }
        $value = $data['provider'];
        if (!is_string($value) || !in_array(strtolower(trim($value)), [self::PROVIDER_ALGOLIA, self::PROVIDER_TYPESENSE], true)) {
            throw new \InvalidArgumentException('provider must be algolia or typesense');
        }
        return strtolower(trim($value));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function textField(array $data, string $field, ?array $current, string $pattern, string $message): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $field) : '';
        }
        $value = $data[$field];
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match($pattern, $value) !== 1) {
            throw new \InvalidArgumentException($message);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function hostField(array $data, ?array $current): string
    {
        if (!array_key_exists('typesense_host', $data)) {
            return $current !== null ? Arr::str($current, 'typesense_host') : '';
        }
        $value = $data['typesense_host'];
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('typesense_host must be a string');
        }
        $host = rtrim(trim($value), '/');
        if (filter_var($host, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($host, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('typesense_host must be an http(s) URL');
        }
        return $host;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function keyField(array $data, string $field, ?array $current, string $column): string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::str($current, $column) : '';
        }
        $value = $data[$field];
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if (SecretBox::isMaskedPlaceholder($value)) {
            return $current !== null ? Arr::str($current, $column) : '';
        }
        if (strlen($value) < 8 || strlen($value) > 512) {
            throw new \InvalidArgumentException($field . ' must be 8-512 characters');
        }
        return SecretBox::encrypt($value);
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    // -- transport ----------------------------------------------------------

    /** @param array<string, mixed> $row */
    private function algoliaBase(array $row, bool $search): string
    {
        $appId = strtolower(Arr::str($row, 'algolia_app_id'));
        return 'https://' . $appId . ($search ? '-dsn' : '') . '.algolia.net';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function algoliaHeaders(array $row, bool $admin): array
    {
        $key = SecretBox::decrypt(Arr::str($row, $admin ? 'algolia_admin_key_enc' : 'algolia_search_key_enc'));
        if ($key === '') {
            $key = SecretBox::decrypt(Arr::str($row, 'algolia_admin_key_enc'));
        }
        return [
            'Content-Type' => 'application/json',
            'X-Algolia-Application-Id' => Arr::str($row, 'algolia_app_id'),
            'X-Algolia-API-Key' => $key,
        ];
    }

    /** @param array<string, mixed> $row */
    private function typesenseBase(array $row): string
    {
        return rtrim(Arr::str($row, 'typesense_host'), '/');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function typesenseHeaders(array $row): array
    {
        return [
            'Content-Type' => 'application/json',
            'X-TYPESENSE-API-KEY' => SecretBox::decrypt(Arr::str($row, 'typesense_api_key_enc')),
        ];
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }
        if ($method === '') {
            throw new \RuntimeException('HTTP method is required');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize hosted search request');
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body ?? '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
        ]);
        $responseBody = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (!is_string($responseBody)) {
            throw new \RuntimeException('Hosted search request failed: ' . $error);
        }
        return new HttpResponse($status, $responseBody, '');
    }

    private function assertOk(HttpResponse $response, string $action): void
    {
        if ($response->status() >= 200 && $response->status() < 300) {
            return;
        }
        throw new \RuntimeException($action . ' failed with status ' . (string) $response->status());
    }

    /** @return array<string, mixed> */
    private function decode(HttpResponse $response): array
    {
        $decoded = json_decode($response->body(), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Hosted search provider returned an invalid response');
        }
        $clean = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    private function safeError(\Throwable $exception): string
    {
        // Provider errors must never echo credentials; our messages only
        // carry the action + status, so a plain truncation is safe.
        return substr($exception->getMessage(), 0, 512);
    }
}
