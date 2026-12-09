<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\ChannelSync;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Channel-sync core persistence (reusable by every multichannel
 * connector; first shipped inside siro/shopify-connector).
 *
 * Owns the generic engine tables: accounts (scoped, N per channel),
 * entity mappings (local <-> remote + last-synced hash), the idempotent
 * sync-job queue, the sync log, webhook dedupe and order-import dedupe.
 * Channel adapters (Shopify today) contain only remote API shapes; all
 * queue/idempotency/oversell bookkeeping lives here so the next channel
 * (WooCommerce, eBay, ...) reuses it unchanged.
 *
 * Bulkhead rule: jobs are claimed and processed per account. One
 * account's 429 storm or expired token opens only its own circuit
 * breaker; other accounts keep syncing.
 */
final class ChannelStore
{
    public const MAX_JOB_ATTEMPTS = 5;

    /** @return list<array<string, mixed>> */
    public function accounts(CommerceScope $scope, string $channel): array
    {
        return $this->rows(
            'SELECT * FROM ext_channel_accounts WHERE channel = ? AND store_id = ? AND channel_id = ? ORDER BY created_at ASC, id ASC',
            [$channel, $scope->storeId, $scope->channelId]
        );
    }

    /** @return array<string, mixed>|null */
    public function account(CommerceScope $scope, string $channel, string $accountId): ?array
    {
        return $this->row(
            'SELECT * FROM ext_channel_accounts WHERE id = ? AND channel = ? AND store_id = ? AND channel_id = ? LIMIT 1',
            [$accountId, $channel, $scope->storeId, $scope->channelId]
        );
    }

    /**
     * Webhook intake has no admin scope: the shop domain identifies the
     * account. Only enabled accounts accept webhooks.
     *
     * @return array<string, mixed>|null
     */
    public function accountByShopDomain(string $channel, string $shopDomain): ?array
    {
        return $this->row(
            'SELECT * FROM ext_channel_accounts WHERE channel = ? AND shop_domain = ? AND enabled = 1 ORDER BY created_at ASC LIMIT 1',
            [$channel, $shopDomain]
        );
    }

    /**
     * @param array<string, mixed> $values column => value (already validated/encrypted)
     * @return array<string, mixed>
     */
    public function insertAccount(CommerceScope $scope, string $channel, array $values): array
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge($values, [
            'id' => Ids::new(),
            'channel' => $channel,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Database::table('ext_channel_accounts')->insert($row);
        $saved = $this->account($scope, $channel, Arr::str($row, 'id'));
        if ($saved === null) {
            throw new \RuntimeException('Channel account could not be saved');
        }
        return $saved;
    }

    /** @param array<string, mixed> $values */
    public function updateAccount(string $accountId, array $values): void
    {
        $values['updated_at'] = date('Y-m-d H:i:s');
        $this->updateById('ext_channel_accounts', $accountId, $values);
    }

    public function deleteAccount(string $accountId): void
    {
        foreach (['ext_channel_order_imports', 'ext_channel_webhook_events', 'ext_channel_sync_log', 'ext_channel_jobs', 'ext_channel_mappings'] as $table) {
            Database::execute('DELETE FROM ' . $table . ' WHERE account_id = ?', [$accountId]);
        }
        Database::execute('DELETE FROM ext_channel_accounts WHERE id = ?', [$accountId]);
    }

    // -- mappings -----------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function mapping(string $accountId, string $entityType, string $localId): ?array
    {
        return $this->row(
            'SELECT * FROM ext_channel_mappings WHERE account_id = ? AND entity_type = ? AND local_id = ? LIMIT 1',
            [$accountId, $entityType, $localId]
        );
    }

    /** @return array<string, mixed>|null */
    public function mappingByRemote(string $accountId, string $entityType, string $remoteId): ?array
    {
        if ($remoteId === '') {
            return null;
        }
        return $this->row(
            'SELECT * FROM ext_channel_mappings WHERE account_id = ? AND entity_type = ? AND remote_id = ? LIMIT 1',
            [$accountId, $entityType, $remoteId]
        );
    }

    /** @return array<string, mixed>|null */
    public function mappingBySku(string $accountId, string $sku): ?array
    {
        if ($sku === '') {
            return null;
        }
        return $this->row(
            "SELECT * FROM ext_channel_mappings WHERE account_id = ? AND entity_type = 'variant' AND sku = ? AND state = 'linked' LIMIT 1",
            [$accountId, $sku]
        );
    }

    /**
     * @param array<string, mixed> $account
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function upsertMapping(array $account, string $entityType, string $localId, ?string $remoteId, string $sku, string $state, string $hash = '', string $error = '', array $meta = []): array
    {
        $accountId = Arr::str($account, 'id');
        $existing = $this->mapping($accountId, $entityType, $localId);
        $now = date('Y-m-d H:i:s');
        $values = [
            'remote_id' => $remoteId,
            'sku' => $sku,
            'state' => $state,
            'last_hash' => $hash,
            'last_error' => substr($error, 0, 512),
            'meta_json' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_SLASHES),
            'last_synced_at' => $state === 'linked' ? $now : ($existing['last_synced_at'] ?? null),
            'updated_at' => $now,
        ];
        if ($existing !== null) {
            $this->updateById('ext_channel_mappings', Arr::str($existing, 'id'), $values);
        } else {
            Database::table('ext_channel_mappings')->insert(array_merge($values, [
                'id' => Ids::new(),
                'account_id' => $accountId,
                'channel' => Arr::str($account, 'channel'),
                'store_id' => Arr::str($account, 'store_id'),
                'channel_id' => Arr::str($account, 'channel_id'),
                'entity_type' => $entityType,
                'local_id' => $localId,
                'created_at' => $now,
            ]));
        }
        $saved = $this->mapping($accountId, $entityType, $localId);
        if ($saved === null) {
            throw new \RuntimeException('Channel mapping could not be saved');
        }
        return $saved;
    }

    /** @return list<array<string, mixed>> */
    public function mappings(string $accountId, string $entityType = '', int $limit = 100, int $offset = 0): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        if ($entityType !== '') {
            return $this->rows(
                'SELECT * FROM ext_channel_mappings WHERE account_id = ? AND entity_type = ? ORDER BY updated_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
                [$accountId, $entityType]
            );
        }
        return $this->rows(
            'SELECT * FROM ext_channel_mappings WHERE account_id = ? ORDER BY updated_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$accountId]
        );
    }

    // -- job queue ------------------------------------------------------------

    /**
     * Enqueue is idempotent on the deterministic key: enqueueing the same
     * entity version twice returns the existing job instead of a second
     * remote call.
     *
     * @param array<string, mixed> $account
     * @param array<string, mixed> $payload
     * @return array{job: array<string, mixed>, created: bool}
     */
    public function enqueue(array $account, string $type, string $entityType, string $entityId, string $idempotencyKey, array $payload = []): array
    {
        // Dedupe only against live jobs: a terminal (done/dead) job with the
        // same key must not block a merchant re-queueing the same sync after
        // fixing the cause (e.g. mapping a category). Terminal keys get a
        // #rN suffix so each re-queue is its own idempotent job.
        for ($suffix = 0; $suffix < 100; $suffix++) {
            $candidate = $suffix === 0 ? $idempotencyKey : $idempotencyKey . '#r' . $suffix;
            $existing = $this->row('SELECT * FROM ext_channel_jobs WHERE idempotency_key = ? LIMIT 1', [$candidate]);
            if ($existing === null) {
                $idempotencyKey = $candidate;
                break;
            }
            if (!in_array(Arr::str($existing, 'status'), ['done', 'dead'], true)) {
                return ['job' => $existing, 'created' => false];
            }
            if ($suffix === 99) {
                return ['job' => $existing, 'created' => false];
            }
        }
        $now = date('Y-m-d H:i:s');
        try {
            Database::table('ext_channel_jobs')->insert([
                'id' => Ids::new(),
                'account_id' => Arr::str($account, 'id'),
                'channel' => Arr::str($account, 'channel'),
                'store_id' => Arr::str($account, 'store_id'),
                'channel_id' => Arr::str($account, 'channel_id'),
                'type' => $type,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'idempotency_key' => $idempotencyKey,
                'payload_json' => $payload === [] ? null : json_encode($payload, JSON_UNESCAPED_SLASHES),
                'status' => 'queued',
                'attempts' => 0,
                'last_error' => '',
                'next_run_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            $raced = $this->row('SELECT * FROM ext_channel_jobs WHERE idempotency_key = ? LIMIT 1', [$idempotencyKey]);
            if ($raced === null) {
                throw $exception;
            }
            return ['job' => $raced, 'created' => false];
        }
        $job = $this->row('SELECT * FROM ext_channel_jobs WHERE idempotency_key = ? LIMIT 1', [$idempotencyKey]);
        if ($job === null) {
            throw new \RuntimeException('Sync job could not be queued');
        }
        return ['job' => $job, 'created' => true];
    }

    /**
     * Due jobs for ONE account (bulkhead): a backed-off or circuit-open
     * account never starves the others.
     *
     * @return list<array<string, mixed>>
     */
    public function dueJobs(string $accountId, int $limit): array
    {
        // Reclaim jobs orphaned by a dead worker (running > 15 minutes).
        Database::execute(
            "UPDATE ext_channel_jobs SET status = 'queued', next_run_at = ? WHERE account_id = ? AND status = 'running' AND updated_at < ?",
            [date('Y-m-d H:i:s'), $accountId, date('Y-m-d H:i:s', time() - 900)]
        );
        $limit = max(1, min(200, $limit));
        return $this->rows(
            "SELECT * FROM ext_channel_jobs WHERE account_id = ? AND status = 'queued' AND (next_run_at IS NULL OR next_run_at <= ?) ORDER BY created_at ASC, id ASC LIMIT " . $limit,
            [$accountId, date('Y-m-d H:i:s')]
        );
    }

    /** @return list<array<string, mixed>> */
    public function jobs(string $accountId, string $status = '', int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        if ($status !== '') {
            return $this->rows(
                'SELECT * FROM ext_channel_jobs WHERE account_id = ? AND status = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
                [$accountId, $status]
            );
        }
        return $this->rows(
            'SELECT * FROM ext_channel_jobs WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$accountId]
        );
    }

    /** Claim a job; returns false when another worker already took it. */
    public function claimJob(string $jobId): bool
    {
        $stmt = Database::connection()->prepare(
            "UPDATE ext_channel_jobs SET status = 'running', updated_at = ? WHERE id = ? AND status = 'queued'"
        );
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $stmt->execute([date('Y-m-d H:i:s'), $jobId]);
        return $stmt->rowCount() === 1;
    }

    public function completeJob(string $jobId): void
    {
        $this->updateById('ext_channel_jobs', $jobId, [
            'status' => 'done',
            'last_error' => '',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Record a failed attempt with exponential backoff; after
     * MAX_JOB_ATTEMPTS the job is dead (admin-visible, retryable).
     * Rate-limit failures pass an explicit delay (Retry-After) and do
     * not burn an attempt.
     */
    /** @param array<string, mixed> $job */
    public function failJob(array $job, string $error, ?int $retryAfterSeconds = null): string
    {
        $attempts = Arr::int($job, 'attempts') + ($retryAfterSeconds === null ? 1 : 0);
        if ($retryAfterSeconds === null && $attempts >= self::MAX_JOB_ATTEMPTS) {
            $this->updateById('ext_channel_jobs', Arr::str($job, 'id'), [
                'status' => 'dead',
                'attempts' => $attempts,
                'last_error' => substr($error, 0, 512),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return 'dead';
        }
        $delay = $retryAfterSeconds ?? min(3600, 30 * (2 ** max(0, $attempts - 1)));
        $this->updateById('ext_channel_jobs', Arr::str($job, 'id'), [
            'status' => 'queued',
            'attempts' => $attempts,
            'last_error' => substr($error, 0, 512),
            'next_run_at' => date('Y-m-d H:i:s', time() + max(1, $delay)),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return 'queued';
    }

    public function retryJob(string $accountId, string $jobId): bool
    {
        $stmt = Database::connection()->prepare(
            "UPDATE ext_channel_jobs SET status = 'queued', attempts = 0, next_run_at = ?, updated_at = ? WHERE id = ? AND account_id = ? AND status IN ('dead', 'failed')"
        );
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        $stmt->execute([$now, $now, $jobId, $accountId]);
        return $stmt->rowCount() === 1;
    }

    // -- circuit breaker / health ---------------------------------------------

    /** @param array<string, mixed> $account */
    public function circuitOpen(array $account): bool
    {
        $until = Arr::str($account, 'circuit_open_until');
        return $until !== '' && strtotime($until) !== false && strtotime($until) > time();
    }

    public function openCircuit(string $accountId, int $seconds, string $error): void
    {
        $this->updateAccount($accountId, [
            'circuit_open_until' => date('Y-m-d H:i:s', time() + max(5, $seconds)),
            'last_error' => substr($error, 0, 512),
        ]);
    }

    public function recordFailure(string $accountId, string $error, bool $authFailure = false): void
    {
        $account = $this->row('SELECT * FROM ext_channel_accounts WHERE id = ? LIMIT 1', [$accountId]);
        $failures = ($account === null ? 0 : Arr::int($account, 'consecutive_failures')) + 1;
        $values = [
            'consecutive_failures' => $failures,
            'last_error' => substr($error, 0, 512),
        ];
        if ($authFailure) {
            // Expired/revoked token: pause the account until the merchant
            // reconnects; queued jobs are kept, not dropped.
            $values['status'] = 'error';
            $values['circuit_open_until'] = date('Y-m-d H:i:s', time() + 3600);
        } elseif ($failures >= 5) {
            $values['circuit_open_until'] = date('Y-m-d H:i:s', time() + 300);
        }
        $this->updateAccount($accountId, $values);
    }

    public function recordSuccess(string $accountId): void
    {
        $this->updateAccount($accountId, [
            'consecutive_failures' => 0,
            'circuit_open_until' => null,
            'last_error' => '',
            'status' => 'connected',
            'last_sync_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // -- sync log ---------------------------------------------------------------

    /** @param array<string, mixed> $account */
    public function log(array $account, string $direction, string $entityType, string $entityId, string $remoteId, string $action, string $status, string $message): void
    {
        Database::table('ext_channel_sync_log')->insert([
            'id' => Ids::new(),
            'account_id' => Arr::str($account, 'id'),
            'channel' => Arr::str($account, 'channel'),
            'store_id' => Arr::str($account, 'store_id'),
            'channel_id' => Arr::str($account, 'channel_id'),
            'direction' => $direction,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'remote_id' => substr($remoteId, 0, 191),
            'action' => substr($action, 0, 48),
            'status' => $status,
            'message' => substr($message, 0, 512),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function logs(string $accountId, string $status = '', int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        if ($status !== '') {
            return $this->rows(
                'SELECT * FROM ext_channel_sync_log WHERE account_id = ? AND status = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
                [$accountId, $status]
            );
        }
        return $this->rows(
            'SELECT * FROM ext_channel_sync_log WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$accountId]
        );
    }

    // -- webhook + order-import dedupe -------------------------------------------

    /**
     * Record a webhook delivery; false means this webhook id was already
     * processed (replay) and the caller must not re-apply it.
     *
     * @param array<string, mixed> $account
     */
    public function recordWebhook(array $account, string $topic, string $webhookId, string $payloadHash): bool
    {
        try {
            Database::table('ext_channel_webhook_events')->insert([
                'id' => Ids::new(),
                'account_id' => Arr::str($account, 'id'),
                'channel' => Arr::str($account, 'channel'),
                'store_id' => Arr::str($account, 'store_id'),
                'channel_id' => Arr::str($account, 'channel_id'),
                'topic' => substr($topic, 0, 64),
                'webhook_id' => substr($webhookId, 0, 128),
                'shop_domain' => Arr::str($account, 'shop_domain'),
                'payload_hash' => $payloadHash,
                'status' => 'processed',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    public function orderImport(string $accountId, string $remoteOrderId): ?array
    {
        return $this->row(
            'SELECT * FROM ext_channel_order_imports WHERE account_id = ? AND remote_order_id = ? LIMIT 1',
            [$accountId, $remoteOrderId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function orderImports(string $accountId, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        return $this->rows(
            'SELECT * FROM ext_channel_order_imports WHERE account_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$accountId]
        );
    }

    // -- counts for health --------------------------------------------------------

    /** @return array<string, int> */
    public function counts(string $table, string $accountId, string $column): array
    {
        $allowed = [
            'ext_channel_jobs' => 'status',
            'ext_channel_mappings' => 'state',
            'ext_channel_order_imports' => 'state',
            'ext_channel_sync_log' => 'status',
        ];
        if (($allowed[$table] ?? '') !== $column) {
            throw new \InvalidArgumentException('Unsupported count query');
        }
        $counts = [];
        foreach ($this->rows('SELECT ' . $column . ' AS k, COUNT(*) AS total FROM ' . $table . ' WHERE account_id = ? GROUP BY ' . $column, [$accountId]) as $row) {
            $counts[Arr::str($row, 'k')] = Arr::int($row, 'total');
        }
        return $counts;
    }

    // -- raw helpers ----------------------------------------------------------------

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = []): array
    {
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $out[] = Arr::row($row);
            }
        }
        return $out;
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function row(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    /** @param array<string, mixed> $values */
    private function updateById(string $table, string $id, array $values): void
    {
        $sets = [];
        $params = [];
        foreach ($values as $column => $value) {
            $sets[] = $column . ' = ?';
            $params[] = $value;
        }
        $params[] = $id;
        Database::execute('UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }
}
