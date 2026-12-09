<?php

declare(strict_types=1);

namespace App\Modules\Checkout\Application;

use App\Modules\Checkout\Contracts\CheckoutTender;
use App\Support\Arr;

/**
 * Extension checkout tenders (stored-value money applied at place time),
 * mirroring ShippingFeeAdjusterRegistry's shape with one deliberate
 * difference: tender failures are NEVER swallowed. A shipping fee that
 * fails to price can fall back to the base fee; a wallet debit that
 * fails half-way must abort the order instead of charging the shopper
 * a different amount than the one they confirmed.
 *
 * Providers run in registration order against the shrinking amount due.
 * Every returned tender is validated fail-closed (positive integer
 * minor units, context currency, never more than the remaining due)
 * before PlaceOrderService reduces the order total by it.
 */
final class CheckoutTenderRegistry
{
    /** @var array<string, CheckoutTender> */
    private static array $tenders = [];

    public static function register(string $id, CheckoutTender $tender): void
    {
        self::$tenders[$id] = $tender;
    }

    public static function unregister(string $id): void
    {
        unset(self::$tenders[$id]);
    }

    public static function reset(): void
    {
        self::$tenders = [];
    }

    public static function has(): bool
    {
        return self::$tenders !== [];
    }

    /**
     * Apply every registered tender against the amount due.
     *
     * @param array<string, mixed> $context See CheckoutTender::applyTender();
     *        amount_due_minor is replaced with the remaining due before
     *        each provider runs.
     * @return list<array{provider: string, amount_minor: int, currency: string, reference: string}>
     */
    public static function applyAll(array $context): array
    {
        if (self::$tenders === []) {
            return [];
        }
        $currency = strtoupper(Arr::str($context, 'currency', 'VND'));
        $remaining = Arr::int($context, 'amount_due_minor');
        if ($remaining <= 0) {
            return [];
        }
        $applied = [];
        foreach (self::$tenders as $id => $tender) {
            if ($remaining <= 0) {
                break;
            }
            $context['amount_due_minor'] = $remaining;
            foreach ($tender->applyTender($context) as $appliedRow) {
                // Runtime-validate the tender's claim; a plugin must
                // never be trusted with the amount it says it took.
                /** @var array<string, mixed> $row */
                $row = $appliedRow;
                $amount = $row['amount_minor'] ?? null;
                if (!is_int($amount) || $amount <= 0 || $amount > $remaining) {
                    throw new \RuntimeException('Checkout tender ' . $id . ' returned an invalid amount');
                }
                if (strtoupper(Arr::str($row, 'currency')) !== $currency) {
                    throw new \RuntimeException('Checkout tender ' . $id . ' returned a currency mismatch');
                }
                $provider = Arr::str($row, 'provider');
                $reference = Arr::str($row, 'reference');
                if ($provider === '' || $reference === '') {
                    throw new \RuntimeException('Checkout tender ' . $id . ' returned no reference');
                }
                $applied[] = [
                    'provider' => $provider,
                    'amount_minor' => $amount,
                    'currency' => $currency,
                    'reference' => $reference,
                ];
                $remaining -= $amount;
            }
        }
        return $applied;
    }

    /**
     * Reverse tenders after a post-commit payment authorization failure.
     * Best-effort per provider (mirrors the gift rollback in
     * PlaceOrderService): one provider failing must not stop the others
     * from returning shopper money; failures are logged for follow-up.
     *
     * @param array<string, mixed> $context
     */
    public static function rollbackAll(array $context): void
    {
        foreach (self::$tenders as $id => $tender) {
            try {
                $tender->rollbackTender($context);
            } catch (\Throwable $exception) {
                error_log('[checkout-tender] rollback failed for ' . $id . ': ' . $exception->getMessage());
            }
        }
    }
}
