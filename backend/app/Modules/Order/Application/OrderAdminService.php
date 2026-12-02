<?php
declare(strict_types=1);
namespace App\Modules\Order\Application;

use App\Modules\Order\Contracts\OrderAdminPort;
use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Platform\Infrastructure\NativeTaxProvider;
use App\Modules\Shared\Domain\Money;
use App\Modules\Tax\Contracts\TaxProvider;
use App\Support\Arr;
use App\Support\Ids;
use Siro\Core\Audit;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Metrics;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Vendor\Application\VendorPayoutService;

final class OrderAdminService
{
    public function __construct(private readonly OrderAdminPort $orders, private readonly OrderManager $state, private readonly PaymentOperationService $payments, private readonly PaymentProvider $provider, private readonly CustomerEngagementService $engagement, private readonly ?VendorPayoutService $vendorPayouts = null, private readonly ?TaxProvider $tax = null) {}
    /** @param array<string, string> $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function list(int $page, int $perPage, ?\App\Support\CommerceScope $scope = null, array $filters = []): array { return $this->orders->latest($page, $perPage, $scope, $filters); }
    /** @return array<string, mixed>|null */
    public function show(string $id, ?\App\Support\CommerceScope $scope = null): ?array
    {
        $order = $scope === null ? $this->orders->find($id) : $this->orders->findInScope($id, $scope); if ($order === null) return null;
        $order['lines'] = $this->orders->lines($id); $order['payments'] = $this->orders->payments($id); $order['transitions'] = $this->orders->transitions($id); return $order;
    }

    /**
     * D2 order edit (admin, Bagisto/Woo parity): while an order is still
     * pending (unpaid) an admin may change line quantities (0 removes the
     * line), the shipping and discount amounts, and the admin note. Totals
     * are recomputed server-side from the lines + shipping + discount; the
     * tax amount is RECOMPUTED from the same rate evidence captured at
     * checkout (destination + per-line tax class stored in
     * `tax_evidence_json`, same TaxProvider + tax-inclusive handling as the
     * pricing engine), and the stored evidence is refreshed. Orders placed
     * without tax evidence (legacy / seeded rows) keep their stored tax
     * amount — there is no rate evidence to recompute from.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function update(string $id, array $patch, string $actor, string $reason = ''): array
    {
        $order = $this->orders->find($id) ?? throw new \RuntimeException('Order not found');
        if (Arr::str($order, 'state') !== 'pending') throw new \InvalidArgumentException('Only pending orders can be edited');
        $lines = $this->orders->lines($id);
        $byId = [];
        foreach ($lines as $line) {
            $lineId = Arr::str($line, 'id');
            if ($lineId !== '') $byId[$lineId] = $line;
        }
        /** @var array<string, int> $linePatch */
        $linePatch = [];
        $lineRows = $patch['lines'] ?? [];
        if (!is_array($lineRows)) throw new \InvalidArgumentException('Order lines must be an array');
        foreach ($lineRows as $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('Each order line patch must be an object');
            $lineId = is_string($item['id'] ?? null) ? $item['id'] : '';
            if ($lineId === '' || !isset($byId[$lineId])) throw new \InvalidArgumentException("Unknown order line: {$lineId}");
            $qty = $item['qty'] ?? null;
            if (!is_int($qty) || $qty < 0) throw new \InvalidArgumentException('Line quantity must be a non-negative integer');
            $linePatch[$lineId] = $qty;
        }
        $shipping = array_key_exists('shipping_minor', $patch) ? $patch['shipping_minor'] : Arr::int($order, 'shipping_minor');
        $discount = array_key_exists('discount_minor', $patch) ? $patch['discount_minor'] : Arr::int($order, 'discount_minor');
        if (!is_int($shipping) || $shipping < 0) throw new \InvalidArgumentException('Shipping must be a non-negative integer in minor units');
        if (!is_int($discount) || $discount < 0) throw new \InvalidArgumentException('Discount must be a non-negative integer in minor units');
        $note = array_key_exists('admin_note', $patch) ? $patch['admin_note'] : Arr::nullableStr($order, 'admin_note');
        if ($note !== null && !is_string($note)) throw new \InvalidArgumentException('Admin note must be a string');
        if (is_string($note) && mb_strlen($note) > 2000) throw new \InvalidArgumentException('Admin note must be at most 2000 characters');
        $subtotal = 0;
        foreach ($lines as $line) {
            $lineId = Arr::str($line, 'id');
            $qty = $linePatch[$lineId] ?? Arr::int($line, 'qty');
            $subtotal += $qty * Arr::int($line, 'unit_price_minor');
        }
        if ($discount > $subtotal) throw new \InvalidArgumentException('Discount cannot exceed the order subtotal');
        $currency = Arr::str($order, 'currency', 'VND');
        $taxInclusive = (bool) Arr::int($order, 'tax_inclusive');
        // Tax is recomputed from the checkout evidence (destination +
        // per-line tax class); checkout taxes line totals before discount,
        // so only the edited quantities change the result. Without evidence
        // the stored tax is kept (legacy / seeded rows).
        $tax = Arr::int($order, 'tax_minor');
        $taxEvidence = $this->decodeTaxEvidence($order);
        $taxRecomputed = false;
        $newEvidenceJson = null;
        if ($taxEvidence !== []) {
            $recomputed = $this->recomputeTax($taxEvidence, $lines, $linePatch, $currency, $taxInclusive);
            $tax = $recomputed['total_minor'];
            $newEvidenceJson = json_encode($recomputed['lines'], JSON_THROW_ON_ERROR);
            $taxRecomputed = true;
        }
        // Checkout parity (PlaceOrderService): tax-inclusive totals already
        // contain the tax, so it is not added again to the grand total.
        $grand = $subtotal - $discount + $shipping + ($taxInclusive ? 0 : $tax);
        $changes = [
            'lines' => $linePatch,
            'shipping_minor' => $shipping,
            'discount_minor' => $discount,
            'subtotal_minor' => $subtotal,
            'tax_minor' => $tax,
            'tax_recomputed' => $taxRecomputed,
            'grand_total_minor' => $grand,
            'admin_note' => $note,
            'reason' => $reason,
        ];
        Database::transaction(function () use ($id, $linePatch, $subtotal, $discount, $shipping, $tax, $grand, $note, $newEvidenceJson): void {
            foreach ($linePatch as $lineId => $qty) {
                if ($qty === 0) $this->orders->deleteLine($lineId);
                else $this->orders->updateLineQty($lineId, $qty);
            }
            $row = [
                'subtotal_minor' => $subtotal,
                'discount_minor' => $discount,
                'shipping_minor' => $shipping,
                'tax_minor' => $tax,
                'grand_total_minor' => $grand,
                'admin_note' => $note,
            ];
            if ($newEvidenceJson !== null) $row['tax_evidence_json'] = $newEvidenceJson;
            $this->orders->updateOrderRow($id, $row);
        });
        Audit::log('order.edited', ['order_id' => $id, 'actor' => $actor, 'changes' => $changes]);
        return $this->show($id) ?? throw new \RuntimeException('Order not found');
    }
    /** @return array<string, mixed> */
    public function transition(string $id, string $to, string $actor, string $reason = '', string $idempotencyKey = ''): array
    {
        if ($idempotencyKey !== '') {
            $existing = $this->orders->findTransitionByIdempotency($id, $idempotencyKey);
            if ($existing !== null) {
                if (Arr::str($existing, 'to_state') !== $to || Arr::str($existing, 'reason') !== $reason) throw new \InvalidArgumentException('Idempotency key conflicts with the transition request');
                return $this->orders->find($id) ?? throw new \RuntimeException('Order not found');
            }
        }
        $before = $this->orders->find($id) ?? throw new \RuntimeException('Order not found');
        $from = Arr::str($before, 'state');
        $result = $this->state->transition($id, $to, $actor, $reason);
        if ($to === 'paid') {
            $this->orders->markPaymentsCaptured($id);
            // Batch 2 W0-3d safety net: the paid transition is the point
            // where the order is settled, so re-emit `payment.captured`
            // for every payment of the order currently in
            // `captured|settled`. This covers the paths that never go
            // through PaymentCommandService — admin-mark-paid (payments
            // are marked captured by direct row update above), provider
            // webhooks and reconciliation (which set the payment state
            // without emitting). It must run here, after
            // markPaymentsCaptured(): `order.transitioned` fires inside
            // state->transition(), before the payments are captured, so a
            // listener on that event alone would see the payment still
            // pending. Every known `payment.captured` listener is
            // idempotent per order/payment (loyalty earn key, affiliate
            // per-order ledger, notification delivery key, analytics
            // event_id), so a second emission after an API capture is a
            // safe replay, not a double accrual.
            foreach ($this->orders->payments($id) as $paymentRow) {
                if (!in_array(Arr::str($paymentRow, 'state'), ['captured', 'settled'], true)) continue;
                $paymentId = Arr::str($paymentRow, 'id');
                if ($paymentId === '') continue;
                Event::emit('payment.captured', ['order_id' => $id, 'payment_id' => $paymentId]);
            }
            // Commission snapshot -> ledger is best effort: a ledger
            // misconfiguration must never roll back a paid order.
            try { $this->vendorLedger()->recordSalesForOrder($id); } catch (\Throwable $e) { error_log('[vendor-ledger] sale recording failed: ' . $e->getMessage()); }
        }
        if ($idempotencyKey !== '') $this->orders->logTransition(['id' => Ids::new(), 'order_id' => $id, 'from_state' => $from, 'to_state' => $to, 'actor' => $actor, 'reason' => $reason, 'idempotency_key' => $idempotencyKey, 'created_at' => date('Y-m-d H:i:s')]);
        return $result;
    }
    /** Refund whatever is left (grand total minus refunded): one click for staff. */
    /** @return array<string, mixed> */
    public function refundRemaining(string $id, string $actor, string $reason, string $idempotencyKey): array
    {
        $order = $this->orders->find($id);
        if ($order === null) throw new \RuntimeException('Order not found');
        $remaining = Arr::int($order, 'grand_total_minor') - $this->orders->refundedTotal($id);
        if ($remaining <= 0) throw new \InvalidArgumentException('Nothing left to refund');
        return $this->refund($id, $remaining, $actor, $reason, $idempotencyKey);
    }

    /**
     * Refund-to-credit: remaining value becomes customer store credit instead
     * of a provider refund. State machine and idempotency mirror refund().
     * @return array{order: array<string, mixed>, credit: array<string, mixed>}
     */
    public function refundToCredit(string $id, string $actor, string $reason, string $idempotencyKey): array
    {
        if ($idempotencyKey === '') throw new \InvalidArgumentException('Idempotency-Key is required');
        $order = $this->orders->find($id);
        if ($order === null) throw new \RuntimeException('Order not found');
        $customerId = Arr::nullableStr($order, 'customer_id');
        if ($customerId === null || $customerId === '') throw new \InvalidArgumentException('Only customer orders can refund to credit');
        $remaining = Arr::int($order, 'grand_total_minor') - $this->orders->refundedTotal($id);
        if ($remaining <= 0) throw new \InvalidArgumentException('Nothing left to refund');
        $gifts = new \App\Modules\Promotion\Application\GiftCreditService();
        $replay = $gifts->findByKey('credit-refund:' . $idempotencyKey);
        if ($replay !== null) return ['order' => $order, 'credit' => $replay];
        return Database::transaction(function () use ($gifts, $id, $customerId, $remaining, $order, $idempotencyKey, $actor, $reason): array {
            $credit = $gifts->issueCredit(null, $customerId, 'store_credit', $remaining, Arr::str($order, 'currency', 'VND'), 'credit-refund:' . $idempotencyKey, null, $id);
            $updated = $this->state->transition($id, $remaining === Arr::int($order, 'grand_total_minor') ? 'refunded' : 'partially_refunded', $actor, $reason !== '' ? $reason : 'refund to store credit');
            return ['order' => $updated, 'credit' => $credit];
        });
    }

    /** @param array<int, array<string, mixed>> $allocation
     * @return array<string, mixed>
     */
    public function refund(string $id, int $amount, string $actor, string $reason = '', string $idempotencyKey = '', array $allocation = []): array
    {
        if ($idempotencyKey === '') throw new \InvalidArgumentException('Idempotency-Key is required');
        $existingRefund = $this->orders->findRefundByIdempotency($idempotencyKey);
        if ($existingRefund !== null) {
            if (Arr::str($existingRefund, 'order_id') !== $id || Arr::int($existingRefund, 'amount_minor') !== $amount || Arr::str($existingRefund, 'reason') !== $reason) throw new \InvalidArgumentException('Idempotency key conflicts with the refund request');
            try { $this->vendorLedger()->recordRefund($id, $amount, $idempotencyKey, $allocation); } catch (\Throwable $e) { error_log('[vendor-ledger] refund replay recording failed: ' . $e->getMessage()); }
            return $this->orders->find($id) ?? throw new \RuntimeException('Order not found');
        }
        $order = $this->orders->find($id); if ($order === null) throw new \RuntimeException('Order not found');
        $payment = $this->orders->payments($id)[0] ?? null; if (!is_array($payment)) throw new \RuntimeException('No payment to refund');
        $remaining = Arr::int($order, 'grand_total_minor') - $this->orders->refundedTotal($id);
        if ($amount <= 0 || $amount > $remaining) throw new \InvalidArgumentException('Invalid refund amount');
        \App\Modules\Shared\Hooks\Hooks::fire(\App\Modules\Shared\Hooks\HookName::RefundBeforeIssue, ['order_id' => $id, 'amount_minor' => $amount, 'actor' => $actor, 'reason' => $reason]);
        $paymentId = Arr::requiredStr($payment, 'id');
        $operation = new PaymentOperation(Ids::new(), $paymentId, 'refund', new Money($amount, Arr::str($order, 'currency', 'VND')), 'refund:' . $idempotencyKey);
        $result = $this->payments->execute($operation, $this->provider, ['order_id' => $id, 'actor' => $actor, 'reason' => $reason]);
        if (!$result->ok) throw new \RuntimeException($result->message ?? 'Payment provider refund failed');
        Database::transaction(function () use ($id, $paymentId, $amount, $reason, $remaining, $actor, $idempotencyKey, $order, $allocation): void {
            $this->orders->createRefund(['id' => Ids::new(), 'order_id' => $id, 'payment_id' => $paymentId, 'amount_minor' => $amount, 'reason' => $reason, 'state' => 'done', 'idempotency_key' => $idempotencyKey, 'evidence_json' => $allocation === [] ? null : json_encode(['lines' => $allocation], JSON_THROW_ON_ERROR)]);
            $this->state->transition($id, $amount === $remaining ? 'refunded' : 'partially_refunded', $actor, $reason);
            $customerId = Arr::nullableStr($order, 'customer_id');
            if ($customerId !== null) $this->engagement->reverseForRefund($customerId, $id, $amount, Arr::int($order, 'grand_total_minor'), 'loyalty-refund:' . $idempotencyKey);
        });
        try { $this->vendorLedger()->recordRefund($id, $amount, $idempotencyKey, $allocation); } catch (\Throwable $e) { error_log('[vendor-ledger] refund recording failed: ' . $e->getMessage()); }
        Audit::log('commerce.order.refund', ['order_id' => $id, 'payment_id' => $paymentId, 'amount_minor' => $amount, 'actor' => $actor]);
        Metrics::counter('commerce_refunds_total'); Event::emit('order.refunded', ['order_id' => $id, 'amount_minor' => $amount, 'idempotency_key' => $idempotencyKey, 'allocation' => $allocation]);
        $updated = $this->orders->find($id); if ($updated === null) throw new \RuntimeException('Order lost after refund'); return $updated;
    }

    /** @param array<int, array<string, mixed>> $lines */
    public function refundLines(string $id, array $lines, string $actor, string $reason, string $key): array
    {
        if ($lines === []) throw new \InvalidArgumentException('Refund lines are required');
        $orderLines = [];
        foreach ($this->orders->lines($id) as $line) $orderLines[Arr::requiredStr($line, 'id')] = $line;
        $allocation = [];
        $amount = 0;
        foreach ($lines as $line) {
            $lineId = Arr::requiredStr($line, 'order_line_id'); $qty = Arr::requiredInt($line, 'qty');
            if ($qty <= 0 || !isset($orderLines[$lineId]) || $qty > Arr::requiredInt($orderLines[$lineId], 'qty')) throw new \InvalidArgumentException('Invalid refund line quantity');
            $allocation[] = ['order_line_id' => $lineId, 'qty' => $qty];
            $amount += $qty * Arr::requiredInt($orderLines[$lineId], 'unit_price_minor');
        }
        return $this->refund($id, $amount, $actor, $reason, $key, $allocation);
    }

    /**
     * Stored checkout tax evidence (`taxes_json`: one entry per priced line
     * with `variant_id`, `tax_class` and `evidence.destination`). Returns
     * [] when the order carries no usable evidence.
     *
     * @param array<string, mixed> $order
     * @return array<int, array<string, mixed>>
     */
    private function decodeTaxEvidence(array $order): array
    {
        $raw = $order['tax_evidence_json'] ?? null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) return [];
            $raw = $decoded;
        }
        if (!is_array($raw)) return [];
        $out = [];
        foreach (array_values($raw) as $entry) {
            if (is_array($entry)) $out[] = self::stringKeyed($entry);
        }
        return $out;
    }

    /**
     * @param array<mixed, mixed> $value
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) $out[$key] = $item;
        }
        return $out;
    }

    /**
     * Re-run the bound TaxProvider over the edited lines, reusing the
     * checkout destination + per-line tax class from the stored evidence.
     * Same call shape as PricingEngine::quote().
     *
     * @param array<int, array<string, mixed>> $evidence
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, int> $linePatch
     * @return array{total_minor: int, lines: array<int, array<string, mixed>>}
     */
    private function recomputeTax(array $evidence, array $lines, array $linePatch, string $currency, bool $taxInclusive): array
    {
        $destination = [];
        $taxClassByVariant = [];
        foreach ($evidence as $entry) {
            $variant = Arr::str($entry, 'variant_id');
            $class = Arr::str($entry, 'tax_class');
            if ($variant !== '' && $class !== '') $taxClassByVariant[$variant] = $class;
            if ($destination === []) $destination = $this->evidenceDestination($entry);
        }
        $taxLines = [];
        foreach ($lines as $line) {
            $lineId = Arr::str($line, 'id');
            $qty = $linePatch[$lineId] ?? Arr::int($line, 'qty');
            if ($qty <= 0) continue;
            $unit = Arr::int($line, 'unit_price_minor');
            $variant = Arr::str($line, 'variant_id');
            $taxLines[] = [
                'variant_id' => $variant,
                'sku' => Arr::str($line, 'sku'),
                'name' => Arr::str($line, 'name'),
                'qty' => $qty,
                'unit_price_minor' => $unit,
                'line_total_minor' => $qty * $unit,
                'tax_class' => $taxClassByVariant[$variant] ?? 'standard',
            ];
        }
        if ($taxLines === []) return ['total_minor' => 0, 'lines' => []];
        $provider = $this->tax ?? new NativeTaxProvider();
        try {
            $result = $provider->calculate(
                ['currency' => $currency, 'context' => ['destination' => $destination, 'tax_inclusive' => $taxInclusive], 'tax_inclusive' => $taxInclusive],
                $taxLines,
            );
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Tax could not be recomputed: ' . $e->getMessage(), 0, $e);
        }
        $total = $result['total_minor'];
        if ($total < 0 || $total > Money::MAX_MINOR) {
            throw new \InvalidArgumentException('Tax provider returned an invalid total');
        }
        return ['total_minor' => $total, 'lines' => array_values($result['lines'])];
    }

    /**
     * Destination captured at checkout: `evidence.destination` on a plain
     * tax line, or the first rule destination on a compound line.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function evidenceDestination(array $entry): array
    {
        $nested = $entry['evidence'] ?? null;
        if (is_array($nested)) {
            if (is_array($nested['destination'] ?? null)) return self::stringKeyed($nested['destination']);
            $rules = $nested['rules'] ?? null;
            if (is_array($rules)) {
                foreach ($rules as $rule) {
                    if (is_array($rule) && is_array($rule['destination'] ?? null)) return self::stringKeyed($rule['destination']);
                }
            }
        }
        return is_array($entry['destination'] ?? null) ? self::stringKeyed($entry['destination']) : [];
    }

    private function vendorLedger(): VendorPayoutService
    {
        return $this->vendorPayouts ?? new VendorPayoutService();
    }
}
