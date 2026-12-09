<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FormBuilder;

use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Env;
use Siro\Core\Database;

/**
 * Form Builder scoped by store/channel.
 *
 * Merchants define forms (slug, title, ordered fields) and publish them;
 * the storefront renders a published form at /forms/<slug> and posts to
 * the public submit route. Submissions are validated server-side against
 * the field definitions (type, required, length, pattern, option
 * membership), guarded by a honeypot field and a per-IP hourly rate
 * limit, and stored for the admin inbox (new/read/archived, CSV export).
 *
 * Field labels are multilingual maps ({en, vi, de, ja, zh}); resolution
 * falls back requested locale -> en -> first non-empty label -> field key,
 * so a form authored in one language still renders everywhere.
 *
 * Notification mail is honest: when a form sets notify_email AND the core
 * mailer reports itself configured, a plain-text notification is sent and
 * the outcome recorded per submission (sent / failed / not_configured /
 * not_requested). Nothing ever claims an email was sent when it was not.
 */
final class FormBuilderService
{
    /** @var list<string> */
    public const FIELD_TYPES = ['text', 'email', 'phone', 'textarea', 'select', 'radio', 'checkbox', 'date'];

    /** @var list<string> */
    public const STATUSES = ['new', 'read', 'archived'];

    /** @var list<string> */
    public const LOCALES = ['en', 'vi', 'de', 'ja', 'zh'];

    public const HONEYPOT_FIELD = '_hp';
    public const MAX_FIELDS = 50;
    public const MAX_OPTIONS = 50;
    public const DEFAULT_RATE_LIMIT_PER_HOUR = 10;

    private const FORM_COLUMNS = 'id, store_id, channel_id, slug, title, description, fields_json, '
        . 'published, notify_email, success_message, rate_limit_per_hour, created_at, updated_at';

    private const SUBMISSION_COLUMNS = 'id, store_id, channel_id, form_id, form_slug, values_json, '
        . 'status, locale, ip_hash, notification_status, created_at, updated_at';

    // -- admin: forms ------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function forms(CommerceScope $scope): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::FORM_COLUMNS . ' FROM ext_form_builder_forms '
            . 'WHERE store_id = ? AND channel_id = ? ORDER BY created_at ASC, slug ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Forms could not be loaded');
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $forms = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $forms[] = $this->presentForm($row, $scope->locale);
            }
        }
        return $forms;
    }

    /**
     * Create or update a form. Identity is the slug within the scope;
     * passing an existing slug updates that form in place.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveForm(CommerceScope $scope, array $data): array
    {
        $slug = $this->slugField($data);
        $current = $this->findForm($scope, $slug);
        $createOnly = $this->boolField($data, 'create_only', null, false);
        if ($createOnly && $current !== null) {
            // The admin editor's "new form" path: never silently overwrite
            // an existing form that happens to share the slug.
            throw new \InvalidArgumentException('slug already exists: ' . $slug);
        }
        $title = $this->stringField($data, 'title', $current, '', 191);
        if ($title === '') {
            throw new \InvalidArgumentException('title is required');
        }
        $description = $this->nullableStringField($data, 'description', $current, 2000);
        $fields = $this->fieldsField($data, $current);
        $published = $this->boolField($data, 'published', $current, false);
        $notifyEmail = $this->notifyEmailField($data, $current);
        $successMessage = $this->nullableStringField($data, 'success_message', $current, 500);
        $rateLimit = $this->rateLimitField($data, $current);
        $fieldsJson = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($fieldsJson)) {
            throw new \RuntimeException('Form fields could not be encoded');
        }
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_form_builder_forms SET title = ?, description = ?, fields_json = ?, '
                . 'published = ?, notify_email = ?, success_message = ?, rate_limit_per_hour = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND slug = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Form could not be saved');
            }
            $stmt->execute([
                $title, $description, $fieldsJson, $published ? 1 : 0, $notifyEmail,
                $successMessage, $rateLimit, $now, $scope->storeId, $scope->channelId, $slug,
            ]);
        } else {
            try {
                Database::table('ext_form_builder_forms')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'slug' => $slug,
                    'title' => $title,
                    'description' => $description,
                    'fields_json' => $fieldsJson,
                    'published' => $published ? 1 : 0,
                    'notify_email' => $notifyEmail,
                    'success_message' => $successMessage,
                    'rate_limit_per_hour' => $rateLimit,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findForm($scope, $slug) === null) {
                    throw new \RuntimeException('Form could not be saved', 0, $exception);
                }
                if ($createOnly) {
                    throw new \InvalidArgumentException('slug already exists: ' . $slug);
                }
                return $this->saveForm($scope, $data);
            }
        }
        $saved = $this->findForm($scope, $slug);
        if ($saved === null) {
            throw new \RuntimeException('Form could not be saved');
        }
        return $this->presentForm($saved, $scope->locale);
    }

    /**
     * @return array<string, mixed>
     */
    public function setPublished(CommerceScope $scope, string $slug, bool $published): array
    {
        $slug = $this->normalizeSlug($slug);
        $existing = $this->findForm($scope, $slug);
        if ($existing === null) {
            throw new \InvalidArgumentException('form not found: ' . $slug);
        }
        $stmt = Database::connection()->prepare(
            'UPDATE ext_form_builder_forms SET published = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND slug = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Form could not be updated');
        }
        $stmt->execute([$published ? 1 : 0, date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $slug]);
        $saved = $this->findForm($scope, $slug) ?? $existing;
        return $this->presentForm($saved, $scope->locale);
    }

    /**
     * Deletes the form and its submissions (the inbox belongs to the form).
     *
     * @return array<string, mixed>
     */
    public function deleteForm(CommerceScope $scope, string $slug): array
    {
        $slug = $this->normalizeSlug($slug);
        $form = $this->findForm($scope, $slug);
        if ($form === null) {
            throw new \InvalidArgumentException('form not found: ' . $slug);
        }
        $formId = Arr::str($form, 'id');
        /** @var array<string, mixed> $result */
        $result = Database::transaction(function () use ($scope, $slug, $formId): array {
        $submissions = Database::connection()->prepare(
            'DELETE FROM ext_form_builder_submissions WHERE store_id = ? AND channel_id = ? AND form_id = ?'
        );
        if (!$submissions instanceof \PDOStatement) {
            throw new \RuntimeException('Form could not be deleted');
        }
        $submissions->execute([$scope->storeId, $scope->channelId, $formId]);
        $deletedSubmissions = $submissions->rowCount();
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_form_builder_forms WHERE store_id = ? AND channel_id = ? AND slug = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Form could not be deleted');
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $slug]);
        return ['slug' => $slug, 'deleted' => true, 'submissions_deleted' => $deletedSubmissions];
        });
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(CommerceScope $scope): array
    {
        $forms = $this->forms($scope);
        $published = 0;
        foreach ($forms as $form) {
            if (($form['published'] ?? false) === true) {
                $published++;
            }
        }
        $counts = ['new' => 0, 'read' => 0, 'archived' => 0];
        $stmt = Database::connection()->prepare(
            'SELECT status, COUNT(*) AS total FROM ext_form_builder_submissions '
            . 'WHERE store_id = ? AND channel_id = ? GROUP BY status'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    /** @var array<string, mixed> $row */
                    $status = Arr::str($row, 'status');
                    if (array_key_exists($status, $counts)) {
                        $counts[$status] = Arr::int($row, 'total');
                    }
                }
            }
        }
        return [
            'forms' => count($forms),
            'published_forms' => $published,
            'submissions_new' => $counts['new'],
            'submissions_read' => $counts['read'],
            'submissions_archived' => $counts['archived'],
            'mail_configured' => Mailer::isConfigured(),
        ];
    }

    // -- admin: submissions --------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function submissions(
        CommerceScope $scope,
        ?string $formSlug = null,
        ?string $status = null,
        ?string $query = null,
        int $limit = 200,
        int $offset = 0,
    ): array {
        return $this->submissionsPage($scope, $formSlug, $status, $query, $limit, $offset)['submissions'];
    }

    /**
     * One page of the inbox plus the unpaged total, so the admin can
     * page past the first screen instead of hitting a silent cap.
     *
     * @return array{submissions: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function submissionsPage(
        CommerceScope $scope,
        ?string $formSlug = null,
        ?string $status = null,
        ?string $query = null,
        int $limit = 200,
        int $offset = 0,
    ): array {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $rows = $this->submissionRows($scope, $formSlug, $status, $query, $limit, $offset);
        $submissions = [];
        foreach ($rows as $row) {
            $submissions[] = $this->presentSubmission($row);
        }
        return [
            'submissions' => $submissions,
            'total' => $this->submissionCount($scope, $formSlug, $status, $query),
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function setSubmissionStatus(CommerceScope $scope, string $id, string $status): array
    {
        $status = strtolower(trim($status));
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
        }
        $existing = $this->findSubmission($scope, $id);
        if ($existing === null) {
            throw new \InvalidArgumentException('submission not found: ' . $id);
        }
        $stmt = Database::connection()->prepare(
            'UPDATE ext_form_builder_submissions SET status = ?, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Submission could not be updated');
        }
        $stmt->execute([$status, date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $id]);
        $saved = $this->findSubmission($scope, $id) ?? $existing;
        return $this->presentSubmission($saved);
    }

    /**
     * CSV with one column per field key (union across the exported forms,
     * in first-seen order) plus submission metadata. Values are escaped
     * for spreadsheet formula injection (leading = + - @ get a quote).
     */
    public function exportCsv(
        CommerceScope $scope,
        ?string $formSlug = null,
        ?string $status = null,
        ?string $query = null,
    ): string {
        return $this->exportCsvWithMeta($scope, $formSlug, $status, $query)['csv'];
    }

    /**
     * Export plus honesty metadata: the 5,000-row cap is reported, never
     * silent, so the admin can narrow the filter for the remainder.
     *
     * @return array{csv: string, total: int, exported: int, truncated: bool}
     */
    public function exportCsvWithMeta(
        CommerceScope $scope,
        ?string $formSlug = null,
        ?string $status = null,
        ?string $query = null,
    ): array {
        $total = $this->submissionCount($scope, $formSlug, $status, $query);
        $rows = $this->submissionRows($scope, $formSlug, $status, $query, 5000);
        $fieldKeys = [];
        $decoded = [];
        foreach ($rows as $row) {
            $values = $this->decodeValues(Arr::str($row, 'values_json'));
            $decoded[] = [$row, $values];
            foreach (array_keys($values) as $key) {
                if (!in_array($key, $fieldKeys, true)) {
                    $fieldKeys[] = $key;
                }
            }
        }
        $lines = [$this->csvLine(array_merge(
            ['id', 'form_slug', 'status', 'locale', 'notification_status', 'created_at'],
            $fieldKeys,
        ))];
        foreach ($decoded as [$row, $values]) {
            $cells = [
                Arr::str($row, 'id'),
                Arr::str($row, 'form_slug'),
                Arr::str($row, 'status'),
                Arr::str($row, 'locale'),
                Arr::str($row, 'notification_status'),
                Arr::str($row, 'created_at'),
            ];
            foreach ($fieldKeys as $key) {
                $cells[] = $this->valueToString($values[$key] ?? null);
            }
            $lines[] = $this->csvLine($cells);
        }
        return [
            'csv' => implode("\r\n", $lines) . "\r\n",
            'total' => $total,
            'exported' => count($rows),
            'truncated' => $total > count($rows),
        ];
    }

    // -- public --------------------------------------------------------------------

    /**
     * Published forms for the storefront embed (slug + title only).
     *
     * @return list<array<string, mixed>>
     */
    public function publicForms(CommerceScope $scope): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT slug, title FROM ext_form_builder_forms '
            . 'WHERE store_id = ? AND channel_id = ? AND published = 1 ORDER BY title ASC, slug ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Forms could not be loaded');
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $forms = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $forms[] = ['slug' => Arr::str($row, 'slug'), 'title' => Arr::str($row, 'title')];
            }
        }
        return $forms;
    }

    /**
     * One published form with labels resolved for the scope locale.
     * Unpublished and unknown slugs are indistinguishable (both null).
     *
     * @return array<string, mixed>|null
     */
    public function publicForm(CommerceScope $scope, string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $slug) !== 1) {
            return null;
        }
        $form = $this->findForm($scope, $slug);
        if ($form === null || !$this->boolValue($form['published'] ?? null)) {
            return null;
        }
        $presented = $this->presentForm($form, $scope->locale);
        unset($presented['notify_email'], $presented['rate_limit_per_hour'], $presented['store_id'], $presented['channel_id']);
        return $presented;
    }

    /**
     * Validate and store one submission.
     *
     * Honeypot hits return an accepted-looking result with a throwaway id
     * and store nothing, so bots cannot tell they were filtered.
     *
     * @param array<string, mixed> $data request body: {values: {...}, _hp?: string}
     * @return array<string, mixed>
     */
    public function submit(CommerceScope $scope, string $slug, array $data, string $ip): array
    {
        // Malformed, draft and unknown slugs are indistinguishable (404),
        // matching publicForm().
        $normalized = strtolower(trim($slug));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $normalized) !== 1) {
            throw new \InvalidArgumentException('form not found: ' . $normalized);
        }
        $form = $this->findForm($scope, $normalized);
        if ($form === null || !$this->boolValue($form['published'] ?? null)) {
            throw new \InvalidArgumentException('form not found: ' . strtolower(trim($slug)));
        }
        $honeypot = $data[self::HONEYPOT_FIELD] ?? null;
        $honeypotFilled = is_string($honeypot)
            ? trim($honeypot) !== ''
            : ($honeypot !== null && $honeypot !== false && $honeypot !== [] && $honeypot !== 0);
        if ($honeypotFilled) {
            // Same response shape as a real acceptance.
            return [
                'accepted' => true,
                'id' => Ids::new(),
                'form_slug' => Arr::str($form, 'slug'),
                'success_message' => Arr::nullableStr($form, 'success_message'),
                'notification_status' => 'not_requested',
            ];
        }
        $valuesInput = $data['values'] ?? null;
        if (!is_array($valuesInput)) {
            throw new \InvalidArgumentException('values must be an object of field values');
        }
        /** @var array<string, mixed> $valuesInput */
        $fields = $this->decodeFields(Arr::str($form, 'fields_json'));
        $values = $this->validateValues($fields, $valuesInput);
        $ipHash = $this->hashIp($ip);
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        $valuesJson = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($valuesJson)) {
            throw new \RuntimeException('Submission could not be encoded');
        }
        $this->storeSubmission($form, [
            'id' => $id,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'form_id' => Arr::str($form, 'id'),
            'form_slug' => Arr::str($form, 'slug'),
            'values_json' => $valuesJson,
            'status' => 'new',
            'locale' => $scope->locale,
            'ip_hash' => $ipHash,
            'notification_status' => 'not_requested',
            'created_at' => $now,
            'updated_at' => $now,
        ], $ipHash);
        $notificationStatus = $this->notify($scope, $form, $fields, $values, $id);
        if ($notificationStatus !== 'not_requested') {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_form_builder_submissions SET notification_status = ? WHERE id = ?'
            );
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute([$notificationStatus, $id]);
            }
        }
        $successMessage = Arr::nullableStr($form, 'success_message');
        return [
            'accepted' => true,
            'id' => $id,
            'form_slug' => Arr::str($form, 'slug'),
            'success_message' => $successMessage,
            'notification_status' => $notificationStatus,
        ];
    }

    // -- internals: lookup -----------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    private function findForm(CommerceScope $scope, string $slug): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::FORM_COLUMNS . ' FROM ext_form_builder_forms '
            . 'WHERE store_id = ? AND channel_id = ? AND slug = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Form could not be loaded');
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $slug]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSubmission(CommerceScope $scope, string $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SUBMISSION_COLUMNS . ' FROM ext_form_builder_submissions '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Submission could not be loaded');
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function submissionWhere(
        CommerceScope $scope,
        ?string $formSlug,
        ?string $status,
        ?string $query,
    ): array {
        $where = ['store_id = ?', 'channel_id = ?'];
        $params = [$scope->storeId, $scope->channelId];
        if ($formSlug !== null && trim($formSlug) !== '') {
            $where[] = 'form_slug = ?';
            $params[] = $this->normalizeSlug($formSlug);
        }
        if ($status !== null && trim($status) !== '') {
            $status = strtolower(trim($status));
            if (!in_array($status, self::STATUSES, true)) {
                throw new \InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES));
            }
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if ($query !== null && trim($query) !== '') {
            // '!' escape works identically on MySQL and SQLite (backslash
            // is not an escape character in SQLite LIKE). CAST keeps the
            // search working when values_json is a MySQL JSON column.
            $where[] = "CAST(values_json AS CHAR) LIKE ? ESCAPE '!'";
            $params[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($query)) . '%';
        }
        return [$where, $params];
    }

    private function submissionCount(
        CommerceScope $scope,
        ?string $formSlug,
        ?string $status,
        ?string $query,
    ): int {
        [$where, $params] = $this->submissionWhere($scope, $formSlug, $status, $query);
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_form_builder_submissions WHERE ' . implode(' AND ', $where)
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Submissions could not be loaded');
        }
        $stmt->execute($params);
        $count = $stmt->fetchColumn();
        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function submissionRows(
        CommerceScope $scope,
        ?string $formSlug,
        ?string $status,
        ?string $query,
        int $limit,
        int $offset = 0,
    ): array {
        [$where, $params] = $this->submissionWhere($scope, $formSlug, $status, $query);
        $limit = max(1, min(5000, $limit));
        $offset = max(0, $offset);
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SUBMISSION_COLUMNS . ' FROM ext_form_builder_submissions WHERE '
            . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit
            . ' OFFSET ' . $offset
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Submissions could not be loaded');
        }
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * Rate-limit check + insert as one atomic step, so a parallel burst
     * from one IP cannot all pass the count check before any row lands.
     * MySQL locks the form row; SQLite takes the write lock up front.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $row
     */
    private function storeSubmission(array $form, array $row, string $ipHash): void
    {
        $insert = function () use ($form, $row, $ipHash): void {
            $this->assertRateLimit($form, $ipHash);
            Database::table('ext_form_builder_submissions')->insert($row);
        };
        $pdo = Database::connection();
        if ($pdo->inTransaction()) {
            $insert();
            return;
        }
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            Database::transaction(function () use ($form, $insert): void {
                $lock = Database::connection()->prepare(
                    'SELECT id FROM ext_form_builder_forms WHERE id = ? FOR UPDATE'
                );
                if ($lock instanceof \PDOStatement) {
                    $lock->execute([Arr::str($form, 'id')]);
                    $lock->fetchColumn();
                }
                $insert();
            });
            return;
        }
        if ($driver === 'sqlite') {
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $insert();
                $pdo->exec('COMMIT');
            } catch (\Throwable $exception) {
                $pdo->exec('ROLLBACK');
                throw $exception;
            }
            return;
        }
        $insert();
    }

    /**
     * Salted HMAC (same pattern as ConsentService): a bare SHA-256 of an
     * IPv4 address is reversible by dictionary over the address space.
     */
    private function hashIp(string $ip): string
    {
        $salt = (string) Env::get('APP_KEY', 'siro-form-builder');
        if ($salt === '') {
            $salt = 'siro-form-builder';
        }
        return hash_hmac('sha256', trim($ip), $salt);
    }

    /**
     * @param array<string, mixed> $form
     */
    private function assertRateLimit(array $form, string $ipHash): void
    {
        $limit = Arr::int($form, 'rate_limit_per_hour', self::DEFAULT_RATE_LIMIT_PER_HOUR);
        if ($limit <= 0) {
            return;
        }
        $since = date('Y-m-d H:i:s', time() - 3600);
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_form_builder_submissions '
            . 'WHERE form_id = ? AND ip_hash = ? AND created_at >= ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('Submission could not be checked');
        }
        $stmt->execute([Arr::str($form, 'id'), $ipHash, $since]);
        $count = $stmt->fetchColumn();
        if (is_numeric($count) && (int) $count >= $limit) {
            throw new FormBuilderRateLimitException(
                'Too many submissions for this form. Please try again later.'
            );
        }
    }

    /**
     * Send the notification email when (and only when) the form asks for
     * one and the core mailer is configured. Returns the honest outcome.
     *
     * @param array<string, mixed> $form
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $values
     */
    private function notify(CommerceScope $scope, array $form, array $fields, array $values, string $submissionId): string
    {
        $notifyEmail = Arr::nullableStr($form, 'notify_email');
        if ($notifyEmail === null || trim($notifyEmail) === '') {
            return 'not_requested';
        }
        if (!Mailer::isConfigured()) {
            return 'not_configured';
        }
        $lines = [
            'New submission for form "' . Arr::str($form, 'title') . '" (' . Arr::str($form, 'slug') . ')',
            'Submission: ' . $submissionId,
            '',
        ];
        foreach ($fields as $field) {
            $key = Arr::str($field, 'key');
            $label = $this->resolveLabel($this->labelsOf($field), $scope->locale, $key);
            $lines[] = $label . ': ' . $this->valueToString($values[$key] ?? null);
        }
        $sent = Mailer::send(
            trim($notifyEmail),
            '[Form Builder] New submission: ' . str_replace(["\r", "\n"], ' ', Arr::str($form, 'title')),
            implode("\n", $lines),
        );
        return $sent ? 'sent' : 'failed';
    }

    // -- internals: presentation -------------------------------------------------------

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentForm(array $row, string $locale): array
    {
        $fields = [];
        foreach ($this->decodeFields(Arr::str($row, 'fields_json')) as $field) {
            $fields[] = $this->presentField($field, $locale);
        }
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'slug' => Arr::str($row, 'slug'),
            'title' => Arr::str($row, 'title'),
            'description' => Arr::nullableStr($row, 'description'),
            'fields' => $fields,
            'published' => $this->boolValue($row['published'] ?? null),
            'notify_email' => Arr::nullableStr($row, 'notify_email'),
            'success_message' => Arr::nullableStr($row, 'success_message'),
            'rate_limit_per_hour' => Arr::int($row, 'rate_limit_per_hour', self::DEFAULT_RATE_LIMIT_PER_HOUR),
            'honeypot_field' => self::HONEYPOT_FIELD,
            'created_at' => Arr::nullableStr($row, 'created_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ];
    }

    /**
     * @param array<string, mixed> $field normalized stored field
     * @return array<string, mixed>
     */
    private function presentField(array $field, string $locale): array
    {
        $key = Arr::str($field, 'key');
        $labels = $this->labelsOf($field);
        $options = [];
        foreach ($this->optionsOf($field) as $option) {
            $value = Arr::str($option, 'value');
            $optionLabels = $this->labelsOf($option);
            $options[] = [
                'value' => $value,
                'label' => $this->resolveLabel($optionLabels, $locale, $value),
                'labels' => $optionLabels,
            ];
        }
        return [
            'key' => $key,
            'type' => Arr::str($field, 'type', 'text'),
            'required' => $this->boolValue($field['required'] ?? null),
            'label' => $this->resolveLabel($labels, $locale, $key),
            'labels' => $labels,
            'placeholder' => Arr::nullableStr($field, 'placeholder'),
            'help_text' => Arr::nullableStr($field, 'help_text'),
            'options' => $options,
            'min_length' => $this->nullableInt($field['min_length'] ?? null),
            'max_length' => $this->nullableInt($field['max_length'] ?? null),
            'pattern' => Arr::nullableStr($field, 'pattern'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSubmission(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'form_id' => Arr::str($row, 'form_id'),
            'form_slug' => Arr::str($row, 'form_slug'),
            'values' => $this->decodeValues(Arr::str($row, 'values_json')),
            'status' => Arr::str($row, 'status', 'new'),
            'locale' => Arr::str($row, 'locale', 'en'),
            'notification_status' => Arr::str($row, 'notification_status', 'not_requested'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ];
    }

    /**
     * @param array<string, string> $labels
     */
    private function resolveLabel(array $labels, string $locale, string $fallback): string
    {
        $locale = strtolower(trim($locale));
        if (($labels[$locale] ?? '') !== '') {
            return $labels[$locale];
        }
        if (($labels['en'] ?? '') !== '') {
            return $labels['en'];
        }
        foreach (self::LOCALES as $candidate) {
            if (($labels[$candidate] ?? '') !== '') {
                return $labels[$candidate];
            }
        }
        return $fallback;
    }

    // -- internals: field definitions ----------------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     * @return list<array<string, mixed>>
     */
    private function fieldsField(array $data, ?array $current): array
    {
        if (!array_key_exists('fields', $data) || $data['fields'] === null) {
            if ($current !== null) {
                return $this->decodeFields(Arr::str($current, 'fields_json'));
            }
            throw new \InvalidArgumentException('fields is required');
        }
        $raw = $data['fields'];
        if (!is_array($raw) || $raw === []) {
            throw new \InvalidArgumentException('fields must be a non-empty list');
        }
        if (count($raw) > self::MAX_FIELDS) {
            throw new \InvalidArgumentException('fields must contain at most ' . self::MAX_FIELDS . ' fields');
        }
        $fields = [];
        $seen = [];
        foreach ($raw as $index => $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('fields[' . $index . '] must be an object');
            }
            /** @var array<string, mixed> $entry */
            $field = $this->normalizeField($entry, (int) $index);
            $key = Arr::str($field, 'key');
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('duplicate field key: ' . $key);
            }
            $seen[$key] = true;
            $fields[] = $field;
        }
        return $fields;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function normalizeField(array $entry, int $index): array
    {
        $key = $entry['key'] ?? null;
        if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', trim($key)) !== 1) {
            throw new \InvalidArgumentException(
                'fields[' . $index . '].key must start with a letter and use lowercase letters, digits or underscores'
            );
        }
        $key = trim($key);
        if ($key === self::HONEYPOT_FIELD) {
            throw new \InvalidArgumentException('field key ' . self::HONEYPOT_FIELD . ' is reserved');
        }
        $type = $entry['type'] ?? null;
        if (!is_string($type) || !in_array(strtolower(trim($type)), self::FIELD_TYPES, true)) {
            throw new \InvalidArgumentException(
                'fields[' . $index . '].type must be one of: ' . implode(', ', self::FIELD_TYPES)
            );
        }
        $type = strtolower(trim($type));
        $labels = $this->normalizeLabels($entry, 'fields[' . $index . ']');
        if ($labels === []) {
            throw new \InvalidArgumentException('fields[' . $index . '] needs a label in at least one locale');
        }
        $options = $this->normalizeOptions($entry, $index);
        if (in_array($type, ['select', 'radio'], true) && $options === []) {
            throw new \InvalidArgumentException('fields[' . $index . '] of type ' . $type . ' needs at least one option');
        }
        if (!in_array($type, ['select', 'radio', 'checkbox'], true) && $options !== []) {
            throw new \InvalidArgumentException('fields[' . $index . '] of type ' . $type . ' must not define options');
        }
        $minLength = $this->lengthBound($entry, 'min_length', $index);
        $maxLength = $this->lengthBound($entry, 'max_length', $index);
        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new \InvalidArgumentException('fields[' . $index . '].min_length must not exceed max_length');
        }
        $pattern = $this->patternField($entry, $index);
        return [
            'key' => $key,
            'type' => $type,
            'required' => $this->boolValue($entry['required'] ?? null),
            'labels' => $labels,
            'placeholder' => $this->optionalText($entry, 'placeholder', 191, $index),
            'help_text' => $this->optionalText($entry, 'help_text', 500, $index),
            'options' => $options,
            'min_length' => $minLength,
            'max_length' => $maxLength,
            'pattern' => $pattern,
        ];
    }

    /**
     * Accepts labels: {en, vi, ...} and/or a plain label string (stored as en).
     *
     * @param array<string, mixed> $entry
     * @return array<string, string>
     */
    private function normalizeLabels(array $entry, string $where): array
    {
        $labels = [];
        $raw = $entry['labels'] ?? null;
        if ($raw !== null) {
            if (!is_array($raw)) {
                throw new \InvalidArgumentException($where . '.labels must be an object keyed by locale');
            }
            foreach ($raw as $locale => $label) {
                if (!is_string($locale) || !in_array(strtolower($locale), self::LOCALES, true)) {
                    throw new \InvalidArgumentException(
                        $where . '.labels keys must be one of: ' . implode(', ', self::LOCALES)
                    );
                }
                if (!is_string($label) || strlen(trim($label)) > 191) {
                    throw new \InvalidArgumentException($where . '.labels.' . $locale . ' must be a string of at most 191 characters');
                }
                if (trim($label) !== '') {
                    $labels[strtolower($locale)] = trim($label);
                }
            }
        }
        $label = $entry['label'] ?? null;
        if ($label !== null) {
            if (!is_string($label) || strlen(trim($label)) > 191) {
                throw new \InvalidArgumentException($where . '.label must be a string of at most 191 characters');
            }
            if (trim($label) !== '' && !isset($labels['en'])) {
                $labels['en'] = trim($label);
            }
        }
        return $labels;
    }

    /**
     * Accepts options as strings or {value, label|labels} objects.
     *
     * @param array<string, mixed> $entry
     * @return list<array<string, mixed>>
     */
    private function normalizeOptions(array $entry, int $index): array
    {
        $raw = $entry['options'] ?? null;
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('fields[' . $index . '].options must be a list');
        }
        if (count($raw) > self::MAX_OPTIONS) {
            throw new \InvalidArgumentException('fields[' . $index . '].options must contain at most ' . self::MAX_OPTIONS . ' options');
        }
        $options = [];
        $seen = [];
        foreach ($raw as $optionIndex => $option) {
            if (is_string($option)) {
                $option = ['value' => trim($option), 'label' => trim($option)];
            }
            if (!is_array($option)) {
                throw new \InvalidArgumentException('fields[' . $index . '].options[' . $optionIndex . '] must be a string or object');
            }
            /** @var array<string, mixed> $option */
            $value = $option['value'] ?? null;
            if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > 191) {
                throw new \InvalidArgumentException(
                    'fields[' . $index . '].options[' . $optionIndex . '].value must be a non-empty string of at most 191 characters'
                );
            }
            $value = trim($value);
            if (isset($seen[$value])) {
                throw new \InvalidArgumentException('fields[' . $index . '] has duplicate option value: ' . $value);
            }
            $seen[$value] = true;
            $labels = $this->normalizeLabels($option, 'fields[' . $index . '].options[' . $optionIndex . ']');
            if ($labels === []) {
                $labels = ['en' => $value];
            }
            $options[] = ['value' => $value, 'labels' => $labels];
        }
        return $options;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function lengthBound(array $entry, string $field, int $index): ?int
    {
        if (!array_key_exists($field, $entry) || $entry[$field] === null || $entry[$field] === '') {
            return null;
        }
        $value = $entry[$field];
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException('fields[' . $index . '].' . $field . ' must be a non-negative integer');
        }
        $bound = (int) $value;
        if ($field === 'max_length' && $bound < 1) {
            throw new \InvalidArgumentException('fields[' . $index . '].max_length must be at least 1');
        }
        if ($bound > 10000) {
            throw new \InvalidArgumentException('fields[' . $index . '].' . $field . ' must be at most 10000');
        }
        return $bound;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function patternField(array $entry, int $index): ?string
    {
        $pattern = $entry['pattern'] ?? null;
        if ($pattern === null || $pattern === '') {
            return null;
        }
        if (!is_string($pattern) || strlen($pattern) > 200) {
            throw new \InvalidArgumentException('fields[' . $index . '].pattern must be a string of at most 200 characters');
        }
        if (str_contains($pattern, "\x1F") || $this->patternIsUnsafe($pattern)) {
            throw new \InvalidArgumentException(
                'fields[' . $index . '].pattern is too complex (nested or ambiguous quantifiers are not allowed)'
            );
        }
        if (@preg_match($this->compilePattern($pattern), '') === false) {
            throw new \InvalidArgumentException('fields[' . $index . '].pattern is not a valid regular expression');
        }
        return $pattern;
    }

    /**
     * Full-match semantics, matching the HTML pattern attribute the
     * storefront renders (implicitly anchored). The \x1F delimiter
     * cannot appear in an accepted pattern, so no escaping is needed
     * and patterns containing '/' keep working.
     */
    private function compilePattern(string $pattern): string
    {
        return "\x1F^(?:" . $pattern . ")$\x1Fu";
    }

    /**
     * Reject the classic catastrophic-backtracking shapes at save time:
     * a quantified group that itself contains a quantifier ((a+)+,
     * (.*)*) or an alternation whose branches share a prefix ((a|aa)+),
     * plus backreferences. Patterns are merchant-authored but evaluated
     * on public submissions.
     */
    private function patternIsUnsafe(string $pattern): bool
    {
        if (preg_match('/\\\\[1-9]|\(\?P=/', $pattern) === 1) {
            return true;
        }
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            if ($pattern[$i] === '\\') {
                $i++;
                continue;
            }
            if ($pattern[$i] !== '(') {
                continue;
            }
            $depth = 1;
            $inClass = false;
            $inner = '';
            $j = $i + 1;
            for (; $j < $length; $j++) {
                $char = $pattern[$j];
                if ($char === '\\') {
                    $inner .= substr($pattern, $j, 2);
                    $j++;
                    continue;
                }
                if ($char === '[') {
                    $inClass = true;
                } elseif ($char === ']') {
                    $inClass = false;
                } elseif (!$inClass && $char === '(') {
                    $depth++;
                } elseif (!$inClass && $char === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
                $inner .= $char;
            }
            if ($depth !== 0) {
                return false;
            }
            $next = $pattern[$j + 1] ?? '';
            if ($next !== '+' && $next !== '*' && $next !== '{') {
                continue;
            }
            $body = preg_replace('/^\?[imsxuU-]*:/', '', $inner) ?? $inner;
            // Strip nested group prefixes so their '?' is not mistaken
            // for a quantifier; any remaining unescaped quantifier
            // (including '?', which lets the group match empty: (a?)+)
            // inside a quantified group is a backtracking hazard.
            $stripped = preg_replace('/\(\?[imsxuU-]*(?::|=|!|<=|<!|\))/', '(', $body) ?? $body;
            if (preg_match('/(?<!\\\\)[+*?]|(?<!\\\\)\{\d/', $stripped) === 1) {
                return true;
            }
            if (str_contains($body, '|')) {
                $branches = array_map(static fn (string $b): string => ltrim($b, '^'), explode('|', $body));
                foreach ($branches as $a) {
                    // An empty branch ((a|)+) or a duplicated branch
                    // ((a|a)+) makes the quantified group ambiguous.
                    if ($a === '' || count(array_keys($branches, $a, true)) > 1) {
                        return true;
                    }
                    foreach ($branches as $b) {
                        if ($a !== $b && str_starts_with($b, $a)) {
                            return true;
                        }
                    }
                }
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function optionalText(array $entry, string $field, int $max, int $index): ?string
    {
        $value = $entry[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new \InvalidArgumentException('fields[' . $index . '].' . $field . ' must be a string of at most ' . $max . ' characters');
        }
        return trim($value);
    }

    // -- internals: submission validation ------------------------------------------------

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $input
     * @return array<string, mixed> normalized values keyed by field key
     */
    private function validateValues(array $fields, array $input): array
    {
        $known = [];
        foreach ($fields as $field) {
            $known[Arr::str($field, 'key')] = true;
        }
        foreach (array_keys($input) as $key) {
            if (!isset($known[$key])) {
                throw new \InvalidArgumentException('unknown field: ' . $key);
            }
        }
        $values = [];
        foreach ($fields as $field) {
            $key = Arr::str($field, 'key');
            $type = Arr::str($field, 'type', 'text');
            $required = $this->boolValue($field['required'] ?? null);
            $raw = $input[$key] ?? null;
            if ($type === 'checkbox' && $this->optionsOf($field) === []) {
                $checked = $this->boolValue($raw);
                if ($required && !$checked) {
                    throw new \InvalidArgumentException($key . ' is required');
                }
                $values[$key] = $checked;
                continue;
            }
            if ($type === 'checkbox') {
                $selected = $this->checkboxValues($field, $raw);
                if ($required && $selected === []) {
                    throw new \InvalidArgumentException($key . ' is required');
                }
                $values[$key] = $selected;
                continue;
            }
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if ($required) {
                    throw new \InvalidArgumentException($key . ' is required');
                }
                $values[$key] = null;
                continue;
            }
            if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
                throw new \InvalidArgumentException($key . ' must be a string');
            }
            $value = trim((string) $raw);
            $this->validateScalar($field, $type, $value);
            $values[$key] = $value;
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function validateScalar(array $field, string $type, string $value): void
    {
        $key = Arr::str($field, 'key');
        $maxDefault = $type === 'textarea' ? 5000 : 1000;
        $maxLength = $this->nullableInt($field['max_length'] ?? null) ?? $maxDefault;
        $minLength = $this->nullableInt($field['min_length'] ?? null);
        $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
        if ($minLength !== null && $length < $minLength) {
            throw new \InvalidArgumentException($key . ' must be at least ' . $minLength . ' characters');
        }
        if ($length > $maxLength) {
            throw new \InvalidArgumentException($key . ' must be at most ' . $maxLength . ' characters');
        }
        if ($type === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException($key . ' must be a valid email address');
        }
        if ($type === 'phone' && preg_match('/^[+0-9][0-9\s().-]{5,19}$/', $value) !== 1) {
            throw new \InvalidArgumentException($key . ' must be a valid phone number');
        }
        if ($type === 'date') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($date === false || $date->format('Y-m-d') !== $value) {
                throw new \InvalidArgumentException($key . ' must be a valid date (YYYY-MM-DD)');
            }
        }
        if (in_array($type, ['select', 'radio'], true)) {
            $allowed = [];
            foreach ($this->optionsOf($field) as $option) {
                $allowed[] = Arr::str($option, 'value');
            }
            if (!in_array($value, $allowed, true)) {
                throw new \InvalidArgumentException($key . ' must be one of the defined options');
            }
        }
        $pattern = Arr::nullableStr($field, 'pattern');
        if ($pattern !== null && $pattern !== '') {
            $previous = ini_set('pcre.backtrack_limit', '100000');
            try {
                $matched = @preg_match($this->compilePattern($pattern), $value);
            } finally {
                if (is_string($previous)) {
                    ini_set('pcre.backtrack_limit', $previous);
                }
            }
            if ($matched !== 1) {
                throw new \InvalidArgumentException($key . ' does not match the required format');
            }
        }
    }

    /**
     * @param array<string, mixed> $field
     * @return list<string>
     */
    private function checkboxValues(array $field, mixed $raw): array
    {
        $key = Arr::str($field, 'key');
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $raw = [$raw];
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException($key . ' must be a list of option values');
        }
        $allowed = [];
        foreach ($this->optionsOf($field) as $option) {
            $allowed[] = Arr::str($option, 'value');
        }
        $selected = [];
        foreach ($raw as $entry) {
            if (!is_string($entry) || !in_array(trim($entry), $allowed, true)) {
                throw new \InvalidArgumentException($key . ' must only contain defined options');
            }
            $value = trim($entry);
            if (!in_array($value, $selected, true)) {
                $selected[] = $value;
            }
        }
        return $selected;
    }

    // -- internals: decoding + scalar helpers ----------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeFields(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $fields = [];
        foreach ($decoded as $field) {
            if (is_array($field)) {
                /** @var array<string, mixed> $field */
                $fields[] = $field;
            }
        }
        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeValues(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, string>
     */
    private function labelsOf(array $field): array
    {
        $raw = $field['labels'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $labels = [];
        foreach ($raw as $locale => $label) {
            if (is_string($locale) && is_string($label) && $label !== '') {
                $labels[$locale] = $label;
            }
        }
        return $labels;
    }

    /**
     * @param array<string, mixed> $field
     * @return list<array<string, mixed>>
     */
    private function optionsOf(array $field): array
    {
        $raw = $field['options'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $options = [];
        foreach ($raw as $option) {
            if (is_array($option)) {
                /** @var array<string, mixed> $option */
                $options[] = $option;
            }
        }
        return $options;
    }

    private function valueToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $entry) {
                if (is_string($entry) || is_int($entry)) {
                    $parts[] = (string) $entry;
                }
            }
            return implode('; ', $parts);
        }
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    /**
     * @param list<string> $cells
     */
    private function csvLine(array $cells): string
    {
        $escaped = [];
        foreach ($cells as $cell) {
            $trimmed = ltrim($cell, " \t\r\n");
            if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', '|'], true)) {
                $cell = "'" . $cell;
            }
            $escaped[] = '"' . str_replace('"', '""', $cell) . '"';
        }
        return implode(',', $escaped);
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }

    private function normalizeSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $slug) !== 1) {
            throw new \InvalidArgumentException('slug must be 1-80 lowercase letters, digits or dashes');
        }
        return $slug;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function slugField(array $data): string
    {
        $value = $data['slug'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('slug is required');
        }
        return $this->normalizeSlug($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function stringField(array $data, string $field, ?array $current, string $default, int $max): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? Arr::str($current, $field, $default) : $default;
        }
        $value = $data[$field];
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new \InvalidArgumentException($field . ' must be a string of at most ' . $max . ' characters');
        }
        return trim($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function nullableStringField(array $data, string $field, ?array $current, int $max): ?string
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? Arr::nullableStr($current, $field) : null;
        }
        $value = $data[$field];
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen(trim($value)) > $max) {
            throw new \InvalidArgumentException($field . ' must be a string of at most ' . $max . ' characters');
        }
        return trim($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function notifyEmailField(array $data, ?array $current): ?string
    {
        $email = $this->nullableStringField($data, 'notify_email', $current, 191);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('notify_email must be a valid email address');
        }
        return $email;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function rateLimitField(array $data, ?array $current): int
    {
        if (!array_key_exists('rate_limit_per_hour', $data) || $data['rate_limit_per_hour'] === null) {
            return $current !== null
                ? Arr::int($current, 'rate_limit_per_hour', self::DEFAULT_RATE_LIMIT_PER_HOUR)
                : self::DEFAULT_RATE_LIMIT_PER_HOUR;
        }
        $value = $data['rate_limit_per_hour'];
        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException('rate_limit_per_hour must be an integer (0 disables the limit)');
        }
        $limit = (int) $value;
        if ($limit < 0 || $limit > 1000) {
            throw new \InvalidArgumentException('rate_limit_per_hour must be between 0 and 1000');
        }
        return $limit;
    }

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
}
