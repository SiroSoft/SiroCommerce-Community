<?php

declare(strict_types=1);

namespace App\Modules\Checkout\Contracts;

/**
 * A checkout tender contributed by an extension (e.g. a customer wallet):
 * money the shopper already holds with the store, applied against the
 * amount due at place time, inside the order transaction.
 *
 * Contract for implementers:
 * - Called INSIDE the PlaceOrderService database transaction. Throwing
 *   aborts the whole place (order, reservations and tender all roll
 *   back); returning [] means "no tender for this cart" and is not an
 *   error. Money failures must throw, never silently apply less than
 *   the shopper selected without recording the applied amount.
 * - The applied amount must be 0 < amount <= context amount_due_minor
 *   and in the context currency; the registry rejects anything else
 *   fail-closed before the order total is reduced.
 * - Idempotency: the same context idempotency_key may be replayed by a
 *   transaction retry; debiting twice for one key is a money bug. Key
 *   the ledger movement on the place idempotency key.
 * - The shopper identity in context is the raw member/cart stamp;
 *   resolve it to the canonical customer profile before touching money
 *   and refuse when it does not match the tender selection owner.
 */
interface CheckoutTender
{
    /**
     * @param array<string, mixed> $context cart_id, order_id, customer_id
     *        (member stamp, may be null), cart_customer_id, currency,
     *        amount_due_minor, scope (store/channel metadata),
     *        idempotency_key (the place-order key)
     * @return list<array{provider: string, amount_minor: int, currency: string, reference: string}>
     *         Applied tenders; empty when this provider has nothing to apply.
     */
    public function applyTender(array $context): array;

    /**
     * Reverse a tender applied for an order whose payment authorization
     * then failed (the order transaction already committed, so a plain
     * rollback is no longer possible). Must be idempotent on the place
     * idempotency key and a no-op when nothing was applied. The context
     * carries the same fields as applyTender plus tenders (the rows
     * applyTender returned).
     *
     * @param array<string, mixed> $context
     */
    public function rollbackTender(array $context): void;
}
