<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ReturnsRma;

use App\Modules\Extension\Application\ExtensionScope;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Returns & RMA (siro/returns-rma): guest-safe return/exchange requests.
 *
 * A shopper (guest or signed in) opens a request with the order number
 * plus the email on that order. Core has a safe lookup path for this —
 * `orders.number` + `orders.guest_email` (or the owning customer's
 * email) inside the store/channel scope, the same check the GDPR
 * plugin's guest flow uses — so the request is only stored after the
 * pair matches, and every mismatch (unknown number, wrong email, other
 * store/channel) fails with one generic message that reveals nothing
 * about which part was wrong. No order data is ever returned to the
 * shopper: the public payload carries only the RMA code, the state and
 * what the shopper themselves submitted.
 *
 * State machine: requested -> approved/rejected -> received ->
 * refunded/closed (close is also allowed from requested/approved/
 * received/rejected, e.g. an exchange handled offline). Every
 * transition is audit-logged in ext_returns_rma_events. The refund
 * itself is executed by core/admin finance flows — this plugin records
 * the decision, it never moves money.
 *
 * Every query is filtered by store_id + channel_id (ExtensionScope).
 */
final class ReturnsRmaService
{
    public const EXTENSION_ID = 'siro/returns-rma';

    public const DEFAULT_RETURN_WINDOW_DAYS = 30;
    public const MIN_RETURN_WINDOW_DAYS = 1;
    public const MAX_RETURN_WINDOW_DAYS = 365;
    public const MAX_INSTRUCTIONS = 2000;
    public const MAX_ITEMS = 20;
    public const MAX_ITEM_NAME = 255;
    public const MAX_ITEM_QTY = 999;
    public const MAX_NOTE = 2000;

    /** @var list<string> Reason allowlist (storefront localises these). */
    public const REASONS = ['damaged', 'wrong-item', 'size', 'change-of-mind', 'other'];

    /** @var list<string> */
    public const STATES = ['requested', 'approved', 'rejected', 'received', 'refunded', 'closed'];

    /** @var list<string> States that still count as an open request. */
    public const OPEN_STATES = ['requested', 'approved', 'received'];

    /**
     * Admin action -> [allowed from-states, target state].
     *
     * @var array<string, array{0: list<string>, 1: string}>
     */
    private const TRANSITIONS = [
        'approve' => [['requested'], 'approved'],
        'reject' => [['requested'], 'rejected'],
        'receive' => [['approved'], 'received'],
        'refund' => [['received'], 'refunded'],
        'close' => [['requested', 'approved', 'rejected', 'received', 'refunded'], 'closed'],
    ];

    // ------------------------------------------------------------- shopper

    /**
     * Public storefront payload: whether the form renders, the return
     * window and the merchant instructions (empty = storefront falls
     * back to its localised default text).
     *
     * @return array{enabled: bool, return_window_days: int, instructions: string, reasons: list<string>}
     */
    public function publicData(CommerceScope $scope): array
    {
        $settings = $this->settingsForScope($scope);
        return [
            'enabled' => $settings['enabled'],
            'return_window_days' => $settings['return_window_days'],
            'instructions' => $settings['instructions'],
            'reasons' => self::REASONS,
        ];
    }

    /**
     * Create a return request after verifying order number + email
     * against the scoped core order. Throws InvalidArgumentException
     * with a generic message when the pair does not match (no order
     * existence leak), and specific messages only after the pair has
     * matched (return window closed, duplicate open request).
     *
     * @return array<string, mixed> Public presentation incl. the RMA code.
     */
    public function createRequest(
        CommerceScope $scope,
        string $orderNumber,
        string $email,
        string $reason,
        mixed $items,
        string $note = ''
    ): array {
        $settings = $this->settingsForScope($scope);
        if ($settings['enabled'] === false) {
            throw new \RuntimeException('Returns are disabled for this store');
        }
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '' || mb_strlen($orderNumber) > 32) {
            throw new \InvalidArgumentException('An order number is required');
        }
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('A valid email is required');
        }
        $reason = strtolower(trim($reason));
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('reason must be one of: ' . implode(', ', self::REASONS));
        }
        $normalizedItems = $this->normalizeItems($items);
        $note = trim($note);
        if (mb_strlen($note) > self::MAX_NOTE) {
            throw new \InvalidArgumentException('note must be at most ' . self::MAX_NOTE . ' characters');
        }

        $scopeRow = ExtensionScope::fromScope($scope);
        $order = $this->verifiedOrder($scopeRow, $orderNumber, $email);

        $orderCreatedAt = Arr::str($order, 'created_at');
        $orderTs = $orderCreatedAt === '' ? false : strtotime($orderCreatedAt);
        if ($orderTs !== false && $orderTs + $settings['return_window_days'] * 86400 < time()) {
            throw new \InvalidArgumentException('The return window for this order has closed');
        }

        $emailHash = hash('sha256', $email);
        $existing = $this->openRequestForOrder($scopeRow, $orderNumber, $emailHash);
        if ($existing !== null) {
            throw new \InvalidArgumentException(
                'An open return request already exists for this order: ' . Arr::str($existing, 'rma_code')
            );
        }

        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        $rmaCode = $this->newRmaCode($scopeRow);
        $customerId = Arr::str($order, 'customer_id');
        Database::table('ext_returns_rma_requests')->insert([
            'id' => $id,
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'rma_code' => $rmaCode,
            'order_id' => Arr::str($order, 'id'),
            'order_number' => $orderNumber,
            'customer_id' => $customerId === '' ? null : $customerId,
            'email' => $email,
            'email_hash' => $emailHash,
            'reason' => $reason,
            'items_json' => json_encode($normalizedItems, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'note' => $note === '' ? null : $note,
            'state' => 'requested',
            'verified' => 1,
            'admin_note' => null,
            'rejection_reason' => null,
            'decided_at' => null,
            'received_at' => null,
            'refunded_at' => null,
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->auditEvent($scopeRow, $id, 'shopper', null, 'requested', 'Return request submitted (' . $reason . ')');
        $row = $this->findScoped($scopeRow, $id);
        if ($row === null) {
            throw new \RuntimeException('Return request could not be created');
        }
        $presented = $this->presentPublic($row);
        $presented['instructions'] = $settings['instructions'];
        $presented['return_window_days'] = $settings['return_window_days'];
        return $presented;
    }

    /**
     * Status lookup by RMA code + email. Any mismatch (unknown code,
     * wrong email, other scope) returns null so the caller answers one
     * generic 404 — the lookup never confirms a code exists.
     *
     * @return array<string, mixed>|null
     */
    public function statusFor(CommerceScope $scope, string $rmaCode, string $email): ?array
    {
        $rmaCode = strtoupper(trim($rmaCode));
        $email = strtolower(trim($email));
        if ($rmaCode === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->firstRow(
            'SELECT * FROM ext_returns_rma_requests WHERE store_id = ? AND channel_id = ? AND rma_code = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $rmaCode]
        );
        if ($row === null) {
            return null;
        }
        if (!hash_equals(Arr::str($row, 'email_hash'), hash('sha256', $email))) {
            return null;
        }
        $presented = $this->presentPublic($row);
        $settings = $this->settingsForScope($scope);
        $presented['instructions'] = $settings['instructions'];
        $presented['return_window_days'] = $settings['return_window_days'];
        return $presented;
    }

    // --------------------------------------------------------------- admin

    /**
     * Admin overview stats for the scope.
     *
     * @return array{stats: list<array{label: string, value: int}>}
     */
    public function overview(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        [$where, $params] = ExtensionScope::where($scopeRow);
        $stats = [];
        $open = 0;
        foreach (self::STATES as $state) {
            $count = $this->countScoped($where, $params, $state);
            if (in_array($state, self::OPEN_STATES, true)) {
                $open += $count;
            }
            $stats[] = ['label' => ucfirst($state), 'value' => $count];
        }
        array_unshift($stats, ['label' => 'Open requests', 'value' => $open]);
        return ['stats' => $stats];
    }

    /**
     * Admin queue table (open first, then newest). Rows carry the id so
     * the panel can call the detail/transition endpoints.
     *
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function requestsTable(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $rows = Database::select(
            "SELECT * FROM ext_returns_rma_requests WHERE store_id = ? AND channel_id = ? "
            . "ORDER BY CASE WHEN state IN ('requested', 'approved', 'received') THEN 0 ELSE 1 END, created_at DESC, id DESC LIMIT 100",
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        $columns = [
            ['key' => 'rma_code', 'label' => 'RMA code'],
            ['key' => 'order_number', 'label' => 'Order'],
            ['key' => 'email', 'label' => 'Email'],
            ['key' => 'reason', 'label' => 'Reason'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'verified', 'label' => 'Verified'],
            ['key' => 'created_at', 'label' => 'Submitted at'],
        ];
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => Arr::str($row, 'id'),
                'rma_code' => Arr::str($row, 'rma_code'),
                'order_number' => Arr::str($row, 'order_number'),
                'email' => Arr::str($row, 'email'),
                'reason' => Arr::str($row, 'reason'),
                'state' => Arr::str($row, 'state'),
                'verified' => Arr::int($row, 'verified') === 1 ? 'Yes' : 'No',
                'created_at' => Arr::str($row, 'created_at'),
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $out]];
    }

    /**
     * Admin detail: full request + audit trail. Null when the request
     * does not exist in this scope (cross-scope ids look absent).
     *
     * @return array<string, mixed>|null
     */
    public function requestDetail(CommerceScope $scope, string $requestId): ?array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->findScoped($scopeRow, $requestId);
        if ($row === null) {
            return null;
        }
        $detail = $this->presentAdmin($row);
        $events = Database::select(
            'SELECT id, actor, from_state, to_state, note, created_at FROM ext_returns_rma_events '
            . 'WHERE store_id = ? AND channel_id = ? AND request_id = ? ORDER BY created_at ASC, id ASC LIMIT 200',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $requestId]
        );
        $detail['events'] = array_values(array_filter($events, 'is_array'));
        return $detail;
    }

    /**
     * Run one admin transition. Null only when the request does not
     * exist in this scope; an existing request in a state the action
     * cannot run from throws (illegal transitions are 422, not 404 —
     * the GDPR plugin's convention). Reject requires a reason, which
     * the shopper sees on the status lookup.
     *
     * @return array<string, mixed>|null
     */
    public function transition(
        CommerceScope $scope,
        string $requestId,
        string $action,
        string $adminActor,
        string $note = ''
    ): ?array {
        $action = strtolower(trim($action));
        if (!isset(self::TRANSITIONS[$action])) {
            throw new \InvalidArgumentException(
                'action must be one of: ' . implode(', ', array_keys(self::TRANSITIONS))
            );
        }
        $note = trim($note);
        if (mb_strlen($note) > self::MAX_NOTE) {
            throw new \InvalidArgumentException('note must be at most ' . self::MAX_NOTE . ' characters');
        }
        if ($action === 'reject' && $note === '') {
            throw new \InvalidArgumentException('A rejection reason is required');
        }
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->findScoped($scopeRow, $requestId);
        if ($row === null) {
            return null;
        }
        [$fromStates, $toState] = self::TRANSITIONS[$action];
        $from = Arr::str($row, 'state');
        if (!in_array($from, $fromStates, true)) {
            throw new \InvalidArgumentException(
                'Return request cannot be ' . $this->pastTense($action) . ' in state ' . $from
            );
        }
        $now = date('Y-m-d H:i:s');
        $extra = '';
        $params = [$toState, $now];
        if ($action === 'approve' || $action === 'reject') {
            $extra .= ', decided_at = ?';
            $params[] = $now;
        }
        if ($action === 'reject') {
            $extra .= ', rejection_reason = ?';
            $params[] = mb_substr($note, 0, 255);
        }
        if ($action === 'receive') {
            $extra .= ', received_at = ?';
            $params[] = $now;
        }
        if ($action === 'refund') {
            $extra .= ', refunded_at = ?';
            $params[] = $now;
        }
        if ($action === 'close') {
            $extra .= ', closed_at = ?';
            $params[] = $now;
        }
        if ($note !== '' && $action !== 'reject') {
            $extra .= ', admin_note = ?';
            $params[] = $note;
        }
        $params[] = $requestId;
        $params[] = $scopeRow['store_id'];
        $params[] = $scopeRow['channel_id'];
        $params[] = $from;
        $this->exec(
            'UPDATE ext_returns_rma_requests SET state = ?, updated_at = ?' . $extra
            . ' WHERE id = ? AND store_id = ? AND channel_id = ? AND state = ?',
            $params
        );
        $this->auditEvent(
            $scopeRow,
            $requestId,
            $adminActor,
            $from,
            $toState,
            $note === '' ? 'Request ' . $this->pastTense($action) : $note
        );
        $updated = $this->findScoped($scopeRow, $requestId);
        return $updated === null ? null : $this->presentAdmin($updated);
    }

    // ------------------------------------------------------------ settings

    /**
     * @return array{enabled: bool, return_window_days: int, instructions: string}
     */
    public function settingsForScope(CommerceScope $scope): array
    {
        return $this->settingsRow(ExtensionScope::fromScope($scope));
    }

    /** @return array<string, mixed> Admin settings incl. the panel table. */
    public function settings(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->firstRow(
            'SELECT * FROM ext_returns_rma_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        $settings = $row === null ? $this->settingsRow($scopeRow) : $this->presentSettings($row);
        $result = array_merge([
            'id' => $row === null ? null : Arr::str($row, 'id'),
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
        ], $settings);
        $result['table'] = [
            'columns' => [
                ['key' => 'enabled', 'label' => 'Enabled'],
                ['key' => 'return_window_days', 'label' => 'Return window (days)'],
                ['key' => 'instructions', 'label' => 'Instructions'],
            ],
            'rows' => [[
                'enabled' => $settings['enabled'] ? 'Enabled' : 'Disabled',
                'return_window_days' => (string) $settings['return_window_days'],
                'instructions' => $settings['instructions'],
            ]],
        ];
        return $result;
    }

    /**
     * Partial upsert: missing fields keep the current value (or the
     * default), so replaying the same body returns the same row.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $current = $this->settingsRow($scopeRow);
        $enabled = array_key_exists('enabled', $data)
            ? $this->normalizeEnabled($data['enabled'])
            : $current['enabled'];
        $window = array_key_exists('return_window_days', $data)
            ? $this->normalizeWindow($data['return_window_days'])
            : $current['return_window_days'];
        $instructions = array_key_exists('instructions', $data)
            ? $this->normalizeInstructions($data['instructions'])
            : $current['instructions'];

        $now = date('Y-m-d H:i:s');
        $existing = $this->firstRow(
            'SELECT * FROM ext_returns_rma_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($existing !== null) {
            $this->exec(
                'UPDATE ext_returns_rma_settings SET enabled = ?, return_window_days = ?, instructions = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?',
                [
                    $enabled ? 1 : 0,
                    $window,
                    $instructions === '' ? null : $instructions,
                    $now,
                    $scopeRow['store_id'],
                    $scopeRow['channel_id'],
                    Arr::str($existing, 'id'),
                ]
            );
            return $this->settings($scope);
        }
        try {
            Database::table('ext_returns_rma_settings')->insert([
                'id' => Ids::new(),
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'enabled' => $enabled ? 1 : 0,
                'return_window_days' => $window,
                'instructions' => $instructions === '' ? null : $instructions,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            $winner = $this->firstRow(
                'SELECT * FROM ext_returns_rma_settings WHERE store_id = ? AND channel_id = ?',
                [$scopeRow['store_id'], $scopeRow['channel_id']]
            );
            if ($winner === null) {
                throw new \RuntimeException('Returns settings could not be saved', 0, $exception);
            }
            return $this->settings($scope);
        }
        return $this->settings($scope);
    }

    /** Seed the defaults row for a scope on first enable (idempotent). */
    public function seedSettings(CommerceScope $scope): void
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        if ($this->firstRow(
            'SELECT id FROM ext_returns_rma_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        ) !== null) {
            return;
        }
        $this->saveSettings($scope, [
            'enabled' => true,
            'return_window_days' => self::DEFAULT_RETURN_WINDOW_DAYS,
            'instructions' => '',
        ]);
    }

    // -------------------------------------------------------- presentation

    /**
     * Shopper-facing presentation: only the RMA code, state and what
     * the shopper submitted. Never the email hash, internal ids or
     * order data.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentPublic(array $row): array
    {
        return [
            'rma_code' => Arr::str($row, 'rma_code'),
            'order_number' => Arr::str($row, 'order_number'),
            'reason' => Arr::str($row, 'reason'),
            'items' => $this->decodeItems($row),
            'state' => Arr::str($row, 'state'),
            'rejection_reason' => Arr::nullableStr($row, 'rejection_reason'),
            'admin_note' => Arr::nullableStr($row, 'admin_note'),
            'created_at' => Arr::str($row, 'created_at'),
            'updated_at' => Arr::str($row, 'updated_at'),
        ];
    }

    /**
     * Admin presentation: the full operational record (contact email
     * included — the admin needs it; the queue is capability-gated).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentAdmin(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'rma_code' => Arr::str($row, 'rma_code'),
            'order_id' => Arr::nullableStr($row, 'order_id'),
            'order_number' => Arr::str($row, 'order_number'),
            'customer_id' => Arr::nullableStr($row, 'customer_id'),
            'email' => Arr::str($row, 'email'),
            'reason' => Arr::str($row, 'reason'),
            'items' => $this->decodeItems($row),
            'note' => Arr::nullableStr($row, 'note'),
            'state' => Arr::str($row, 'state'),
            'verified' => Arr::int($row, 'verified') === 1,
            'admin_note' => Arr::nullableStr($row, 'admin_note'),
            'rejection_reason' => Arr::nullableStr($row, 'rejection_reason'),
            'decided_at' => Arr::nullableStr($row, 'decided_at'),
            'received_at' => Arr::nullableStr($row, 'received_at'),
            'refunded_at' => Arr::nullableStr($row, 'refunded_at'),
            'closed_at' => Arr::nullableStr($row, 'closed_at'),
            'created_at' => Arr::str($row, 'created_at'),
            'updated_at' => Arr::str($row, 'updated_at'),
        ];
    }

    // -------------------------------------------------------------- helpers

    /**
     * The scoped core order, but only when the email matches the order
     * (guest_email, or the owning customer's email for account orders).
     * Every failure is the same generic message: the caller must not
     * learn whether the number exists, belongs to another scope, or
     * the email was wrong.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>
     */
    private function verifiedOrder(array $scopeRow, string $orderNumber, string $email): array
    {
        $order = $this->firstRow(
            'SELECT id, number, customer_id, guest_email, created_at FROM orders '
            . 'WHERE number = ? AND store_id = ? AND channel_id = ?',
            [$orderNumber, $scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($order === null) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        $orderEmail = strtolower(trim(Arr::str($order, 'guest_email')));
        if ($orderEmail === '') {
            $customerId = Arr::str($order, 'customer_id');
            if ($customerId !== '') {
                $customer = $this->firstRow('SELECT email FROM customers WHERE id = ?', [$customerId]);
                $orderEmail = $customer === null ? '' : strtolower(trim(Arr::str($customer, 'email')));
            }
        }
        if ($orderEmail === '' || !hash_equals($orderEmail, $email)) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        return $order;
    }

    /**
     * Items accept a free-text description (one item per line, qty 1)
     * or a structured list of strings / {name, qty} objects. Stored
     * normalised as [{name, qty}].
     *
     * @return list<array{name: string, qty: int}>
     */
    private function normalizeItems(mixed $items): array
    {
        if (is_string($items)) {
            $lines = preg_split('/\R/', $items) ?: [];
            $items = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
        }
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            throw new \InvalidArgumentException('items must describe at least one item');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('items may contain at most ' . self::MAX_ITEMS . ' entries');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $name = trim($item);
                $qty = 1;
            } elseif (is_array($item)) {
                /** @var array<string, mixed> $itemRow */
                $itemRow = $item;
                $name = trim(Arr::str($itemRow, 'name'));
                $qty = Arr::int($itemRow, 'qty', 1);
            } else {
                throw new \InvalidArgumentException('items must contain only strings or {name, qty} objects');
            }
            if ($name === '' || mb_strlen($name) > self::MAX_ITEM_NAME) {
                throw new \InvalidArgumentException('each item name must be between 1 and ' . self::MAX_ITEM_NAME . ' characters');
            }
            if ($qty < 1 || $qty > self::MAX_ITEM_QTY) {
                throw new \InvalidArgumentException('each item qty must be between 1 and ' . self::MAX_ITEM_QTY);
            }
            $normalized[] = ['name' => $name, 'qty' => $qty];
        }
        return $normalized;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{name: string, qty: int}>
     */
    private function decodeItems(array $row): array
    {
        $raw = Arr::str($row, 'items_json');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $items = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            /** @var array<string, mixed> $itemRow */
            $itemRow = $item;
            $name = Arr::str($itemRow, 'name');
            if ($name === '') {
                continue;
            }
            $items[] = ['name' => $name, 'qty' => max(1, Arr::int($itemRow, 'qty', 1))];
        }
        return $items;
    }

    /**
     * Human RMA code: RMA- plus 10 chars from an unambiguous alphabet
     * (no 0/O/1/I/L). The status lookup also requires the email, so the
     * code alone is never a credential.
     *
     * @param array{store_id: string, channel_id: string} $scopeRow
     */
    private function newRmaCode(array $scopeRow): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $length = strlen($alphabet);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = 'RMA-';
            $bytes = random_bytes(10);
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[ord($bytes[$i]) % $length];
            }
            $clash = $this->firstRow(
                'SELECT id FROM ext_returns_rma_requests WHERE store_id = ? AND channel_id = ? AND rma_code = ?',
                [$scopeRow['store_id'], $scopeRow['channel_id'], $code]
            );
            if ($clash === null) {
                return $code;
            }
        }
        throw new \RuntimeException('Return request could not be created');
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>|null
     */
    private function openRequestForOrder(array $scopeRow, string $orderNumber, string $emailHash): ?array
    {
        $placeholders = implode(',', array_fill(0, count(self::OPEN_STATES), '?'));
        return $this->firstRow(
            "SELECT * FROM ext_returns_rma_requests WHERE store_id = ? AND channel_id = ? "
            . "AND order_number = ? AND email_hash = ? AND state IN ({$placeholders}) ORDER BY created_at DESC",
            [$scopeRow['store_id'], $scopeRow['channel_id'], $orderNumber, $emailHash, ...self::OPEN_STATES]
        );
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>|null
     */
    private function findScoped(array $scopeRow, string $requestId): ?array
    {
        return $this->firstRow(
            'SELECT * FROM ext_returns_rma_requests WHERE id = ? AND store_id = ? AND channel_id = ?',
            [$requestId, $scopeRow['store_id'], $scopeRow['channel_id']]
        );
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array{enabled: bool, return_window_days: int, instructions: string}
     */
    private function settingsRow(array $scopeRow): array
    {
        $row = $this->firstRow(
            'SELECT * FROM ext_returns_rma_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($row === null) {
            return [
                'enabled' => true,
                'return_window_days' => self::DEFAULT_RETURN_WINDOW_DAYS,
                'instructions' => '',
            ];
        }
        return $this->presentSettings($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{enabled: bool, return_window_days: int, instructions: string}
     */
    private function presentSettings(array $row): array
    {
        $window = Arr::int($row, 'return_window_days', self::DEFAULT_RETURN_WINDOW_DAYS);
        return [
            'enabled' => Arr::int($row, 'enabled', 1) === 1,
            'return_window_days' => max(self::MIN_RETURN_WINDOW_DAYS, min(self::MAX_RETURN_WINDOW_DAYS, $window)),
            'instructions' => Arr::str($row, 'instructions'),
        ];
    }

    private function normalizeEnabled(mixed $value): bool
    {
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
        throw new \InvalidArgumentException('enabled must be a boolean (true/false)');
    }

    private function normalizeWindow(mixed $value): int
    {
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < self::MIN_RETURN_WINDOW_DAYS || $value > self::MAX_RETURN_WINDOW_DAYS) {
            throw new \InvalidArgumentException(
                'return_window_days must be between ' . self::MIN_RETURN_WINDOW_DAYS
                . ' and ' . self::MAX_RETURN_WINDOW_DAYS
            );
        }
        return $value;
    }

    private function normalizeInstructions(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException('instructions must be a string');
        }
        $instructions = trim($value);
        if (mb_strlen($instructions) > self::MAX_INSTRUCTIONS) {
            throw new \InvalidArgumentException('instructions must be at most ' . self::MAX_INSTRUCTIONS . ' characters');
        }
        return $instructions;
    }

    private function pastTense(string $action): string
    {
        return match ($action) {
            'approve' => 'approved',
            'reject' => 'rejected',
            'receive' => 'received',
            'refund' => 'refunded',
            default => 'closed',
        };
    }

    /** @param list<string> $params */
    private function countScoped(string $where, array $params, string $state): int
    {
        $row = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_returns_rma_requests WHERE {$where} AND state = ?",
            [...$params, $state]
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     */
    private function auditEvent(
        array $scopeRow,
        string $requestId,
        string $actor,
        ?string $fromState,
        ?string $toState,
        string $note
    ): void {
        try {
            Database::table('ext_returns_rma_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'request_id' => $requestId,
                'actor' => $actor,
                'from_state' => $fromState,
                'to_state' => $toState,
                'note' => $note,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $exception) {
            error_log('[returns-rma] audit event failed: ' . $exception->getMessage());
        }
    }

    /**
     * First-row read that exhausts the cursor (Database::select fetches
     * all rows; Database::first leaves the statement active and blocks
     * DDL on SQLite — Review Requests PLATFORM-BUG-1).
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = Database::select($sql, $params);
        $first = $rows[0] ?? null;
        return is_array($first) ? $first : null;
    }

    /** @param array<int|string, mixed> $params */
    private function exec(string $sql, array $params = []): void
    {
        $stmt = Database::connection()->prepare($sql);
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute($params);
        }
    }
}
