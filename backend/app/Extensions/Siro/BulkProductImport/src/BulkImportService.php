<?php

declare(strict_types=1);

namespace App\Extensions\Siro\BulkProductImport;

use App\Repositories\InventoryRepository;
use App\Repositories\ProductRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Str;

/**
 * Bulk product import scoped by store/channel/locale/currency.
 *
 * Flow: preview (headers + suggested column mapping, no writes) ->
 * validate (full dry-run, per-row/per-column errors, no writes at all)
 * -> job (rows stored server-side, processed in batches by repeated
 * admin calls so progress is real and a closed browser can resume from
 * history). Rows upsert by SKU; a row that already matches the catalog
 * is skipped, so re-running the same file never duplicates a product.
 * Good rows import even when sibling rows fail; every failure lands in
 * the job's downloadable error report.
 *
 * Prices are human amounts in the scope currency ("1.299.000" VND,
 * "19.99" USD) parsed to integer minor units by BulkImportValues.
 * Image URLs are validated and stored, never fetched server-side.
 */
final class BulkImportService
{
    /** @var list<string> */
    public const MODES = ['upsert', 'create_only', 'update_only'];

    public const BATCH_SIZE = 200;
    private const MAX_BATCH_SIZE = 1000;
    private const MAX_STORED_ERRORS = 1000;
    private const LOCK_TTL_SECONDS = 120;
    private const MAX_STOCK = 1000000;
    private const MAX_WEIGHT_G = 10000000;

    /** Job columns for list views (never the stored sheet rows). */
    private const JOB_LIST_COLUMNS = 'id, store_id, channel_id, locale, currency, filename, format, fingerprint, '
        . 'status, mode, total_rows, processed_rows, created_count, updated_count, skipped_count, '
        . 'failed_count, error_count, actor, failure_message, created_at, updated_at, completed_at';

    /** @var list<list<string>> template header + example rows */
    private const TEMPLATE = [
        ['sku', 'name', 'price', 'compare_at_price', 'stock', 'description', 'category', 'brand', 'image_url', 'status', 'tags', 'weight_g', 'attributes'],
        ['AO-THUN-001', 'Áo thun cotton', '199000', '249000', '120', 'Áo thun cotton thoáng mát', 'thoi-trang', '', 'https://cdn.example.com/ao-thun.jpg', 'active', 'cotton, basic', '180', 'color=Trắng; size=M'],
        ['MUG-002', 'Ceramic mug 350ml', '129000', '', '40', 'Hand-glazed stoneware mug', 'home-living', '', '', 'draft', 'kitchen', '320', 'material=Ceramic'],
    ];

    public function __construct(
        private readonly BulkImportReader $reader = new BulkImportReader(),
        private readonly ProductRepository $products = new ProductRepository(),
        private readonly InventoryRepository $inventory = new InventoryRepository(),
    ) {
    }

    // -- preview / dry-run -------------------------------------------------------

    /**
     * Parse a file and suggest a column mapping. Writes nothing.
     *
     * @return array<string, mixed>
     */
    public function preview(CommerceScope $scope, string $filename, string $bytes): array
    {
        $parsed = $this->reader->parse($filename, $bytes);
        $suggested = [];
        $claimed = [];
        foreach ($parsed['headers'] as $index => $header) {
            $field = BulkImportValues::suggestField($header);
            if ($field !== null && isset($claimed[$field])) {
                $field = null;
            }
            if ($field !== null) {
                $claimed[$field] = true;
            }
            $suggested[(string) $index] = $field;
        }
        $fingerprint = hash('sha256', $bytes);
        return [
            'format' => $parsed['format'],
            'filename' => $filename,
            'headers' => $parsed['headers'],
            'sample_rows' => array_map(
                static fn (array $row): array => array_map(
                    static fn (string $cell): string => mb_strlen($cell) > 200 ? mb_substr($cell, 0, 200) . '…' : $cell,
                    $row['cells'],
                ),
                array_slice($parsed['rows'], 0, 5),
            ),
            'total_rows' => count($parsed['rows']),
            'suggested_mapping' => $suggested,
            'fields' => BulkImportValues::FIELDS,
            'fingerprint' => $fingerprint,
            'previous_job' => $this->previousJob($scope, $fingerprint),
            'limits' => $this->limits(),
        ];
    }

    /**
     * Dry-run: validate every row against the mapping, settings and the
     * live catalog. Writes nothing — no products, no job history.
     *
     * @param array<string, mixed> $mapping column index => field|null
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function validate(CommerceScope $scope, string $filename, string $bytes, array $mapping, array $settings): array
    {
        $parsed = $this->reader->parse($filename, $bytes);
        $fieldByColumn = $this->normalizeMapping($mapping, count($parsed['headers']));
        $options = $this->normalizeSettings($settings);
        $report = $this->evaluate($scope, $parsed['rows'], $fieldByColumn, $options);
        return $report + [
            'format' => $parsed['format'],
            'total_rows' => count($parsed['rows']),
            'fingerprint' => hash('sha256', $bytes),
            'dry_run' => true,
        ];
    }

    // -- jobs --------------------------------------------------------------------

    /**
     * Create an import job with its rows stored server-side, ready for
     * batched processing. The file is re-parsed and the mapping/settings
     * re-validated here; row-level problems surface during processing.
     *
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function createJob(CommerceScope $scope, string $actor, string $filename, string $bytes, array $mapping, array $settings): array
    {
        $parsed = $this->reader->parse($filename, $bytes);
        if ($parsed['rows'] === []) {
            throw new \InvalidArgumentException('The file has no data rows to import');
        }
        $fieldByColumn = $this->normalizeMapping($mapping, count($parsed['headers']));
        $options = $this->normalizeSettings($settings);
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        $stmt = Database::connection()->prepare(
            'INSERT INTO ext_bulk_import_jobs (id, store_id, channel_id, locale, currency, filename, format, '
            . 'fingerprint, status, mode, headers_json, mapping_json, settings_json, rows_json, errors_json, '
            . 'total_rows, processed_rows, created_count, updated_count, skipped_count, failed_count, error_count, '
            . 'actor, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, 0, 0, ?, ?, ?)'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Import job could not be created');
        }
        $stmt->execute([
            $id, $scope->storeId, $scope->channelId, $scope->locale, $scope->currency,
            mb_substr($filename, 0, 255), $parsed['format'], hash('sha256', $bytes),
            'queued', $options['mode'],
            $this->encode($parsed['headers']),
            $this->encode($fieldByColumn),
            $this->encode($options),
            $this->encode($parsed['rows']),
            '[]',
            count($parsed['rows']),
            mb_substr($actor, 0, 191), $now, $now,
        ]);
        return $this->job($scope, $id) ?? throw new \RuntimeException('Import job could not be loaded');
    }

    /**
     * Process the next batch of a job. A short-lived lock makes
     * concurrent processors safe: the loser gets a conflict and can poll
     * progress instead. A crashed processor's lock expires so the job
     * can always be resumed from history.
     *
     * @return array<string, mixed>
     */
    public function processJob(CommerceScope $scope, string $jobId, int $batchSize = self::BATCH_SIZE): array
    {
        $batchSize = max(1, min(self::MAX_BATCH_SIZE, $batchSize));
        $token = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        $staleBefore = date('Y-m-d H:i:s', time() - self::LOCK_TTL_SECONDS);
        $claim = Database::connection()->prepare(
            'UPDATE ext_bulk_import_jobs SET status = ?, lock_token = ?, locked_at = ?, updated_at = ? '
            . 'WHERE id = ? AND store_id = ? AND channel_id = ? '
            . 'AND status IN (?, ?, ?) AND (lock_token IS NULL OR locked_at IS NULL OR locked_at < ?)'
        );
        if (!$claim instanceof \PDOStatement) {
            throw new \RuntimeException('Import job could not be claimed');
        }
        $claim->execute([
            'running', $token, $now, $now, $jobId, $scope->storeId, $scope->channelId,
            'queued', 'running', 'failed', $staleBefore,
        ]);
        if ($claim->rowCount() !== 1) {
            $existing = $this->jobRow($scope, $jobId);
            if ($existing === null) {
                throw new \InvalidArgumentException('Import job not found');
            }
            $status = Arr::str($existing, 'status');
            if (in_array($status, ['completed', 'completed_with_errors', 'cancelled'], true)) {
                return $this->presentJob($existing);
            }
            throw new BulkImportConflictException('Import job is already being processed');
        }

        try {
            $row = $this->jobRow($scope, $jobId);
            if ($row === null) {
                throw new \InvalidArgumentException('Import job not found');
            }
            $jobScope = new CommerceScope(
                Arr::str($row, 'store_id'),
                Arr::str($row, 'channel_id'),
                Arr::str($row, 'locale', 'en'),
                Arr::str($row, 'currency', 'USD'),
            );
            /** @var list<array{row: int, cells: list<string>, extra_cells: int}> $rows */
            $rows = $this->decodeList(Arr::str($row, 'rows_json'));
            /** @var array<int, string|null> $fieldByColumn */
            $fieldByColumn = [];
            foreach ($this->decodeMap(Arr::str($row, 'mapping_json')) as $column => $field) {
                $fieldByColumn[(int) $column] = is_string($field) ? $field : null;
            }
            $options = $this->normalizeSettings($this->decodeMap(Arr::str($row, 'settings_json')));
            $cursor = Arr::int($row, 'processed_rows');
            $batch = array_slice($rows, $cursor, $batchSize);
            [$seenSkus, $seenSlugs] = $this->seenKeysBefore($rows, $cursor, $fieldByColumn);

            $created = Arr::int($row, 'created_count');
            $updated = Arr::int($row, 'updated_count');
            $skipped = Arr::int($row, 'skipped_count');
            $failed = Arr::int($row, 'failed_count');
            $errorCount = Arr::int($row, 'error_count');
            /** @var list<array<string, mixed>> $errors */
            $errors = $this->decodeList(Arr::str($row, 'errors_json'));
            $actor = Arr::str($row, 'actor', 'admin');

            foreach ($batch as $entry) {
                $result = $this->applyRow($jobScope, $entry, $fieldByColumn, $options, $actor, $jobId, $seenSkus, $seenSlugs);
                match ($result['outcome']) {
                    'created' => $created++,
                    'updated' => $updated++,
                    'skipped' => $skipped++,
                    default => $failed++,
                };
                foreach ($result['issues'] as $issue) {
                    if ($issue['level'] === 'error') {
                        $errorCount++;
                    }
                    if (count($errors) < self::MAX_STORED_ERRORS) {
                        $errors[] = $issue + ['cells' => $entry['cells']];
                    }
                }
                $cursor++;
            }

            $done = $cursor >= count($rows);
            $status = $done ? ($failed > 0 ? 'completed_with_errors' : 'completed') : 'running';
            $update = Database::connection()->prepare(
                'UPDATE ext_bulk_import_jobs SET status = CASE WHEN status = \'cancelled\' THEN \'cancelled\' ELSE ? END, '
                . 'processed_rows = ?, created_count = ?, '
                . 'updated_count = ?, skipped_count = ?, failed_count = ?, error_count = ?, errors_json = ?, '
                . 'lock_token = NULL, locked_at = NULL, failure_message = NULL, completed_at = ?, updated_at = ? '
                . 'WHERE id = ? AND lock_token = ?'
            );
            if (!$update instanceof \PDOStatement) {
                throw new \RuntimeException('Import job progress could not be saved');
            }
            $update->execute([
                $status, $cursor, $created, $updated, $skipped, $failed, $errorCount,
                $this->encode($errors), $done ? date('Y-m-d H:i:s') : null, date('Y-m-d H:i:s'),
                $jobId, $token,
            ]);
            if ($update->rowCount() !== 1) {
                throw new BulkImportConflictException('Import job progress was superseded by another processor');
            }
        } catch (BulkImportConflictException | \InvalidArgumentException $exception) {
            $this->releaseLock($jobId, $token);
            throw $exception;
        } catch (\Throwable $exception) {
            $fail = Database::connection()->prepare(
                'UPDATE ext_bulk_import_jobs SET status = ?, failure_message = ?, lock_token = NULL, '
                . 'locked_at = NULL, updated_at = ? WHERE id = ? AND lock_token = ?'
            );
            if ($fail instanceof \PDOStatement) {
                $fail->execute(['failed', mb_substr($exception->getMessage(), 0, 500), date('Y-m-d H:i:s'), $jobId, $token]);
            }
            throw new \RuntimeException('Import batch failed: ' . $exception->getMessage(), 0, $exception);
        }
        return $this->job($scope, $jobId) ?? throw new \RuntimeException('Import job could not be loaded');
    }

    /**
     * @return array{jobs: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function jobs(CommerceScope $scope, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $count = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_bulk_import_jobs WHERE store_id = ? AND channel_id = ?'
        );
        if (!$count instanceof \PDOStatement) {
            throw new \RuntimeException('Import jobs could not be loaded');
        }
        $count->execute([$scope->storeId, $scope->channelId]);
        $total = (int) $count->fetchColumn();
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::JOB_LIST_COLUMNS . ' FROM ext_bulk_import_jobs WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Import jobs could not be loaded');
        }
        $stmt->bindValue(1, $scope->storeId);
        $stmt->bindValue(2, $scope->channelId);
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(4, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        $jobs = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $jobs[] = $this->presentJob($row);
            }
        }
        return ['jobs' => $jobs, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /** @return array<string, mixed>|null */
    public function job(CommerceScope $scope, string $jobId): ?array
    {
        $row = $this->jobRow($scope, $jobId);
        return $row === null ? null : $this->presentJob($row, true);
    }

    /** @return array<string, mixed> */
    public function cancelJob(CommerceScope $scope, string $jobId): array
    {
        // Keep any in-flight processor's lock token: its final progress
        // update still lands (preserving the cancelled status) instead
        // of failing and leaving stale counters behind.
        $stmt = Database::connection()->prepare(
            'UPDATE ext_bulk_import_jobs SET status = ?, '
            . 'completed_at = ?, updated_at = ? WHERE id = ? AND store_id = ? AND channel_id = ? '
            . 'AND status IN (?, ?, ?)'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Import job could not be cancelled');
        }
        $now = date('Y-m-d H:i:s');
        $stmt->execute(['cancelled', $now, $now, $jobId, $scope->storeId, $scope->channelId, 'queued', 'running', 'failed']);
        $job = $this->job($scope, $jobId);
        if ($job === null) {
            throw new \InvalidArgumentException('Import job not found');
        }
        return $job;
    }

    /** @return array{id: string, deleted: bool} */
    public function deleteJob(CommerceScope $scope, string $jobId): array
    {
        $row = $this->jobRow($scope, $jobId);
        if ($row === null) {
            throw new \InvalidArgumentException('Import job not found');
        }
        if (in_array(Arr::str($row, 'status'), ['queued', 'running'], true)) {
            throw new \InvalidArgumentException('Cancel the import job before deleting it');
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_bulk_import_jobs WHERE id = ? AND store_id = ? AND channel_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Import job could not be deleted');
        }
        $stmt->execute([$jobId, $scope->storeId, $scope->channelId]);
        return ['id' => $jobId, 'deleted' => $stmt->rowCount() === 1];
    }

    /**
     * Downloadable per-row error/warning report for a job, with the
     * original cells and spreadsheet formula-injection escaping.
     */
    public function errorReportCsv(CommerceScope $scope, string $jobId): string
    {
        $row = $this->jobRow($scope, $jobId);
        if ($row === null) {
            throw new \InvalidArgumentException('Import job not found');
        }
        /** @var list<string> $headers */
        $headers = $this->decodeList(Arr::str($row, 'headers_json'));
        /** @var list<array<string, mixed>> $issues */
        $issues = $this->decodeList(Arr::str($row, 'errors_json'));
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to build the error report');
        }
        fwrite($stream, "\xEF\xBB\xBF");
        // Every written cell is escaped, not just the original row
        // cells: file headers, SKUs, field names and messages (which
        // echo cell values) are all attacker-controlled.
        $escapeRow = static function (array $line): array {
            $escaped = [];
            foreach ($line as $cell) {
                $escaped[] = BulkImportValues::csvCell(is_string($cell) ? $cell : '');
            }
            return $escaped;
        };
        fputcsv($stream, $escapeRow(array_merge(['row', 'sku', 'level', 'field', 'message'], $headers)), ',', '"', '');
        foreach ($issues as $issue) {
            $cells = is_array($issue['cells'] ?? null) ? $issue['cells'] : [];
            $line = [
                (string) Arr::int($issue, 'row'),
                Arr::str($issue, 'sku'),
                Arr::str($issue, 'level'),
                Arr::str($issue, 'field'),
                Arr::str($issue, 'message'),
            ];
            foreach ($headers as $index => $header) {
                $value = $cells[$index] ?? '';
                $line[] = is_string($value) ? $value : '';
            }
            fputcsv($stream, $escapeRow($line), ',', '"', '');
        }
        if (Arr::int($row, 'error_count') > count($issues)) {
            fputcsv($stream, ['', '', 'error', '', 'Report truncated: only the first '
                . self::MAX_STORED_ERRORS . ' issues are stored; fix these and re-run the file.'], ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return is_string($csv) ? $csv : '';
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM ext_bulk_import_jobs '
            . 'WHERE store_id = ? AND channel_id = ? GROUP BY status'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Bulk import status could not be loaded');
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $byStatus = [];
        $total = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $byStatus[Arr::str($row, 'status')] = Arr::int($row, 'total');
                $total += Arr::int($row, 'total');
            }
        }
        $latest = $this->jobs($scope, 1, 0)['jobs'][0] ?? null;
        return [
            'jobs_total' => $total,
            'jobs_by_status' => $byStatus,
            'latest_job' => $latest,
            'fields' => BulkImportValues::FIELDS,
            'modes' => self::MODES,
            'limits' => $this->limits(),
            'currency' => $scope->currency,
            'locale' => $scope->locale,
        ];
    }

    /** @return array{max_file_bytes: int, max_rows: int, max_columns: int, batch_size: int, formats: list<string>} */
    public function limits(): array
    {
        return [
            'max_file_bytes' => BulkImportReader::MAX_BYTES,
            'max_rows' => BulkImportReader::MAX_ROWS,
            'max_columns' => BulkImportReader::MAX_COLUMNS,
            'batch_size' => self::BATCH_SIZE,
            'formats' => ['csv', 'xlsx'],
        ];
    }

    public function templateCsv(): string
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to build the template');
        }
        fwrite($stream, "\xEF\xBB\xBF");
        foreach (self::TEMPLATE as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return is_string($csv) ? $csv : '';
    }

    public function templateXlsx(): string
    {
        return $this->reader->buildXlsx(self::TEMPLATE);
    }

    // -- mapping / settings --------------------------------------------------------

    /**
     * @param array<string, mixed> $mapping column index => field|null
     * @return array<int, string|null> column index => field|null
     */
    private function normalizeMapping(array $mapping, int $columnCount): array
    {
        $normalized = [];
        $claimed = [];
        foreach ($mapping as $index => $field) {
            if (!is_numeric($index) || (int) $index < 0 || (int) $index >= $columnCount) {
                throw new \InvalidArgumentException('Mapping references a column outside the file');
            }
            if ($field === null || $field === '') {
                $normalized[(int) $index] = null;
                continue;
            }
            if (!is_string($field) || !in_array($field, BulkImportValues::FIELDS, true)) {
                throw new \InvalidArgumentException('Mapping contains an unknown field: ' . (is_string($field) ? $field : gettype($field)));
            }
            if (isset($claimed[$field])) {
                throw new \InvalidArgumentException('Field is mapped more than once: ' . $field);
            }
            $claimed[$field] = true;
            $normalized[(int) $index] = $field;
        }
        if (!isset($claimed['sku'])) {
            throw new \InvalidArgumentException('Map a column to sku before importing');
        }
        return $normalized;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{mode: string, create_missing_categories: bool, default_status: string}
     */
    private function normalizeSettings(array $settings): array
    {
        $mode = is_string($settings['mode'] ?? null) ? strtolower(trim($settings['mode'])) : 'upsert';
        if (!in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('mode must be one of ' . implode(', ', self::MODES));
        }
        $defaultStatus = is_string($settings['default_status'] ?? null)
            ? BulkImportValues::parseStatus($settings['default_status'])
            : 'draft';
        if ($defaultStatus === null || $defaultStatus === 'archived') {
            throw new \InvalidArgumentException('default_status must be draft or active');
        }
        return [
            'mode' => $mode,
            'create_missing_categories' => $this->boolSetting($settings['create_missing_categories'] ?? false),
            'default_status' => $defaultStatus,
        ];
    }

    private function boolSetting(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    // -- row evaluation (shared by dry-run and processing) -------------------------

    /**
     * @param list<array{row: int, cells: list<string>, extra_cells: int}> $rows
     * @param array<int, string|null> $fieldByColumn
     * @param array{mode: string, create_missing_categories: bool, default_status: string} $options
     * @return array<string, mixed>
     */
    private function evaluate(CommerceScope $scope, array $rows, array $fieldByColumn, array $options): array
    {
        $created = $updated = $skipped = $failed = 0;
        $issues = [];
        $seenSkus = [];
        $seenSlugs = [];
        foreach ($rows as $entry) {
            $result = $this->applyRow($scope, $entry, $fieldByColumn, $options, 'dry-run', '', $seenSkus, $seenSlugs, true);
            match ($result['outcome']) {
                'created' => $created++,
                'updated' => $updated++,
                'skipped' => $skipped++,
                default => $failed++,
            };
            foreach ($result['issues'] as $issue) {
                if (count($issues) < self::MAX_STORED_ERRORS) {
                    $issues[] = $issue;
                }
            }
        }
        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'failed' => $failed,
            'issues' => $issues,
            'issues_truncated' => count($issues) >= self::MAX_STORED_ERRORS,
        ];
    }

    /**
     * Validate one row and, unless $dryRun, apply it atomically.
     * $seenSkus/$seenSlugs track SKUs and explicit slugs already met
     * in this file (by reference), so duplicates fail identically in
     * the dry-run and in every import batch.
     *
     * @param array{row: int, cells: list<string>, extra_cells: int} $entry
     * @param array<int, string|null> $fieldByColumn
     * @param array{mode: string, create_missing_categories: bool, default_status: string} $options
     * @param array<string, int> $seenSkus sku => first row number
     * @param array<string, int> $seenSlugs explicit slug => first row number
     * @return array{outcome: string, issues: list<array{row: int, sku: string, level: string, field: string, message: string}>}
     */
    private function applyRow(
        CommerceScope $scope,
        array $entry,
        array $fieldByColumn,
        array $options,
        string $actor,
        string $jobId,
        array &$seenSkus,
        array &$seenSlugs,
        bool $dryRun = false,
    ): array {
        $rowNumber = $entry['row'];
        $values = [];
        foreach ($fieldByColumn as $index => $field) {
            if ($field !== null) {
                $values[$field] = trim($entry['cells'][(int) $index] ?? '');
            }
        }
        $sku = strtoupper(trim($values['sku'] ?? ''));
        $issues = [];
        $error = static function (string $field, string $message) use (&$issues, $rowNumber, $sku): void {
            $issues[] = ['row' => $rowNumber, 'sku' => $sku, 'level' => 'error', 'field' => $field, 'message' => $message];
        };
        $warning = static function (string $field, string $message) use (&$issues, $rowNumber, $sku): void {
            $issues[] = ['row' => $rowNumber, 'sku' => $sku, 'level' => 'warning', 'field' => $field, 'message' => $message];
        };

        if ($entry['extra_cells'] > 0) {
            $error('', 'Row has more cells than the header row');
        }
        foreach ($values as $field => $value) {
            if (mb_strlen($value) > BulkImportReader::MAX_CELL_CHARS) {
                $error($field, $field . ' exceeds ' . BulkImportReader::MAX_CELL_CHARS . ' characters');
            }
        }
        if ($sku === '') {
            $error('sku', 'sku is required');
            return ['outcome' => 'failed', 'issues' => $issues];
        }
        if (preg_match('/^[A-Z0-9][A-Z0-9._-]{0,63}$/', $sku) !== 1) {
            $error('sku', 'sku must be 1-64 characters of letters, digits, dot, dash or underscore');
        }
        if (isset($seenSkus[$sku])) {
            $error('sku', 'sku is duplicated in this file (first seen on row ' . $seenSkus[$sku] . ')');
            return ['outcome' => 'failed', 'issues' => $issues];
        }
        $seenSkus[$sku] = $rowNumber;

        $parsed = $this->parseRowValues($scope, $values, $error, $warning);
        if (($parsed['slug_explicit'] ?? false) === true && is_string($parsed['slug'] ?? null)) {
            // Explicit slugs are claimed on sight (like SKUs): a second
            // row asking for the same slug is a row error in the
            // dry-run and the import alike, never a silent suffix.
            if (isset($seenSlugs[$parsed['slug']])) {
                $error('slug', 'slug is duplicated in this file (first seen on row '
                    . $seenSlugs[$parsed['slug']] . '): ' . $parsed['slug']);
            } else {
                $seenSlugs[$parsed['slug']] = $rowNumber;
            }
        }
        if ($this->hasErrors($issues)) {
            return ['outcome' => 'failed', 'issues' => $issues];
        }

        $variant = $this->variantBySku($sku);
        $existing = null;
        if ($variant !== null) {
            $productId = Arr::str($variant, 'product_id');
            $existing = $productId === '' ? null : $this->products->findInScope($productId, $scope);
            if ($existing === null) {
                $error('sku', 'sku already belongs to another store/channel/locale/currency scope');
                return ['outcome' => 'failed', 'issues' => $issues];
            }
            $variantCurrency = strtoupper(Arr::str($variant, 'currency', $scope->currency));
            if ($variantCurrency !== '' && $variantCurrency !== $scope->currency) {
                $error('price', 'existing variant currency ' . $variantCurrency . ' does not match the import scope currency ' . $scope->currency);
                return ['outcome' => 'failed', 'issues' => $issues];
            }
        }

        if ($existing !== null && $options['mode'] === 'create_only') {
            $warning('sku', 'skipped: sku already exists and mode is create_only');
            return ['outcome' => 'skipped', 'issues' => $issues];
        }
        if ($existing === null && $options['mode'] === 'update_only') {
            $warning('sku', 'skipped: sku does not exist and mode is update_only');
            return ['outcome' => 'skipped', 'issues' => $issues];
        }

        // Category / brand resolution (creation only on a real run; a
        // dry-run reports that they would be created).
        $categoryId = null;
        $categoryClear = false;
        $taxonomyWouldChange = false;
        if (array_key_exists('category', $parsed)) {
            if ($parsed['category'] === '-') {
                $categoryClear = true;
            } elseif (is_string($parsed['category']) && $parsed['category'] !== '') {
                $resolved = $this->resolveCategory($parsed['category'], $options['create_missing_categories'], !$dryRun);
                $categoryId = $resolved['id'];
                // Archived / too-deep / invalid paths are row errors in
                // both passes — never a silent category_id = NULL, and
                // never a dry-run "will be created" the import cannot
                // honour.
                if ($resolved['status'] === 'would_create') {
                    $warning('category', 'category will be created: ' . $parsed['category']);
                    $taxonomyWouldChange = true;
                } elseif ($resolved['status'] === 'archived') {
                    $error('category', 'category is archived: ' . $resolved['segment']);
                } elseif ($resolved['status'] === 'too_deep') {
                    $error('category', 'category path has more than 5 levels: ' . $parsed['category']);
                } elseif ($resolved['status'] === 'invalid') {
                    $error('category', 'category is invalid: ' . $parsed['category']);
                } elseif ($resolved['status'] !== 'ok') {
                    $error('category', 'category not found: ' . $parsed['category']);
                }
            }
        }
        $brandId = null;
        $brandClear = false;
        if (array_key_exists('brand', $parsed)) {
            if ($parsed['brand'] === '-') {
                $brandClear = true;
            } elseif (is_string($parsed['brand']) && $parsed['brand'] !== '') {
                $resolvedBrand = $this->resolveBrand($parsed['brand'], $options['create_missing_categories'], !$dryRun);
                $brandId = $resolvedBrand['id'];
                if ($resolvedBrand['status'] === 'would_create') {
                    $warning('brand', 'brand will be created: ' . $parsed['brand']);
                    $taxonomyWouldChange = true;
                } elseif ($resolvedBrand['status'] === 'archived') {
                    $error('brand', 'brand is archived: ' . $parsed['brand']);
                } elseif ($resolvedBrand['status'] !== 'ok') {
                    $error('brand', 'brand not found: ' . $parsed['brand']);
                }
            }
        }
        if ($this->hasErrors($issues)) {
            return ['outcome' => 'failed', 'issues' => $issues];
        }

        if ($existing === null) {
            return $this->createProduct($scope, $sku, $parsed, $options, $categoryId, $brandId, $actor, $jobId, $rowNumber, $dryRun, $issues, $error);
        }
        return $this->updateProduct(
            $scope, $sku, $existing, $variant, $parsed, $categoryId, $categoryClear,
            $brandId, $brandClear, $actor, $jobId, $rowNumber, $dryRun, $issues, $error,
            $taxonomyWouldChange,
        );
    }

    /**
     * Parse and validate the mapped cells of one row. Absent fields stay
     * absent (partial-update semantics); "-" is the explicit clear token
     * for clearable fields.
     *
     * @param array<string, string> $values
     * @param callable(string, string): void $error
     * @param callable(string, string): void $warning
     * @return array<string, mixed>
     */
    private function parseRowValues(CommerceScope $scope, array $values, callable $error, callable $warning): array
    {
        $parsed = [];
        foreach ($values as $field => $value) {
            if ($field === 'sku' || $value === '') {
                continue;
            }
            try {
                switch ($field) {
                    case 'name':
                        if (mb_strlen($value) > 191) {
                            $error('name', 'name must be at most 191 characters');
                        } else {
                            $parsed['name'] = $value;
                        }
                        break;
                    case 'slug':
                        $slug = Str::slug($value);
                        if ($slug === '' || mb_strlen($slug) > 191) {
                            $error('slug', 'slug is invalid');
                        } else {
                            $parsed['slug'] = $slug;
                            $parsed['slug_explicit'] = true;
                        }
                        break;
                    case 'price':
                        $parsed['price_minor'] = BulkImportValues::parseMoney($value, $scope->currency, $scope->locale);
                        if ($parsed['price_minor'] === 0) {
                            $warning('price', 'price is zero');
                        }
                        break;
                    case 'compare_at_price':
                        if ($value === '-') {
                            $parsed['compare_clear'] = true;
                        } else {
                            $parsed['compare_price_minor'] = BulkImportValues::parseMoney($value, $scope->currency, $scope->locale);
                        }
                        break;
                    case 'stock':
                        $parsed['stock'] = BulkImportValues::parseCount($value, 'stock', self::MAX_STOCK);
                        break;
                    case 'description':
                        if ($value === '-') {
                            $parsed['description'] = '';
                        } elseif (mb_strlen($value) > BulkImportReader::MAX_CELL_CHARS) {
                            $error('description', 'description is too long');
                        } else {
                            $parsed['description'] = $value;
                        }
                        break;
                    case 'category':
                    case 'brand':
                        if (mb_strlen($value) > 191) {
                            $error($field, $field . ' must be at most 191 characters');
                        } else {
                            $parsed[$field] = $value;
                        }
                        break;
                    case 'image_url':
                        if ($value === '-') {
                            $parsed['images'] = [];
                        } else {
                            $urls = [];
                            foreach (explode('|', $value) as $url) {
                                $url = trim($url);
                                if ($url === '') {
                                    continue;
                                }
                                $validated = BulkImportValues::validateImageUrl($url);
                                if (str_starts_with(strtolower($validated), 'http://')) {
                                    $warning('image_url', 'image_url uses http instead of https');
                                }
                                if (!in_array($validated, $urls, true)) {
                                    $urls[] = $validated;
                                }
                            }
                            if (count($urls) > 10) {
                                $error('image_url', 'image_url must contain at most 10 URLs');
                            } else {
                                $parsed['images'] = $urls;
                            }
                        }
                        break;
                    case 'status':
                        $status = BulkImportValues::parseStatus($value);
                        if ($status === null) {
                            $error('status', 'status must be draft, active or archived');
                        } else {
                            $parsed['status'] = $status;
                        }
                        break;
                    case 'tags':
                        $parsed['tags'] = $value === '-' ? [] : BulkImportValues::parseTags($value);
                        break;
                    case 'weight_g':
                        $parsed['weight_g'] = BulkImportValues::parseCount($value, 'weight_g', self::MAX_WEIGHT_G);
                        break;
                    case 'attributes':
                        $parsed['attributes'] = $value === '-' ? [] : BulkImportValues::parseAttributes($value);
                        break;
                }
            } catch (\InvalidArgumentException $exception) {
                $error($field, $exception->getMessage());
            }
        }
        if (is_int($parsed['price_minor'] ?? null) && is_int($parsed['compare_price_minor'] ?? null)) {
            if ($parsed['compare_price_minor'] < $parsed['price_minor']) {
                $error('compare_at_price', 'compare_at_price must be greater than or equal to price');
            } elseif ($parsed['compare_price_minor'] === $parsed['price_minor']) {
                $warning('compare_at_price', 'compare_at_price equals price');
            }
        }
        return $parsed;
    }

    /** @param list<array<string, mixed>> $issues */
    private function hasErrors(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (($issue['level'] ?? '') === 'error') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array{mode: string, create_missing_categories: bool, default_status: string} $options
     * @param list<array{row: int, sku: string, level: string, field: string, message: string}> $issues
     * @param callable(string, string): void $error
     * @return array{outcome: string, issues: list<array{row: int, sku: string, level: string, field: string, message: string}>}
     */
    private function createProduct(
        CommerceScope $scope,
        string $sku,
        array $parsed,
        array $options,
        ?string $categoryId,
        ?string $brandId,
        string $actor,
        string $jobId,
        int $rowNumber,
        bool $dryRun,
        array $issues,
        callable $error,
    ): array {
        $name = is_string($parsed['name'] ?? null) ? $parsed['name'] : '';
        if ($name === '') {
            $error('name', 'name is required for a new sku');
        }
        if (!isset($parsed['price_minor'])) {
            $error('price', 'price is required for a new sku');
        }
        $slug = is_string($parsed['slug'] ?? null) ? $parsed['slug'] : Str::slug($name);
        if ($slug === '') {
            $error('slug', 'slug could not be generated from name');
        } elseif (($parsed['slug_explicit'] ?? false) === true && $this->products->slugTakenInScope($slug, $scope)) {
            $error('slug', 'slug already exists in this scope: ' . $slug);
        }
        if ($this->hasErrors($issues)) {
            return ['outcome' => 'failed', 'issues' => $issues];
        }
        if ($dryRun) {
            return ['outcome' => 'created', 'issues' => $issues];
        }
        $slug = $this->uniqueSlug($slug, $scope);
        $status = is_string($parsed['status'] ?? null) ? $parsed['status'] : $options['default_status'];
        $productId = Ids::new();
        $variantId = Ids::new();
        try {
            Database::transaction(function () use (
                $scope, $sku, $parsed, $categoryId, $brandId, $name, $slug, $status,
                $productId, $variantId, $actor, $jobId, $rowNumber,
            ): void {
                $this->products->store([
                    'id' => $productId,
                    'name' => $name,
                    'slug' => $slug,
                    'status' => $status,
                    'type' => 'simple',
                    'description' => is_string($parsed['description'] ?? null) ? $parsed['description'] : '',
                    'tags_json' => $this->encode(is_array($parsed['tags'] ?? null) ? $parsed['tags'] : []),
                    'category_id' => $categoryId,
                    'brand_id' => $brandId,
                ] + $scope->metadata());
                $this->syncPublishState($productId, $status);
                $this->products->storeVariant([
                    'id' => $variantId,
                    'product_id' => $productId,
                    'sku' => $sku,
                    'price_minor' => is_int($parsed['price_minor'] ?? null) ? $parsed['price_minor'] : 0,
                    'compare_price_minor' => is_int($parsed['compare_price_minor'] ?? null) ? $parsed['compare_price_minor'] : null,
                    'currency' => $scope->currency,
                    'weight_g' => is_int($parsed['weight_g'] ?? null) ? $parsed['weight_g'] : 0,
                ]);
                if (isset($parsed['stock']) && is_int($parsed['stock'])) {
                    $this->inventory->setOnHand(
                        $variantId, $parsed['stock'], $actor, 'default',
                        $this->stockKey($jobId, $rowNumber, $sku),
                    );
                }
                $this->replaceImages($productId, self::stringList($parsed['images'] ?? null), $name);
                $this->upsertAttributes($productId, self::stringMap($parsed['attributes'] ?? null));
            });
        } catch (\Throwable $exception) {
            $error('', 'Row could not be imported: ' . $exception->getMessage());
            return ['outcome' => 'failed', 'issues' => $issues];
        }
        return ['outcome' => 'created', 'issues' => $issues];
    }

    /**
     * @param array<string, mixed> $existing product row in scope
     * @param array<string, mixed> $variant variant row
     * @param array<string, mixed> $parsed
     * @param list<array{row: int, sku: string, level: string, field: string, message: string}> $issues
     * @param callable(string, string): void $error
     * @return array{outcome: string, issues: list<array{row: int, sku: string, level: string, field: string, message: string}>}
     */
    private function updateProduct(
        CommerceScope $scope,
        string $sku,
        array $existing,
        array $variant,
        array $parsed,
        ?string $categoryId,
        bool $categoryClear,
        ?string $brandId,
        bool $brandClear,
        string $actor,
        string $jobId,
        int $rowNumber,
        bool $dryRun,
        array $issues,
        callable $error,
        bool $taxonomyWouldChange = false,
    ): array {
        $productId = Arr::str($existing, 'id');
        $variantId = Arr::str($variant, 'id');
        $productChanges = [];
        $variantChanges = [];

        if (is_string($parsed['name'] ?? null) && $parsed['name'] !== Arr::str($existing, 'name')) {
            $productChanges['name'] = $parsed['name'];
        }
        if (is_string($parsed['slug'] ?? null) && $parsed['slug'] !== Arr::str($existing, 'slug')) {
            if ($this->products->slugTakenInScope($parsed['slug'], $scope, $productId)) {
                $error('slug', 'slug already exists in this scope: ' . $parsed['slug']);
            } else {
                $productChanges['slug'] = $parsed['slug'];
            }
        }
        if (is_string($parsed['status'] ?? null) && $parsed['status'] !== Arr::str($existing, 'status')) {
            $productChanges['status'] = $parsed['status'];
        }
        if (is_string($parsed['description'] ?? null) && $parsed['description'] !== Arr::str($existing, 'description')) {
            $productChanges['description'] = $parsed['description'];
        }
        if ($categoryClear && Arr::str($existing, 'category_id') !== '') {
            $productChanges['category_id'] = null;
        } elseif ($categoryId !== null && $categoryId !== Arr::str($existing, 'category_id')) {
            $productChanges['category_id'] = $categoryId;
        }
        if ($brandClear && Arr::str($existing, 'brand_id') !== '') {
            $productChanges['brand_id'] = null;
        } elseif ($brandId !== null && $brandId !== Arr::str($existing, 'brand_id')) {
            $productChanges['brand_id'] = $brandId;
        }
        $tagsChanged = false;
        if (is_array($parsed['tags'] ?? null)) {
            $currentTags = json_decode(Arr::str($existing, 'tags_json', '[]'), true);
            $currentTags = is_array($currentTags) ? array_values(array_filter($currentTags, 'is_string')) : [];
            $tagsChanged = $currentTags !== array_values($parsed['tags']);
        }

        $existingPrice = Arr::int($variant, 'price_minor');
        $compareValue = $variant['compare_price_minor'] ?? null;
        $existingCompare = is_numeric($compareValue) ? (int) $compareValue : null;
        $effectivePrice = is_int($parsed['price_minor'] ?? null) ? $parsed['price_minor'] : $existingPrice;
        $effectiveCompare = ($parsed['compare_clear'] ?? false) === true
            ? null
            : (is_int($parsed['compare_price_minor'] ?? null) ? $parsed['compare_price_minor'] : $existingCompare);
        if ($effectiveCompare !== null && $effectiveCompare < $effectivePrice) {
            $error('compare_at_price', 'compare_at_price must be greater than or equal to price');
        }
        if (is_int($parsed['price_minor'] ?? null) && $parsed['price_minor'] !== $existingPrice) {
            $variantChanges['price_minor'] = $parsed['price_minor'];
        }
        if ($effectiveCompare !== $existingCompare) {
            $variantChanges['compare_price_minor'] = $effectiveCompare;
        }
        if (is_int($parsed['weight_g'] ?? null) && $parsed['weight_g'] !== Arr::int($variant, 'weight_g')) {
            $variantChanges['weight_g'] = $parsed['weight_g'];
        }

        $stockChanged = false;
        if (is_int($parsed['stock'] ?? null)) {
            $reserved = $this->variantReserved($variantId);
            if ($parsed['stock'] < $reserved) {
                $error('stock', 'stock cannot be below the reserved quantity (' . $reserved . ')');
            }
            $stockChanged = $parsed['stock'] !== $this->products->variantOnHand($variantId);
        }
        $imagesChanged = false;
        if (is_array($parsed['images'] ?? null)) {
            $imagesChanged = $this->productImageUrls($productId) !== array_values($parsed['images']);
        }
        $attributesChanged = false;
        if (is_array($parsed['attributes'] ?? null)) {
            $current = $this->productAttributes($productId);
            if ($parsed['attributes'] === []) {
                $attributesChanged = $current !== [];
            } else {
                foreach ($parsed['attributes'] as $code => $value) {
                    if (($current[$code] ?? null) !== $value) {
                        $attributesChanged = true;
                        break;
                    }
                }
            }
        }
        if ($this->hasErrors($issues)) {
            return ['outcome' => 'failed', 'issues' => $issues];
        }
        if ($productChanges === [] && $variantChanges === [] && !$tagsChanged
            && !$stockChanged && !$imagesChanged && !$attributesChanged && !$taxonomyWouldChange) {
            return ['outcome' => 'skipped', 'issues' => $issues];
        }
        if ($dryRun) {
            return ['outcome' => 'updated', 'issues' => $issues];
        }
        try {
            Database::transaction(function () use (
                $productId, $variantId, $productChanges, $variantChanges, $parsed,
                $tagsChanged, $stockChanged, $imagesChanged, $attributesChanged,
                $existing, $actor, $jobId, $rowNumber, $sku,
            ): void {
                if ($productChanges !== []) {
                    $this->products->updateProduct($productId, $productChanges);
                    if (is_string($productChanges['status'] ?? null)) {
                        $this->syncPublishState($productId, $productChanges['status']);
                    }
                }
                if ($tagsChanged && is_array($parsed['tags'] ?? null)) {
                    $stmt = Database::connection()->prepare('UPDATE products SET tags_json = ? WHERE id = ?');
                    if ($stmt instanceof \PDOStatement) {
                        $stmt->execute([$this->encode(array_values($parsed['tags'])), $productId]);
                    }
                }
                if ($variantChanges !== []) {
                    $this->products->updateVariant($variantId, $variantChanges);
                }
                if ($stockChanged && is_int($parsed['stock'] ?? null)) {
                    $this->inventory->setOnHand(
                        $variantId, $parsed['stock'], $actor, 'default',
                        $this->stockKey($jobId, $rowNumber, $sku),
                    );
                }
                if ($imagesChanged) {
                    $name = is_string($parsed['name'] ?? null) ? $parsed['name'] : Arr::str($existing, 'name');
                    $this->replaceImages($productId, self::stringList($parsed['images'] ?? null), $name);
                }
                if ($attributesChanged && is_array($parsed['attributes'] ?? null)) {
                    if ($parsed['attributes'] === []) {
                        $stmt = Database::connection()->prepare('DELETE FROM product_attributes WHERE product_id = ?');
                        if ($stmt instanceof \PDOStatement) {
                            $stmt->execute([$productId]);
                        }
                    } else {
                        $this->upsertAttributes($productId, self::stringMap($parsed['attributes']));
                    }
                }
            });
        } catch (\Throwable $exception) {
            $error('', 'Row could not be imported: ' . $exception->getMessage());
            return ['outcome' => 'failed', 'issues' => $issues];
        }
        return ['outcome' => 'updated', 'issues' => $issues];
    }

    private function stockKey(string $jobId, int $rowNumber, string $sku): string
    {
        return 'bulk-import:' . ($jobId !== '' ? $jobId : 'adhoc') . ':' . $rowNumber . ':' . $sku;
    }

    /** Keep lifecycle columns consistent with the imported status. */
    private function syncPublishState(string $productId, string $status): void
    {
        $now = date('Y-m-d H:i:s');
        [$publishState, $publishAt, $archivedAt] = match ($status) {
            'active' => ['published', $now, null],
            'archived' => ['archived', null, $now],
            default => ['draft', null, null],
        };
        $stmt = Database::connection()->prepare(
            'UPDATE products SET publish_state = ?, publish_at = ?, archived_at = ? WHERE id = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$publishState, $publishAt, $archivedAt, $productId]);
        }
    }

    /** @param list<string> $urls */
    private function replaceImages(string $productId, array $urls, string $alt): void
    {
        // Remove uploaded files behind replaced images so an import
        // cannot orphan media storage (mirrors core product deletion).
        $existing = Database::connection()->prepare(
            'SELECT storage_path FROM product_images WHERE product_id = ?'
        );
        if ($existing instanceof \PDOStatement) {
            $existing->execute([$productId]);
            foreach ($existing->fetchAll(\PDO::FETCH_COLUMN) as $storagePath) {
                if (is_string($storagePath) && $storagePath !== ''
                    && \Siro\Core\Storage::exists($storagePath)) {
                    \Siro\Core\Storage::delete($storagePath);
                }
            }
        }
        $delete = Database::connection()->prepare('DELETE FROM product_images WHERE product_id = ?');
        if ($delete instanceof \PDOStatement) {
            $delete->execute([$productId]);
        }
        $now = date('Y-m-d H:i:s');
        foreach ($urls as $sort => $url) {
            $insert = Database::connection()->prepare(
                'INSERT INTO product_images (id, product_id, url, alt, sort, type, role, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if ($insert instanceof \PDOStatement) {
                $insert->execute([Ids::new(), $productId, $url, mb_substr($alt, 0, 191), $sort, 'image', 'gallery', $now, $now]);
            }
        }
    }

    /** @param array<string, string> $attributes */
    private function upsertAttributes(string $productId, array $attributes): void
    {
        foreach ($attributes as $code => $value) {
            $update = Database::connection()->prepare(
                'UPDATE product_attributes SET value = ? WHERE product_id = ? AND code = ?'
            );
            if (!$update instanceof \PDOStatement) {
                continue;
            }
            $update->execute([$value, $productId, $code]);
            if ($update->rowCount() === 0) {
                $insert = Database::connection()->prepare(
                    'INSERT INTO product_attributes (id, product_id, code, value, value_type) VALUES (?, ?, ?, ?, ?)'
                );
                if ($insert instanceof \PDOStatement) {
                    $insert->execute([Ids::new(), $productId, $code, $value, 'string']);
                }
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function variantBySku(string $sku): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, product_id, sku, price_minor, compare_price_minor, currency, weight_g '
            . 'FROM product_variants WHERE UPPER(sku) = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$sku]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $row;
    }

    private function variantReserved(string $variantId): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT COALESCE(reserved, 0) FROM inventory_items WHERE variant_id = ? AND source_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$variantId, 'default']);
        $value = $stmt->fetchColumn();
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @return list<string> */
    private function productImageUrls(string $productId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT url FROM product_images WHERE product_id = ? ORDER BY sort ASC, id ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$productId]);
        $urls = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $url) {
            if (is_string($url)) {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    /** @return array<string, string> */
    private function productAttributes(string $productId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT code, value FROM product_attributes WHERE product_id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$productId]);
        $attributes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $attributes[Arr::str($row, 'code')] = Arr::str($row, 'value');
            }
        }
        return $attributes;
    }

    /**
     * Resolve a category cell (slug, name, or "Parent > Child" path),
     * creating missing levels when allowed and $write is true.
     *
     * The status is explicit so the caller can tell "would be created
     * on a real run" apart from archived / too-deep / invalid paths,
     * which are row errors in the dry-run and the import alike. The
     * old nullable-id contract conflated all of them and silently
     * imported products with category_id = NULL.
     *
     * @return array{status: string, id: ?string, segment: string}
     *         status: ok | would_create | missing | archived |
     *                 too_deep | invalid
     */
    private function resolveCategory(string $value, bool $createMissing, bool $write): array
    {
        $segments = array_values(array_filter(array_map('trim', explode('>', $value)), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            return ['status' => 'invalid', 'id' => null, 'segment' => $value];
        }
        if (count($segments) > 5) {
            return ['status' => 'too_deep', 'id' => null, 'segment' => $value];
        }
        $parentId = null;
        $categoryId = null;
        foreach ($segments as $segment) {
            $found = $this->findCategorySegment($segment, $parentId);
            if ($found !== null) {
                if (Arr::str($found, 'archived_at') !== '') {
                    return ['status' => 'archived', 'id' => null, 'segment' => $segment];
                }
                $categoryId = Arr::str($found, 'id');
                $parentId = $categoryId;
                continue;
            }
            if (!$createMissing) {
                return ['status' => 'missing', 'id' => null, 'segment' => $segment];
            }
            if (!$write) {
                return ['status' => 'would_create', 'id' => null, 'segment' => $segment];
            }
            $categoryId = Ids::new();
            $insert = Database::connection()->prepare(
                'INSERT INTO categories (id, parent_id, name, slug, sort) VALUES (?, ?, ?, ?, 0)'
            );
            if (!$insert instanceof \PDOStatement) {
                throw new \RuntimeException('Category could not be created: ' . $segment);
            }
            $insert->execute([$categoryId, $parentId, mb_substr($segment, 0, 191), $this->uniqueTaxonomySlug('categories', $segment)]);
            $parentId = $categoryId;
        }
        return ['status' => 'ok', 'id' => $categoryId, 'segment' => $value];
    }

    /**
     * Find a category segment, preferring a row under the expected
     * parent so "Shoes > Sale" and "Hats > Sale" stay distinct, and
     * preferring an active row over an archived namesake so the
     * archived verdict only fires when no active match exists.
     *
     * @return array<string, mixed>|null
     */
    private function findCategorySegment(string $segment, ?string $parentId): ?array
    {
        $needle = mb_strtolower(trim($segment));
        $stmt = Database::connection()->prepare(
            'SELECT * FROM categories WHERE LOWER(slug) = ? OR LOWER(name) = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$needle, $needle]);
        $parentArchived = null;
        $fallbackActive = null;
        $fallbackArchived = null;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var array<string, mixed> $row */
            $rowParent = Arr::str($row, 'parent_id');
            $archived = Arr::str($row, 'archived_at') !== '';
            if (($parentId === null && $rowParent === '') || $rowParent === $parentId) {
                if (!$archived) {
                    return $row;
                }
                $parentArchived ??= $row;
            } elseif ($archived) {
                $fallbackArchived ??= $row;
            } else {
                $fallbackActive ??= $row;
            }
        }
        // A single-segment lookup may reuse any active match; a path
        // segment under a known parent must not silently adopt
        // another branch, so there the archived row under the parent
        // is the verdict.
        if ($parentId === null && $fallbackActive !== null) {
            return $fallbackActive;
        }
        if ($parentArchived !== null) {
            return $parentArchived;
        }
        return $parentId === null ? $fallbackArchived : null;
    }

    /**
     * Resolve a brand cell (slug or exact name), creating it when
     * allowed and $write is true. Same explicit-status contract as
     * resolveCategory(): archived brands are row errors, never a
     * silent brand_id = NULL.
     *
     * @return array{status: string, id: ?string}
     *         status: ok | would_create | missing | archived
     */
    private function resolveBrand(string $value, bool $createMissing, bool $write): array
    {
        $found = $this->findTaxonomyRow('brands', $value);
        if ($found !== null) {
            return Arr::str($found, 'archived_at') === ''
                ? ['status' => 'ok', 'id' => Arr::str($found, 'id')]
                : ['status' => 'archived', 'id' => null];
        }
        if (!$createMissing) {
            return ['status' => 'missing', 'id' => null];
        }
        if (!$write) {
            return ['status' => 'would_create', 'id' => null];
        }
        $id = Ids::new();
        $insert = Database::connection()->prepare(
            'INSERT INTO brands (id, name, slug) VALUES (?, ?, ?)'
        );
        if (!$insert instanceof \PDOStatement) {
            throw new \RuntimeException('Brand could not be created: ' . $value);
        }
        $insert->execute([$id, mb_substr($value, 0, 191), $this->uniqueTaxonomySlug('brands', $value)]);
        return ['status' => 'ok', 'id' => $id];
    }

    /**
     * Find a taxonomy row by slug or exact name, preferring an active
     * row over an archived namesake.
     *
     * @return array<string, mixed>|null
     */
    private function findTaxonomyRow(string $table, string $value): ?array
    {
        // $table is one of two literals from this class, never user input.
        $stmt = Database::connection()->prepare(
            'SELECT * FROM ' . $table . ' WHERE LOWER(slug) = ? OR LOWER(name) = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $needle = mb_strtolower(trim($value));
        $stmt->execute([$needle, $needle]);
        $archived = null;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var array<string, mixed> $row */
            if (!array_key_exists('archived_at', $row) || Arr::str($row, 'archived_at') === '') {
                return $row;
            }
            $archived ??= $row;
        }
        return $archived;
    }

    private function uniqueTaxonomySlug(string $table, string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'item';
        }
        $candidate = $base;
        $suffix = 1;
        while ($this->findTaxonomyRow($table, $candidate) !== null) {
            $suffix++;
            $candidate = $base . '-' . $suffix;
            if ($suffix > 1000) {
                throw new \RuntimeException('Unable to generate a unique slug');
            }
        }
        return $candidate;
    }

    private function uniqueSlug(string $slug, CommerceScope $scope): string
    {
        $candidate = $slug;
        $suffix = 1;
        while ($this->products->slugTakenInScope($candidate, $scope)) {
            $suffix++;
            $candidate = $slug . '-' . $suffix;
            if ($suffix > 1000) {
                throw new \RuntimeException('Unable to generate a unique slug');
            }
        }
        return $candidate;
    }

    // -- job storage helpers ---------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function jobRow(CommerceScope $scope, string $jobId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM ext_bulk_import_jobs WHERE id = ? AND store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$jobId, $scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $row;
    }

    /** @return array<string, mixed>|null */
    private function previousJob(CommerceScope $scope, string $fingerprint): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::JOB_LIST_COLUMNS . ' FROM ext_bulk_import_jobs WHERE store_id = ? AND channel_id = ? AND fingerprint = ? '
            . 'ORDER BY created_at DESC, id DESC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $fingerprint]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $this->presentJob($row);
    }

    /**
     * SKUs and explicit slugs met in earlier batches of the same job,
     * so duplicate detection spans batch boundaries exactly like a
     * single pass. Mirrors applyRow(): a row claims its slug only
     * when it reaches value parsing (non-empty, first-seen SKU) and
     * the slug itself is valid.
     *
     * @param list<array{row: int, cells: list<string>, extra_cells: int}> $rows
     * @param array<int, string|null> $fieldByColumn
     * @return array{array<string, int>, array<string, int>}
     */
    private function seenKeysBefore(array $rows, int $cursor, array $fieldByColumn): array
    {
        $skuColumn = null;
        $slugColumn = null;
        foreach ($fieldByColumn as $index => $field) {
            if ($field === 'sku') {
                $skuColumn = (int) $index;
            } elseif ($field === 'slug') {
                $slugColumn = (int) $index;
            }
        }
        $seenSkus = [];
        $seenSlugs = [];
        if ($skuColumn === null) {
            return [$seenSkus, $seenSlugs];
        }
        foreach (array_slice($rows, 0, $cursor) as $entry) {
            $sku = strtoupper(trim($entry['cells'][$skuColumn] ?? ''));
            if ($sku === '' || isset($seenSkus[$sku])) {
                continue;
            }
            $seenSkus[$sku] = $entry['row'];
            if ($slugColumn !== null) {
                $slug = Str::slug(trim($entry['cells'][$slugColumn] ?? ''));
                if ($slug !== '' && mb_strlen($slug) <= 191 && !isset($seenSlugs[$slug])) {
                    $seenSlugs[$slug] = $entry['row'];
                }
            }
        }
        return [$seenSkus, $seenSlugs];
    }

    private function releaseLock(string $jobId, string $token): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_bulk_import_jobs SET lock_token = NULL, locked_at = NULL WHERE id = ? AND lock_token = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$jobId, $token]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentJob(array $row, bool $withIssues = false): array
    {
        $total = Arr::int($row, 'total_rows');
        $processed = Arr::int($row, 'processed_rows');
        $job = [
            'id' => Arr::str($row, 'id'),
            'filename' => Arr::str($row, 'filename'),
            'format' => Arr::str($row, 'format'),
            'fingerprint' => Arr::str($row, 'fingerprint'),
            'status' => Arr::str($row, 'status'),
            'mode' => Arr::str($row, 'mode'),
            'locale' => Arr::str($row, 'locale'),
            'currency' => Arr::str($row, 'currency'),
            'total_rows' => $total,
            'processed_rows' => $processed,
            'progress_percent' => $total > 0 ? (int) floor($processed * 100 / $total) : 100,
            'created_count' => Arr::int($row, 'created_count'),
            'updated_count' => Arr::int($row, 'updated_count'),
            'skipped_count' => Arr::int($row, 'skipped_count'),
            'failed_count' => Arr::int($row, 'failed_count'),
            'error_count' => Arr::int($row, 'error_count'),
            'actor' => Arr::str($row, 'actor'),
            'failure_message' => Arr::str($row, 'failure_message') !== '' ? Arr::str($row, 'failure_message') : null,
            'created_at' => Arr::str($row, 'created_at') !== '' ? Arr::str($row, 'created_at') : null,
            'updated_at' => Arr::str($row, 'updated_at') !== '' ? Arr::str($row, 'updated_at') : null,
            'completed_at' => Arr::str($row, 'completed_at') !== '' ? Arr::str($row, 'completed_at') : null,
        ];
        if ($withIssues) {
            /** @var list<array<string, mixed>> $issues */
            $issues = $this->decodeList(Arr::str($row, 'errors_json'));
            $job['issues'] = array_map(static fn (array $issue): array => [
                'row' => Arr::int($issue, 'row'),
                'sku' => Arr::str($issue, 'sku'),
                'level' => Arr::str($issue, 'level'),
                'field' => Arr::str($issue, 'field'),
                'message' => Arr::str($issue, 'message'),
            ], array_slice($issues, 0, 200));
            $job['issues_total'] = count($issues);
        }
        return $job;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }
        return $list;
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $map[$key] = $item;
            }
        }
        return $map;
    }

    private function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('Import data could not be encoded');
        }
        return $json;
    }

    /** @return list<array<string, mixed>> */
    private function decodeList(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $list = [];
        foreach ($decoded as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $list[] = $item;
            } elseif (is_string($item)) {
                $list[] = $item;
            }
        }
        /** @var list<array<string, mixed>> $list */
        return $list;
    }

    /** @return array<string, mixed> */
    private function decodeMap(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $map = [];
        foreach ($decoded as $key => $value) {
            $map[(string) $key] = $value;
        }
        return $map;
    }
}

final class BulkImportConflictException extends \RuntimeException
{
}
