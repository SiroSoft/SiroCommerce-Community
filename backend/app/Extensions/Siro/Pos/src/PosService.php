<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Pos;

use App\Modules\Checkout\Contracts\InventoryPort;
use App\Modules\Checkout\Contracts\OrderPort;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Shared\Domain\Currency;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;

/**
 * Point of sale (siro/pos): in-store till sales inside the admin.
 *
 * A sale is a real core order, not a shadow record: stock is reserved
 * and committed through the core inventory port (on-hand drops exactly
 * like a storefront checkout), the order + lines + payment rows are
 * written through the core order port, and the order is transitioned
 * pending -> awaiting_payment -> paid through the core order admin
 * service, which marks the payment captured and emits
 * `payment.captured`. `order.placed` is emitted too, so loyalty /
 * analytics listeners see POS orders like any other order.
 *
 * Money truth is server-side: unit prices are re-read from the scoped
 * catalog at sale time (the client only sends variant ids + quantities),
 * the percentage discount is capped by the per-scope settings, and the
 * currency is the request scope currency (products are filtered to it).
 * There is no shipping and no separate tax computation at the till:
 * grand total = subtotal - discount, tax_minor = 0. Prices are assumed
 * to already carry whatever tax the merchant baked into the catalog
 * price; this is documented in the README.
 *
 * Tender: cash records tendered + change; card is RECORDED ONLY. This
 * plugin never processes, authorizes or stores card payments — the
 * merchant runs the card on their own terminal and records the result.
 * The core payment row provider is `pos_cash` / `pos_card` so finance
 * can tell till tenders apart from gateway payments.
 *
 * Every ext_pos_* query is filtered by store_id + channel_id
 * (ExtensionScope). Inventory uses the `default` source, the same pool
 * storefront checkout reserves from when no pickup point is chosen.
 */
final class PosService
{
    public const EXTENSION_ID = 'siro/pos';

    public const MAX_ITEMS = 100;
    public const MAX_QTY = 999;
    public const MAX_SEARCH = 100;
    public const MAX_RECEIPT_TEXT = 255;
    public const MAX_BARCODE = 64;

    /** @var list<string> */
    public const PAYMENT_METHODS = ['cash', 'card'];

    /**
     * Product types sellable at a physical till. Bundle/grouped need
     * component selection, booking needs a slot, voucher/virtual/
     * downloadable need their own fulfilment — selling them here would
     * create a paid order that bypasses those flows entirely.
     *
     * @var list<string>
     */
    public const SELLABLE_TYPES = ['simple', 'configurable'];

    // ------------------------------------------------------------- settings

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array{enabled: bool, max_discount_percent: int, receipt_header: string, receipt_footer: string}
     */
    private function settingsRow(array $scopeRow): array
    {
        $row = $this->firstRow(
            'SELECT * FROM ext_pos_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($row === null) {
            return [
                'enabled' => true,
                'max_discount_percent' => 100,
                'receipt_header' => '',
                'receipt_footer' => '',
            ];
        }
        return $this->presentSettings($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{enabled: bool, max_discount_percent: int, receipt_header: string, receipt_footer: string}
     */
    private function presentSettings(array $row): array
    {
        return [
            'enabled' => Arr::int($row, 'enabled', 1) === 1,
            'max_discount_percent' => max(0, min(100, Arr::int($row, 'max_discount_percent', 100))),
            'receipt_header' => Arr::str($row, 'receipt_header'),
            'receipt_footer' => Arr::str($row, 'receipt_footer'),
        ];
    }

    /** @return array<string, mixed> Admin settings incl. the panel table. */
    public function settings(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $settings = $this->settingsRow($scopeRow);
        $result = array_merge([
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'currency' => $scope->currency,
        ], $settings);
        $result['table'] = [
            'columns' => [
                ['key' => 'enabled', 'label' => 'Enabled'],
                ['key' => 'max_discount_percent', 'label' => 'Max discount %'],
                ['key' => 'receipt_header', 'label' => 'Receipt header'],
                ['key' => 'receipt_footer', 'label' => 'Receipt footer'],
            ],
            'rows' => [[
                'enabled' => $settings['enabled'] ? 'Enabled' : 'Disabled',
                'max_discount_percent' => (string) $settings['max_discount_percent'],
                'receipt_header' => $settings['receipt_header'],
                'receipt_footer' => $settings['receipt_footer'],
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
        $maxDiscount = array_key_exists('max_discount_percent', $data)
            ? $this->normalizePercent($data['max_discount_percent'], 'max_discount_percent')
            : $current['max_discount_percent'];
        $header = array_key_exists('receipt_header', $data)
            ? $this->normalizeReceiptText($data['receipt_header'], 'receipt_header')
            : $current['receipt_header'];
        $footer = array_key_exists('receipt_footer', $data)
            ? $this->normalizeReceiptText($data['receipt_footer'], 'receipt_footer')
            : $current['receipt_footer'];

        $now = date('Y-m-d H:i:s');
        $existing = $this->firstRow(
            'SELECT * FROM ext_pos_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($existing !== null) {
            $this->exec(
                'UPDATE ext_pos_settings SET enabled = ?, max_discount_percent = ?, receipt_header = ?, '
                . 'receipt_footer = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?',
                [
                    $enabled ? 1 : 0,
                    $maxDiscount,
                    $header,
                    $footer,
                    $now,
                    $scopeRow['store_id'],
                    $scopeRow['channel_id'],
                    Arr::str($existing, 'id'),
                ]
            );
            return $this->settings($scope);
        }
        try {
            Database::table('ext_pos_settings')->insert([
                'id' => Ids::new(),
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'enabled' => $enabled ? 1 : 0,
                'max_discount_percent' => $maxDiscount,
                'receipt_header' => $header,
                'receipt_footer' => $footer,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $exception) {
            $winner = $this->firstRow(
                'SELECT * FROM ext_pos_settings WHERE store_id = ? AND channel_id = ?',
                [$scopeRow['store_id'], $scopeRow['channel_id']]
            );
            if ($winner === null) {
                throw new \RuntimeException('POS settings could not be saved', 0, $exception);
            }
            return $this->settings($scope);
        }
        return $this->settings($scope);
    }

    // --------------------------------------------------------------- search

    /**
     * Till product search: exact barcode or SKU first (scanner input),
     * then name/SKU substring. Only active products in the scope
     * store/channel/currency are sellable at the till.
     *
     * @return array{currency: string, items: list<array<string, mixed>>}
     */
    public function searchProducts(CommerceScope $scope, string $query, int $limit = 24): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $query = trim($query);
        if (mb_strlen($query) > self::MAX_SEARCH) {
            throw new \InvalidArgumentException('Search query is too long');
        }
        $limit = max(1, min(50, $limit));
        $like = '%' . $this->escapeLike($query) . '%';
        $rows = Database::select(
            'SELECT v.id AS variant_id, v.sku AS sku, v.price_minor AS price_minor, '
            . 'p.id AS product_id, p.name AS name, '
            . '(SELECT b.barcode FROM ext_pos_barcodes b WHERE b.store_id = ? AND b.channel_id = ? '
            . 'AND b.variant_id = v.id ORDER BY b.barcode ASC LIMIT 1) AS barcode, '
            . 'COALESCE((SELECT i.on_hand - i.reserved FROM inventory_items i '
            . 'WHERE i.variant_id = v.id AND i.source_id = ? LIMIT 1), 0) AS available '
            . 'FROM product_variants v JOIN products p ON p.id = v.product_id '
            . 'WHERE p.store_id = ? AND p.channel_id = ? AND p.currency = ? AND p.status = ? '
            . 'AND p.type IN (?, ?) '
            // ESCAPE '~' (core CatalogSearchText pattern): ESCAPE '\' is a
            // syntax error on MySQL, whose string literals eat backslashes.
            . 'AND (? = \'\' OR p.name LIKE ? ESCAPE \'~\' OR v.sku LIKE ? ESCAPE \'~\' '
            . 'OR EXISTS (SELECT 1 FROM ext_pos_barcodes bx WHERE bx.store_id = ? AND bx.channel_id = ? '
            . 'AND bx.variant_id = v.id AND bx.barcode = ?)) '
            // Scanner input wins: an exact barcode match ranks before an
            // exact SKU match (a barcode may equal another product's SKU).
            . 'ORDER BY CASE WHEN EXISTS (SELECT 1 FROM ext_pos_barcodes bx2 WHERE bx2.store_id = ? AND bx2.channel_id = ? '
            . 'AND bx2.variant_id = v.id AND bx2.barcode = ?) THEN 0 '
            . 'WHEN v.sku = ? THEN 1 ELSE 2 END, p.name ASC, v.sku ASC '
            . 'LIMIT ' . $limit,
            [
                $scopeRow['store_id'], $scopeRow['channel_id'], 'default',
                $scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, 'active',
                self::SELLABLE_TYPES[0], self::SELLABLE_TYPES[1],
                $query, $like, $like,
                $scopeRow['store_id'], $scopeRow['channel_id'], $query,
                $scopeRow['store_id'], $scopeRow['channel_id'], $query,
                $query,
            ]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'variant_id' => Arr::str($row, 'variant_id'),
                'product_id' => Arr::str($row, 'product_id'),
                'name' => Arr::str($row, 'name'),
                'sku' => Arr::str($row, 'sku'),
                'barcode' => Arr::nullableStr($row, 'barcode'),
                'price_minor' => Arr::int($row, 'price_minor'),
                'available' => Arr::int($row, 'available'),
                'currency' => $scope->currency,
            ];
        }
        return ['currency' => $scope->currency, 'items' => $items];
    }

    /**
     * Customer picker search (name/email substring). Walk-in needs no
     * customer row; this only finds registered customers to attach.
     *
     * @return array{items: list<array{id: string, name: string, email: string}>}
     */
    public function searchCustomers(string $query, int $limit = 10): array
    {
        $query = trim($query);
        if (mb_strlen($query) > self::MAX_SEARCH) {
            throw new \InvalidArgumentException('Search query is too long');
        }
        $limit = max(1, min(25, $limit));
        $like = '%' . $this->escapeLike($query) . '%';
        $rows = Database::select(
            'SELECT id, name, email FROM customers '
            . 'WHERE (? = \'\' OR name LIKE ? ESCAPE \'~\' OR email LIKE ? ESCAPE \'~\') '
            . 'ORDER BY name ASC, email ASC LIMIT ' . $limit,
            [$query, $like, $like]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => Arr::str($row, 'id'),
                'name' => Arr::str($row, 'name'),
                'email' => Arr::str($row, 'email'),
            ];
        }
        return ['items' => $items];
    }

    // ----------------------------------------------------------------- sale

    /**
     * Complete a till sale and return the receipt payload.
     *
     * Idempotent on (scope, Idempotency-Key): a replay with the same
     * body returns the original receipt; the same key with a different
     * body is a 422 conflict. Stock failures release every reservation
     * taken for this sale and create no order.
     *
     * @param array<string, mixed> $data items/discount_percent/customer_id/payment_method/tendered_minor
     * @return array<string, mixed> Receipt incl. lines and change.
     */
    public function createSale(
        CommerceScope $scope,
        array $data,
        string $operatorId,
        string $operatorLabel,
        string $idempotencyKey
    ): array {
        $scopeRow = ExtensionScope::fromScope($scope);
        $settings = $this->settingsRow($scopeRow);
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
            throw new \InvalidArgumentException('A valid Idempotency-Key is required');
        }
        // operator_id column is varchar(64); the email fallback can exceed it.
        $operatorId = mb_substr(trim($operatorId) !== '' ? trim($operatorId) : 'admin', 0, 64);
        $operatorLabel = mb_substr(trim($operatorLabel), 0, 255);

        $lines = $this->normalizeItems($data['items'] ?? null);
        $discountPercent = array_key_exists('discount_percent', $data)
            ? $this->normalizePercent($data['discount_percent'], 'discount_percent')
            : 0;
        $paymentMethod = strtolower(trim(is_string($data['payment_method'] ?? null) ? $data['payment_method'] : ''));
        if (!in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new \InvalidArgumentException('payment_method must be one of: ' . implode(', ', self::PAYMENT_METHODS));
        }
        $customerId = $data['customer_id'] ?? null;
        if ($customerId !== null && (!is_string($customerId) || trim($customerId) === '' || mb_strlen($customerId) > 26)) {
            throw new \InvalidArgumentException('customer_id must be a customer id or null (walk-in)');
        }
        $customerId = is_string($customerId) ? trim($customerId) : null;
        $tendered = $data['tendered_minor'] ?? null;
        if ($tendered !== null && (!is_int($tendered) || $tendered < 0 || $tendered > Money::MAX_MINOR)) {
            throw new \InvalidArgumentException('tendered_minor must be a non-negative integer in minor units');
        }
        if ($paymentMethod === 'card') {
            // Card is recorded only; tendered does not apply. Normalize
            // before hashing so a replay that sends a tendered value
            // still matches the original sale instead of conflicting.
            $tendered = null;
        }

        $requestHash = hash('sha256', json_encode([
            'items' => $lines,
            'discount_percent' => $discountPercent,
            'customer_id' => $customerId,
            'payment_method' => $paymentMethod,
            'tendered_minor' => $tendered,
            'currency' => $scope->currency,
        ], JSON_THROW_ON_ERROR));
        $existing = $this->transactionByIdempotency($scopeRow, $idempotencyKey);
        if ($existing !== null) {
            if (Arr::str($existing, 'request_hash') !== $requestHash) {
                throw new \InvalidArgumentException('Idempotency-Key conflicts with the original POS sale');
            }
            return $this->receipt($scope, Arr::str($existing, 'id'))
                ?? throw new \RuntimeException('POS transaction could not be loaded');
        }

        // New sales only from here: a replay above returns the original
        // receipt even if the till was disabled or the discount cap was
        // lowered after the sale completed.
        if ($settings['enabled'] === false) {
            throw new \RuntimeException('Point of sale is disabled for this store');
        }
        if ($discountPercent > $settings['max_discount_percent']) {
            throw new \InvalidArgumentException(
                'discount_percent exceeds the POS maximum of ' . $settings['max_discount_percent'] . '%'
            );
        }

        // Server-side price truth: re-read every variant in scope.
        $priced = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $variant = $this->sellableVariant($scope, $scopeRow, $line['variant_id']);
            if ($variant === null) {
                throw new \InvalidArgumentException('Variant is not sellable at this till: ' . $line['variant_id']);
            }
            $unitPrice = Arr::int($variant, 'price_minor');
            if ($unitPrice < 0) {
                throw new \InvalidArgumentException('Variant price is invalid: ' . $line['variant_id']);
            }
            $subtotal += $unitPrice * $line['qty'];
            if ($subtotal > Money::MAX_MINOR) {
                // Money columns are signed INT (core-wide); fail cleanly
                // instead of rolling back on a storage overflow.
                throw new \InvalidArgumentException('Sale subtotal exceeds the maximum storable amount');
            }
            $priced[] = [
                'variant_id' => $line['variant_id'],
                'sku' => Arr::str($variant, 'sku'),
                'name' => Arr::str($variant, 'name'),
                'qty' => $line['qty'],
                'unit_price_minor' => $unitPrice,
                'product_type' => Arr::str($variant, 'product_type', 'simple'),
            ];
        }
        // Percentage discount, rounded half-up to the minor unit.
        $discount = intdiv($subtotal * $discountPercent + 50, 100);
        $grandTotal = $subtotal - $discount;

        $change = 0;
        if ($paymentMethod === 'cash') {
            if ($tendered === null) {
                $tendered = $grandTotal;
            }
            if ($tendered < $grandTotal) {
                throw new \InvalidArgumentException('Cash tendered is less than the grand total');
            }
            $change = $tendered - $grandTotal;
        }

        $customerLabel = 'Walk-in customer';
        if ($customerId !== null) {
            $customer = $this->firstRow('SELECT id, name, email FROM customers WHERE id = ?', [$customerId]);
            if ($customer === null) {
                throw new \InvalidArgumentException('Customer not found: ' . $customerId);
            }
            $name = trim(Arr::str($customer, 'name'));
            $customerLabel = $name !== '' ? $name : Arr::str($customer, 'email');
        }

        $orders = $this->orderPort();
        $inventory = $this->inventoryPort();
        $orderAdmin = $this->orderAdminService();

        $orderId = Ids::new();
        $orderNumber = Ids::orderNumber();
        $paymentId = Ids::new();
        $transactionId = Ids::new();
        $now = date('Y-m-d H:i:s');
        $actor = 'pos:' . $operatorId;
        // orders/payments.idempotency_key are varchar(64) and the payment
        // and reservation keys append ':pay' / ':inv:<index>' — keep the
        // derived key short enough that every suffixed form fits (MySQL
        // strict mode rejects overflow; SQLite silently accepts it).
        $orderKey = 'pos:' . substr(hash('sha256', $scopeRow['store_id'] . '|' . $scopeRow['channel_id'] . '|' . $idempotencyKey), 0, 48);
        $scopeMeta = $scope->metadata();

        /** @var list<array<string, mixed>> $reservations */
        $reservations = [];
        try {
            // One transaction for reserve + order + payment + commit + till
            // row + state transitions (core PlaceOrderService also
            // transitions inside its transaction): a failure anywhere —
            // including a payment.captured listener — rolls the whole sale
            // back (nested inventory transactions join via savepoints), so
            // the till can never leave a completed till row pointing at an
            // unpaid order, or stock movement without an order.
            Database::transaction(function () use (
                $inventory, $orders, $orderAdmin, $actor, $priced, $transactionId, $orderKey, $scopeMeta,
                $orderId, $orderNumber, $customerId, $scope, $scopeRow, $discountPercent,
                $paymentMethod, $operatorId, $subtotal, $discount, $grandTotal,
                $paymentId, $operatorLabel, $customerLabel, $tendered, $change,
                $idempotencyKey, $requestHash, $now, &$reservations
            ): void {
            foreach ($priced as $index => $line) {
                $reservations[] = $inventory->reserve(
                    $line['variant_id'],
                    $line['qty'],
                    $transactionId,
                    'default',
                    $orderKey . ':inv:' . $index,
                    $scopeMeta
                );
            }
            $orders->create([
                'id' => $orderId,
                'number' => $orderNumber,
                'customer_id' => $customerId,
                'guest_email' => null,
                'guest_access_token' => null,
                'currency' => $scope->currency,
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'tenant_id' => $scope->tenantId,
                'seller_id' => $scope->sellerId,
                'site_id' => $scope->siteId,
                'pickup_point_code' => null,
                'minor_unit' => Currency::minorUnit($scope->currency),
                'tax_inclusive' => 0,
                'tax_evidence_json' => '{}',
                'promotion_evidence_json' => json_encode([[
                    'type' => 'pos_sale',
                    'transaction_id' => $transactionId,
                    'operator_id' => $operatorId,
                    'payment_method' => $paymentMethod,
                    'discount_percent' => $discountPercent,
                ]], JSON_THROW_ON_ERROR),
                'promotion_rule_json' => null,
                'subtotal_minor' => $subtotal,
                'discount_minor' => $discount,
                'shipping_minor' => 0,
                'tax_minor' => 0,
                'grand_total_minor' => $grandTotal,
                'state' => 'pending',
                'idempotency_key' => $orderKey,
                'created_at' => $now,
            ]);
            foreach ($priced as $line) {
                $orders->addLine([
                    'id' => Ids::new(),
                    'order_id' => $orderId,
                    'variant_id' => $line['variant_id'],
                    'sku' => $line['sku'],
                    'name' => $line['name'],
                    'qty' => $line['qty'],
                    'unit_price_minor' => $line['unit_price_minor'],
                    'product_type' => $line['product_type'],
                    'components_json' => '[]',
                    'vendor_id' => null,
                    'vendor_commission_minor' => null,
                    'is_preorder' => 0,
                ]);
            }
            $orders->payment([
                'id' => $paymentId,
                'order_id' => $orderId,
                'provider' => $paymentMethod === 'cash' ? 'pos_cash' : 'pos_card',
                'amount_minor' => $grandTotal,
                'currency' => $scope->currency,
                'minor_unit' => Currency::minorUnit($scope->currency),
                'state' => 'pending',
                'provider_ref' => $transactionId,
                'idempotency_key' => $orderKey . ':pay',
            ]);
            foreach ($reservations as $reservation) {
                $inventory->commit(Arr::requiredStr(Arr::row($reservation), 'id'), $orderId);
            }
            Database::table('ext_pos_transactions')->insert([
                'id' => $transactionId,
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'order_id' => $orderId,
                'order_number' => $orderNumber,
                'operator_id' => $operatorId,
                'operator_label' => $operatorLabel,
                'customer_id' => $customerId,
                'customer_label' => mb_substr($customerLabel, 0, 255),
                'payment_method' => $paymentMethod,
                'currency' => $scope->currency,
                'subtotal_minor' => $subtotal,
                'discount_percent' => $discountPercent,
                'discount_minor' => $discount,
                'grand_total_minor' => $grandTotal,
                'tendered_minor' => $tendered,
                'change_minor' => $change,
                'state' => 'completed',
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'created_at' => $now,
            ]);
            // Core state machine: paid marks the payment captured and
            // emits payment.captured (loyalty/affiliate/analytics).
            $orderAdmin->transition($orderId, 'awaiting_payment', $actor, 'POS sale ' . $orderNumber);
            $orderAdmin->transition($orderId, 'paid', $actor, 'POS tender recorded (' . $paymentMethod . ')');
            });
        } catch (\Throwable $exception) {
            foreach ($reservations as $reservation) {
                try {
                    $inventory->release(Arr::requiredStr(Arr::row($reservation), 'id'), 'pos-sale-failed');
                } catch (\Throwable) {
                    // Best effort: a committed reservation ignores release.
                }
            }
            // A concurrent replay may have won the unique idempotency insert.
            $winner = $this->transactionByIdempotency($scopeRow, $idempotencyKey);
            if ($winner !== null && Arr::str($winner, 'request_hash') === $requestHash) {
                return $this->receipt($scope, Arr::str($winner, 'id'))
                    ?? throw new \RuntimeException('POS transaction could not be loaded');
            }
            throw $exception;
        }

        Event::emit('order.placed', [
            'order_id' => $orderId,
            'cart_id' => null,
            'customer_id' => $customerId,
            'total_minor' => $grandTotal,
        ]);

        return $this->receipt($scope, $transactionId)
            ?? throw new \RuntimeException('POS transaction could not be loaded');
    }

    /**
     * Receipt payload for one transaction (also the sale response).
     * Lines come from the core order lines, so a reprint always matches
     * the order of record.
     *
     * @return array<string, mixed>|null
     */
    public function receipt(CommerceScope $scope, string $transactionId): ?array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->firstRow(
            'SELECT * FROM ext_pos_transactions WHERE id = ? AND store_id = ? AND channel_id = ?',
            [$transactionId, $scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($row === null) {
            return null;
        }
        $settings = $this->settingsRow($scopeRow);
        $lineRows = Database::select(
            'SELECT variant_id, sku, name, qty, unit_price_minor FROM order_lines WHERE order_id = ? ORDER BY id ASC',
            [Arr::str($row, 'order_id')]
        );
        $lines = [];
        foreach ($lineRows as $lineRow) {
            $qty = Arr::int($lineRow, 'qty');
            $unitPrice = Arr::int($lineRow, 'unit_price_minor');
            $lines[] = [
                'variant_id' => Arr::str($lineRow, 'variant_id'),
                'sku' => Arr::str($lineRow, 'sku'),
                'name' => Arr::str($lineRow, 'name'),
                'qty' => $qty,
                'unit_price_minor' => $unitPrice,
                'line_total_minor' => $qty * $unitPrice,
            ];
        }
        return [
            'id' => Arr::str($row, 'id'),
            'order_id' => Arr::str($row, 'order_id'),
            'order_number' => Arr::str($row, 'order_number'),
            'operator_id' => Arr::str($row, 'operator_id'),
            'operator_label' => Arr::str($row, 'operator_label'),
            'customer_id' => Arr::nullableStr($row, 'customer_id'),
            'customer_label' => Arr::str($row, 'customer_label'),
            'payment_method' => Arr::str($row, 'payment_method'),
            'currency' => Arr::str($row, 'currency'),
            'subtotal_minor' => Arr::int($row, 'subtotal_minor'),
            'discount_percent' => Arr::int($row, 'discount_percent'),
            'discount_minor' => Arr::int($row, 'discount_minor'),
            'grand_total_minor' => Arr::int($row, 'grand_total_minor'),
            'tendered_minor' => is_numeric($row['tendered_minor'] ?? null) ? (int) $row['tendered_minor'] : null,
            'change_minor' => Arr::int($row, 'change_minor'),
            'state' => Arr::str($row, 'state'),
            'created_at' => Arr::str($row, 'created_at'),
            'receipt_header' => $settings['receipt_header'],
            'receipt_footer' => $settings['receipt_footer'],
            'lines' => $lines,
        ];
    }

    // -------------------------------------------------------------- history

    /**
     * Transaction history for one day (default today), newest first,
     * with the panel table shape. Optional operator filter.
     *
     * @return array<string, mixed>
     */
    public function transactions(CommerceScope $scope, string $date = '', string $operatorId = ''): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $date = $this->normalizeDate($date);
        $operatorId = trim($operatorId);
        $sql = 'SELECT * FROM ext_pos_transactions WHERE store_id = ? AND channel_id = ? '
            . 'AND created_at >= ? AND created_at < ?';
        $params = [
            $scopeRow['store_id'],
            $scopeRow['channel_id'],
            $date . ' 00:00:00',
            date('Y-m-d', strtotime($date . ' +1 day') ?: time()) . ' 00:00:00',
        ];
        if ($operatorId !== '') {
            $sql .= ' AND operator_id = ?';
            $params[] = $operatorId;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 200';
        $rows = Database::select($sql, $params);
        $items = [];
        $tableRows = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => Arr::str($row, 'id'),
                'order_id' => Arr::str($row, 'order_id'),
                'order_number' => Arr::str($row, 'order_number'),
                'operator_id' => Arr::str($row, 'operator_id'),
                'operator_label' => Arr::str($row, 'operator_label'),
                'customer_id' => Arr::nullableStr($row, 'customer_id'),
                'customer_label' => Arr::str($row, 'customer_label'),
                'payment_method' => Arr::str($row, 'payment_method'),
                'currency' => Arr::str($row, 'currency'),
                'subtotal_minor' => Arr::int($row, 'subtotal_minor'),
                'discount_percent' => Arr::int($row, 'discount_percent'),
                'discount_minor' => Arr::int($row, 'discount_minor'),
                'grand_total_minor' => Arr::int($row, 'grand_total_minor'),
                'change_minor' => Arr::int($row, 'change_minor'),
                'created_at' => Arr::str($row, 'created_at'),
            ];
            $tableRows[] = [
                'id' => Arr::str($row, 'id'),
                'order_number' => Arr::str($row, 'order_number'),
                'operator' => Arr::str($row, 'operator_label') !== ''
                    ? Arr::str($row, 'operator_label')
                    : Arr::str($row, 'operator_id'),
                'customer' => Arr::str($row, 'customer_label'),
                'payment_method' => Arr::str($row, 'payment_method'),
                'grand_total' => Arr::str($row, 'currency') . ' ' . Arr::int($row, 'grand_total_minor'),
                'created_at' => Arr::str($row, 'created_at'),
            ];
        }
        return [
            'date' => $date,
            'currency' => $scope->currency,
            'items' => $items,
            'table' => [
                'columns' => [
                    ['key' => 'order_number', 'label' => 'Order'],
                    ['key' => 'operator', 'label' => 'Operator'],
                    ['key' => 'customer', 'label' => 'Customer'],
                    ['key' => 'payment_method', 'label' => 'Payment'],
                    ['key' => 'grand_total', 'label' => 'Total (minor)'],
                    ['key' => 'created_at', 'label' => 'Sold at'],
                ],
                'rows' => $tableRows,
            ],
        ];
    }

    /**
     * Shift totals for one day (default today): grand totals by tender
     * and by operator, in the scope currency. Other-currency rows in
     * the same store/channel are excluded and counted separately so a
     * mixed-currency till never silently sums across currencies.
     *
     * @return array<string, mixed>
     */
    public function summary(CommerceScope $scope, string $date = ''): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $date = $this->normalizeDate($date);
        $from = $date . ' 00:00:00';
        $to = date('Y-m-d', strtotime($date . ' +1 day') ?: time()) . ' 00:00:00';

        $byMethod = [];
        foreach (self::PAYMENT_METHODS as $method) {
            $byMethod[$method] = ['count' => 0, 'grand_total_minor' => 0, 'discount_minor' => 0];
        }
        $methodRows = Database::select(
            'SELECT payment_method, COUNT(*) AS n, COALESCE(SUM(grand_total_minor), 0) AS total, '
            . 'COALESCE(SUM(discount_minor), 0) AS discount FROM ext_pos_transactions '
            . 'WHERE store_id = ? AND channel_id = ? AND currency = ? AND created_at >= ? AND created_at < ? '
            . 'GROUP BY payment_method',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, $from, $to]
        );
        $count = 0;
        $grandTotal = 0;
        $discountTotal = 0;
        foreach ($methodRows as $row) {
            $method = Arr::str($row, 'payment_method');
            if (!isset($byMethod[$method])) {
                continue;
            }
            $byMethod[$method] = [
                'count' => Arr::int($row, 'n'),
                'grand_total_minor' => Arr::int($row, 'total'),
                'discount_minor' => Arr::int($row, 'discount'),
            ];
            $count += Arr::int($row, 'n');
            $grandTotal += Arr::int($row, 'total');
            $discountTotal += Arr::int($row, 'discount');
        }

        $operatorRows = Database::select(
            'SELECT operator_id, MAX(operator_label) AS operator_label, COUNT(*) AS n, '
            . 'COALESCE(SUM(grand_total_minor), 0) AS total, '
            . 'COALESCE(SUM(CASE WHEN payment_method = ? THEN grand_total_minor ELSE 0 END), 0) AS cash_total, '
            . 'COALESCE(SUM(CASE WHEN payment_method = ? THEN grand_total_minor ELSE 0 END), 0) AS card_total '
            . 'FROM ext_pos_transactions '
            . 'WHERE store_id = ? AND channel_id = ? AND currency = ? AND created_at >= ? AND created_at < ? '
            . 'GROUP BY operator_id ORDER BY total DESC, operator_id ASC',
            ['cash', 'card', $scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, $from, $to]
        );
        $operators = [];
        $tableRows = [];
        foreach ($operatorRows as $row) {
            $label = Arr::str($row, 'operator_label');
            $operators[] = [
                'operator_id' => Arr::str($row, 'operator_id'),
                'operator_label' => $label,
                'count' => Arr::int($row, 'n'),
                'grand_total_minor' => Arr::int($row, 'total'),
                'cash_total_minor' => Arr::int($row, 'cash_total'),
                'card_total_minor' => Arr::int($row, 'card_total'),
            ];
            $tableRows[] = [
                'operator' => $label !== '' ? $label : Arr::str($row, 'operator_id'),
                'sales' => (string) Arr::int($row, 'n'),
                'cash_total' => $scope->currency . ' ' . Arr::int($row, 'cash_total'),
                'card_total' => $scope->currency . ' ' . Arr::int($row, 'card_total'),
                'grand_total' => $scope->currency . ' ' . Arr::int($row, 'total'),
            ];
        }

        $other = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_pos_transactions '
            . 'WHERE store_id = ? AND channel_id = ? AND currency <> ? AND created_at >= ? AND created_at < ?',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, $from, $to]
        );

        return [
            'date' => $date,
            'currency' => $scope->currency,
            'count' => $count,
            'grand_total_minor' => $grandTotal,
            'discount_minor' => $discountTotal,
            'by_payment_method' => $byMethod,
            'by_operator' => $operators,
            'other_currency_count' => $other === null ? 0 : Arr::int($other, 'n'),
            'stats' => [
                ['label' => 'Sales (' . $date . ')', 'value' => $count],
                ['label' => 'Grand total (' . $scope->currency . ' minor)', 'value' => $grandTotal],
                ['label' => 'Cash (' . $scope->currency . ' minor)', 'value' => $byMethod['cash']['grand_total_minor']],
                ['label' => 'Card recorded (' . $scope->currency . ' minor)', 'value' => $byMethod['card']['grand_total_minor']],
            ],
            'table' => [
                'columns' => [
                    ['key' => 'operator', 'label' => 'Operator'],
                    ['key' => 'sales', 'label' => 'Sales'],
                    ['key' => 'cash_total', 'label' => 'Cash (minor)'],
                    ['key' => 'card_total', 'label' => 'Card (minor)'],
                    ['key' => 'grand_total', 'label' => 'Total (minor)'],
                ],
                'rows' => $tableRows,
            ],
        ];
    }

    // ------------------------------------------------------------- barcodes

    /** @return array<string, mixed> Barcode mappings incl. the panel table. */
    public function barcodes(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $rows = Database::select(
            'SELECT b.id, b.barcode, b.variant_id, v.sku, p.name FROM ext_pos_barcodes b '
            . 'LEFT JOIN product_variants v ON v.id = b.variant_id '
            . 'LEFT JOIN products p ON p.id = v.product_id '
            . 'WHERE b.store_id = ? AND b.channel_id = ? ORDER BY b.barcode ASC LIMIT 200',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        $items = [];
        $tableRows = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => Arr::str($row, 'id'),
                'barcode' => Arr::str($row, 'barcode'),
                'variant_id' => Arr::str($row, 'variant_id'),
                'sku' => Arr::str($row, 'sku'),
                'name' => Arr::str($row, 'name'),
            ];
            $tableRows[] = [
                'id' => Arr::str($row, 'id'),
                'barcode' => Arr::str($row, 'barcode'),
                'sku' => Arr::str($row, 'sku'),
                'name' => Arr::str($row, 'name'),
            ];
        }
        return [
            'items' => $items,
            'table' => [
                'columns' => [
                    ['key' => 'barcode', 'label' => 'Barcode'],
                    ['key' => 'sku', 'label' => 'SKU'],
                    ['key' => 'name', 'label' => 'Product'],
                ],
                'rows' => $tableRows,
            ],
        ];
    }

    /**
     * Assign (or move) a barcode to a sellable variant. Core has no
     * barcode column, so the mapping lives in ext_pos_barcodes; a
     * barcode belongs to exactly one variant per store/channel.
     *
     * @return array<string, mixed>
     */
    public function saveBarcode(CommerceScope $scope, string $variantId, string $barcode): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $barcode = trim($barcode);
        if ($barcode === '' || mb_strlen($barcode) > self::MAX_BARCODE) {
            throw new \InvalidArgumentException('barcode is required (max ' . self::MAX_BARCODE . ' characters)');
        }
        $variantId = trim($variantId);
        if ($this->sellableVariant($scope, $scopeRow, $variantId) === null) {
            throw new \InvalidArgumentException('Variant is not sellable at this till: ' . $variantId);
        }
        $now = date('Y-m-d H:i:s');
        $existing = $this->firstRow(
            'SELECT * FROM ext_pos_barcodes WHERE store_id = ? AND channel_id = ? AND barcode = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $barcode]
        );
        if ($existing !== null) {
            $this->exec(
                'UPDATE ext_pos_barcodes SET variant_id = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?',
                [$variantId, $now, $scopeRow['store_id'], $scopeRow['channel_id'], Arr::str($existing, 'id')]
            );
        } else {
            try {
                Database::table('ext_pos_barcodes')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scopeRow['store_id'],
                    'channel_id' => $scopeRow['channel_id'],
                    'variant_id' => $variantId,
                    'barcode' => $barcode,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                // Concurrent assign of the same barcode won the unique
                // insert; move that row instead of failing the request.
                $winner = $this->firstRow(
                    'SELECT * FROM ext_pos_barcodes WHERE store_id = ? AND channel_id = ? AND barcode = ?',
                    [$scopeRow['store_id'], $scopeRow['channel_id'], $barcode]
                );
                if ($winner === null) {
                    throw $exception;
                }
                $this->exec(
                    'UPDATE ext_pos_barcodes SET variant_id = ?, updated_at = ? '
                    . 'WHERE store_id = ? AND channel_id = ? AND id = ?',
                    [$variantId, $now, $scopeRow['store_id'], $scopeRow['channel_id'], Arr::str($winner, 'id')]
                );
            }
        }
        return $this->barcodes($scope);
    }

    /** @return array<string, mixed> */
    public function deleteBarcode(CommerceScope $scope, string $id): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $id = trim($id);
        if ($id === '') {
            throw new \InvalidArgumentException('Barcode id is required');
        }
        $this->exec(
            'DELETE FROM ext_pos_barcodes WHERE id = ? AND store_id = ? AND channel_id = ?',
            [$id, $scopeRow['store_id'], $scopeRow['channel_id']]
        );
        return $this->barcodes($scope);
    }

    // -------------------------------------------------------------- helpers

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>|null
     */
    private function sellableVariant(CommerceScope $scope, array $scopeRow, string $variantId): ?array
    {
        if ($variantId === '' || mb_strlen($variantId) > 26) {
            return null;
        }
        return $this->firstRow(
            'SELECT v.id AS variant_id, v.sku AS sku, v.price_minor AS price_minor, p.name AS name, '
            . 'p.type AS product_type '
            . 'FROM product_variants v JOIN products p ON p.id = v.product_id '
            . 'WHERE v.id = ? AND p.store_id = ? AND p.channel_id = ? AND p.currency = ? AND p.status = ? '
            . 'AND p.type IN (?, ?)',
            [
                $variantId, $scopeRow['store_id'], $scopeRow['channel_id'], $scope->currency, 'active',
                self::SELLABLE_TYPES[0], self::SELLABLE_TYPES[1],
            ]
        );
    }

    /**
     * @param array{store_id: string, channel_id: string} $scopeRow
     * @return array<string, mixed>|null
     */
    private function transactionByIdempotency(array $scopeRow, string $idempotencyKey): ?array
    {
        return $this->firstRow(
            'SELECT * FROM ext_pos_transactions WHERE store_id = ? AND channel_id = ? AND idempotency_key = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $idempotencyKey]
        );
    }

    /**
     * Merge duplicate variant rows, validate quantities.
     *
     * @return list<array{variant_id: string, qty: int}>
     */
    private function normalizeItems(mixed $items): array
    {
        if (!is_array($items) || $items === [] || count($items) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('items must be a non-empty list of at most ' . self::MAX_ITEMS . ' lines');
        }
        /** @var array<string, int> $merged */
        $merged = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException('Each item must be an object with variant_id and qty');
            }
            $variantId = $item['variant_id'] ?? null;
            $qty = $item['qty'] ?? null;
            if (!is_string($variantId) || trim($variantId) === '' || mb_strlen($variantId) > 26) {
                throw new \InvalidArgumentException('Each item requires a variant_id');
            }
            if (!is_int($qty) || $qty < 1 || $qty > self::MAX_QTY) {
                throw new \InvalidArgumentException('qty must be between 1 and ' . self::MAX_QTY);
            }
            $variantId = trim($variantId);
            $merged[$variantId] = ($merged[$variantId] ?? 0) + $qty;
            if ($merged[$variantId] > self::MAX_QTY) {
                throw new \InvalidArgumentException('qty must be between 1 and ' . self::MAX_QTY);
            }
        }
        // Canonical order so the idempotency hash does not depend on the
        // order the client happened to list the same cart in.
        ksort($merged);
        $lines = [];
        foreach ($merged as $variantId => $qty) {
            $lines[] = ['variant_id' => $variantId, 'qty' => $qty];
        }
        return $lines;
    }

    private function normalizeDate(string $date): string
    {
        $date = trim($date);
        if ($date === '') {
            return date('Y-m-d');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException('date must be YYYY-MM-DD');
        }
        return $date;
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

    private function normalizePercent(mixed $value, string $field): int
    {
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < 0 || $value > 100) {
            throw new \InvalidArgumentException($field . ' must be an integer between 0 and 100');
        }
        return $value;
    }

    private function normalizeReceiptText(mixed $value, string $field): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \InvalidArgumentException($field . ' must be a string');
        }
        $value = trim($value);
        if (mb_strlen($value) > self::MAX_RECEIPT_TEXT) {
            throw new \InvalidArgumentException($field . ' must be at most ' . self::MAX_RECEIPT_TEXT . ' characters');
        }
        return $value;
    }

    private function escapeLike(string $value): string
    {
        // '~' escape char, matching ESCAPE '~' above and core search;
        // a backslash escape breaks MySQL string literals.
        return str_replace(['~', '%', '_'], ['~~', '~%', '~_'], $value);
    }

    private function orderPort(): OrderPort
    {
        $resolved = Container::getInstance()->make(OrderPort::class);
        if (!$resolved instanceof OrderPort) {
            throw new \RuntimeException('Core order port is unavailable');
        }
        return $resolved;
    }

    private function inventoryPort(): InventoryPort
    {
        $resolved = Container::getInstance()->make(InventoryPort::class);
        if (!$resolved instanceof InventoryPort) {
            throw new \RuntimeException('Core inventory port is unavailable');
        }
        return $resolved;
    }

    private function orderAdminService(): OrderAdminService
    {
        $resolved = Container::getInstance()->make(OrderAdminService::class);
        if (!$resolved instanceof OrderAdminService) {
            throw new \RuntimeException('Core order admin service is unavailable');
        }
        return $resolved;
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
