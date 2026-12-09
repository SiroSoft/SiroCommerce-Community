<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CustomerWallet;

use App\Contracts\ExtensionInterface;
use App\Modules\Checkout\Application\CheckoutTenderRegistry;
use App\Support\Arr;
use Siro\Core\Event;

require_once __DIR__ . '/src/CustomerWalletService.php';
require_once __DIR__ . '/src/CustomerWalletController.php';

/**
 * Free Siro extension: customer wallet.
 *
 * Stored-value balance per (store, channel, customer, currency) over
 * an append-only ledger. Shoppers select a wallet amount at checkout;
 * the debit lands inside the order transaction through the core
 * checkout-tender registry (full or partial payment, remainder by the
 * chosen payment method). Refunds and cancellations return wallet
 * money cumulatively, exactly once. Staff credit/adjust with a
 * mandatory reason and idempotency key. Customer card top-up is not
 * wired to a payment provider yet and refuses honestly.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/customer-wallet';
    public const VERSION = '1.0.0';

    /** @var array<string, bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_allow_partial' => true,
    ];

    /** @var list<array{event: string, handle: int}> */
    private static array $eventHandles = [];

    public static function id(): string
    {
        return self::EXTENSION_ID;
    }

    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return [
            'id' => self::id(),
            'version' => self::VERSION,
            'requires' => ['core' => self::compatibleCore(), 'commerce' => self::compatibleCommerce()],
            'capabilities' => ['customer-wallet:read', 'customer-wallet:manage'],
            'permissions' => ['customer-wallet:manage'],
            'migrations' => ['migrations/20261207140001_create_ext_customer_wallet.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Customer wallet', 'section' => 'Commerce'],
                'storefront' => ['my-account', 'checkout'],
            ],
            'admin' => [
                'label' => 'Customer wallet',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Wallet overview', 'type' => 'table', 'endpoint' => 'admin/overview', 'permission' => 'customer-wallet:manage'],
                    ['key' => 'wallets', 'title' => 'Customer wallets', 'type' => 'table', 'endpoint' => 'admin/wallets', 'permission' => 'customer-wallet:manage'],
                    ['key' => 'settings', 'title' => 'Wallet settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'customer-wallet:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, bool> */
    public function config(): array
    {
        return self::CONFIG;
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return [];
    }

    public function boot(): void
    {
        $this->shutdown();
        $service = new CustomerWalletService();
        CheckoutTenderRegistry::register(self::EXTENSION_ID, $service);
        self::$eventHandles[] = ['event' => 'order.refunded', 'handle' => Event::on('order.refunded', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) {
                return;
            }
            try {
                $service->onOrderRefunded(Arr::row($payload));
            } catch (\Throwable $exception) {
                // Never break the refund flow; the cumulative return is
                // recomputed on the next signal for this order.
                error_log('[customer-wallet] refund return failed: ' . $exception->getMessage());
            }
        })];
        self::$eventHandles[] = ['event' => 'order.transitioned', 'handle' => Event::on('order.transitioned', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) {
                return;
            }
            try {
                $service->onOrderTransitioned(Arr::row($payload));
            } catch (\Throwable $exception) {
                error_log('[customer-wallet] transition return failed: ' . $exception->getMessage());
            }
        })];
        // Credit-memo refunds settle without order.refunded, and RMA
        // refunds settle without a refunds row: both must still
        // return the wallet portion.
        self::$eventHandles[] = ['event' => 'credit_memo.issued', 'handle' => Event::on('credit_memo.issued', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) {
                return;
            }
            try {
                $service->onCreditMemoIssued(Arr::row($payload));
            } catch (\Throwable $exception) {
                error_log('[customer-wallet] credit-memo return failed: ' . $exception->getMessage());
            }
        })];
        self::$eventHandles[] = ['event' => 'refund.completed', 'handle' => Event::on('refund.completed', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) {
                return;
            }
            try {
                $service->onRefundCompleted(Arr::row($payload));
            } catch (\Throwable $exception) {
                error_log('[customer-wallet] RMA return failed: ' . $exception->getMessage());
            }
        })];
        // Enable-time sweep (GiftCards precedent): returns that
        // settled while disabled issue here. Forced because the
        // lifecycle service boots before flipping state to enabled.
        try {
            $service->sweepOutstandingReturns(true);
        } catch (\Throwable $exception) {
            error_log('[customer-wallet] return sweep failed: ' . $exception->getMessage());
        }
    }

    public function shutdown(): void
    {
        CheckoutTenderRegistry::unregister(self::EXTENSION_ID);
        foreach (self::$eventHandles as $entry) {
            Event::off($entry['event'], $entry['handle']);
        }
        self::$eventHandles = [];
    }
}
