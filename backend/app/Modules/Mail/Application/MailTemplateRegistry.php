<?php

declare(strict_types=1);

namespace App\Modules\Mail\Application;

use App\Support\Mailer;

/**
 * Extension mail-template registry (Batch 1 Platform §2.4).
 *
 * Extensions send mail by event through this registry only — never by
 * hardcoding another template into OrderNotificationListener (core).
 * An extension registers `event → template` in its boot():
 *
 *   MailTemplateRegistry::register('email_capture.subscribed', 'welcome', ['coupon_code']);
 *
 * Templates are text-only, rendered here and sent through the existing
 * provider via Mailer::send() (no HTML in batch 1, per Mailer.php).
 * Only built-in templates can be registered today; a custom template body
 * is out of scope for batch 1 (batch-1 plugins use `abandoned_cart` and
 * `welcome`; batch-2 Wave-0 adds the `review_request` template (C6) and the
 * four `preorder_*` templates below). Registering an unknown template key
 * fails fast. The `siro/review-requests` plugin binds its
 * `review-requests.due` event to `review_request` in boot(); `coupon_note`
 * is the optional Pro disclosure sentence (empty for Free sends).
 */
final class MailTemplateRegistry
{
    /** @var array<string, array{template: string, variables: list<string>}> */
    private static array $bindings = [];

    /** @var array<string, array{variables: list<string>}> */
    private static array $templates = [];

    private static bool $defaultsRegistered = false;

    /**
     * @param list<mixed> $variables Variable names the template accepts.
     */
    public static function register(string $event, string $templateKey, array $variables): void
    {
        self::ensureDefaults();
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/', $event)) throw new \InvalidArgumentException('Mail event name is invalid: ' . $event);
        if (!isset(self::$templates[$templateKey])) throw new \InvalidArgumentException('Unknown mail template: ' . $templateKey);
        $names = [];
        foreach ($variables as $variable) {
            if (!is_string($variable) || preg_match('/^[a-z][a-z0-9_]*$/', $variable) !== 1) throw new \InvalidArgumentException('Mail template variable is invalid');
            $names[] = $variable;
        }
        self::$bindings[$event] = ['template' => $templateKey, 'variables' => array_values(array_unique($names))];
    }

    public static function templateFor(string $event): ?string
    {
        self::ensureDefaults();
        return self::$bindings[$event]['template'] ?? null;
    }

    /** @return list<string> */
    public static function variablesFor(string $templateKey): array
    {
        self::ensureDefaults();
        return self::$templates[$templateKey]['variables'] ?? [];
    }

    /** @return array<string, array{template: string, variables: list<string>}> */
    public static function all(): array
    {
        self::ensureDefaults();
        return self::$bindings;
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    public static function render(string $templateKey, array $variables): array
    {
        self::ensureDefaults();
        if (!isset(self::$templates[$templateKey])) throw new \InvalidArgumentException('Unknown mail template: ' . $templateKey);
        return match ($templateKey) {
            'abandoned_cart' => self::renderAbandonedCart($variables),
            'welcome' => self::renderWelcome($variables),
            'review_request' => self::renderReviewRequest($variables),
            'preorder_confirmed' => self::renderPreorderConfirmed($variables),
            'preorder_date_changed' => self::renderPreorderDateChanged($variables),
            'preorder_ready' => self::renderPreorderReady($variables),
            'preorder_cancelled' => self::renderPreorderCancelled($variables),
            default => throw new \InvalidArgumentException('Unknown mail template: ' . $templateKey),
        };
    }

    /**
     * Resolve the event's template, render it and send it text-only.
     * Returns false when no template is bound to the event (nothing sent)
     * or when delivery fails; never throws.
     * @param array<string, mixed> $variables
     */
    public static function send(string $event, string $to, array $variables): bool
    {
        $template = self::templateFor($event);
        if ($template === null) return false;
        try {
            $rendered = self::render($template, $variables);
        } catch (\InvalidArgumentException) {
            return false;
        }
        return Mailer::send($to, $rendered['subject'], $rendered['body']);
    }

    /** Test isolation: clears bindings and re-registers defaults on next use. */
    public static function reset(): void
    {
        self::$bindings = [];
        self::$templates = [];
        self::$defaultsRegistered = false;
    }

    private static function ensureDefaults(): void
    {
        if (self::$defaultsRegistered) return;
        self::$defaultsRegistered = true;
        self::$templates['abandoned_cart'] = ['variables' => ['customer_name', 'cart_url', 'lines', 'coupon_code']];
        self::$templates['welcome'] = ['variables' => ['customer_name', 'coupon_code']];
        self::$templates['review_request'] = ['variables' => ['customer_name', 'product_name', 'review_url', 'coupon_note']];
        // W0-5d (SPEC-pre-order §7): the four preorder transactional
        // templates. Variable lists are the spec's, verbatim.
        self::$templates['preorder_confirmed'] = ['variables' => ['customer_name', 'product_name', 'expected_date', 'order_number', 'order_url']];
        self::$templates['preorder_date_changed'] = ['variables' => ['customer_name', 'product_name', 'old_date', 'new_date', 'order_number', 'order_url']];
        self::$templates['preorder_ready'] = ['variables' => ['customer_name', 'product_name', 'order_number', 'order_url']];
        self::$templates['preorder_cancelled'] = ['variables' => ['customer_name', 'product_name', 'cancel_reason', 'order_number', 'order_url']];
        self::$bindings['cart.abandoned'] = ['template' => 'abandoned_cart', 'variables' => ['customer_name', 'cart_url', 'lines', 'coupon_code']];
        // Default bindings for the preorder events, same pattern as
        // cart.abandoned above: the C3 lane emits these events and the
        // platform renders + sends the bound template.
        self::$bindings['preorder.confirmed'] = ['template' => 'preorder_confirmed', 'variables' => ['customer_name', 'product_name', 'expected_date', 'order_number', 'order_url']];
        self::$bindings['preorder.date_changed'] = ['template' => 'preorder_date_changed', 'variables' => ['customer_name', 'product_name', 'old_date', 'new_date', 'order_number', 'order_url']];
        self::$bindings['preorder.ready'] = ['template' => 'preorder_ready', 'variables' => ['customer_name', 'product_name', 'order_number', 'order_url']];
        self::$bindings['preorder.cancelled'] = ['template' => 'preorder_cancelled', 'variables' => ['customer_name', 'product_name', 'cancel_reason', 'order_number', 'order_url']];
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderAbandonedCart(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $url = self::text($variables, 'cart_url', '');
        $coupon = self::text($variables, 'coupon_code', '');
        $lines = $variables['lines'] ?? [];
        $items = [];
        if (is_array($lines)) {
            foreach ($lines as $line) {
                if (!is_array($line)) continue;
                $itemName = self::text($line, 'name', '');
                if ($itemName === '') continue;
                $qtyRaw = $line['qty'] ?? 1;
                $qty = is_numeric($qtyRaw) ? (int) $qtyRaw : 1;
                $items[] = '- ' . $itemName . ($qty > 1 ? ' x ' . $qty : '');
            }
        }
        $body = 'Hi ' . $name . ",\n\n";
        $body .= "You left items in your cart:\n";
        $body .= $items === [] ? "- Your cart is waiting for you.\n" : implode("\n", $items) . "\n";
        if ($url !== '') $body .= "\nComplete your purchase here: " . $url . "\n";
        if ($coupon !== '') $body .= "\nUse coupon " . $coupon . " at checkout for a discount.\n";
        $body .= "\nThanks for shopping with SiroCommerce.";
        return ['subject' => 'Your cart is waiting for you', 'body' => $body];
    }

    /**
     * Batch 2 Wave-0 W0-1: post-purchase review request (C6).
     * Text-only. The review URL goes on its own line (bare URL, no HTML
     * anchor) plus a one-line plain-text fallback for when the link fails.
     * `coupon_note` is optional: empty for Free sends; the Pro step emails
     * pass the disclosure sentence (a coupon follows publication of the
     * review and any rating qualifies). The subject always names the
     * product when it is known.
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderReviewRequest(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $product = self::text($variables, 'product_name', '');
        $url = self::text($variables, 'review_url', '');
        $couponNote = self::text($variables, 'coupon_note', '');
        $subject = $product !== ''
            ? 'How was your ' . $product . '? — a quick review helps'
            : 'How was your order? — a quick review helps';
        $body = 'Hi ' . $name . ",\n\n";
        $body .= $product !== ''
            ? 'Thanks for your recent order! How was your ' . $product . "?\n"
            : "Thanks for your recent order! How was it?\n";
        $body .= "We would love to hear what you thought — it only takes a minute.\n";
        if ($url !== '') $body .= "\nLeave your review here:\n" . $url . "\n";
        $body .= "\nOr open your account, go to Reviews, and find your order there.\n";
        if ($couponNote !== '') $body .= "\n" . $couponNote . "\n";
        $body .= "\nThanks for shopping with SiroCommerce.";
        return ['subject' => $subject, 'body' => $body];
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderWelcome(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $coupon = self::text($variables, 'coupon_code', '');
        $body = 'Hi ' . $name . ",\n\nThanks for subscribing to SiroCommerce!\n";
        if ($coupon !== '') $body .= "\nHere is your welcome coupon: " . $coupon . "\nUse it at checkout before it expires.\n";
        $body .= "\nWelcome aboard.";
        return ['subject' => 'Welcome to SiroCommerce', 'body' => $body];
    }

    /**
     * Preorder transactional mail (W0-5d). All four are text-only, same
     * shape as the two built-ins above; no delivery date is ever promised
     * — the expected date is a merchant commitment, not a shipping date.
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderPreorderConfirmed(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $product = self::text($variables, 'product_name', 'your item');
        $date = self::text($variables, 'expected_date', 'to be confirmed');
        $orderNumber = self::text($variables, 'order_number', '');
        $url = self::text($variables, 'order_url', '');
        $body = 'Hi ' . $name . ",\n\n";
        $body .= 'Thanks for pre-ordering ' . $product . ".\n";
        $body .= 'Expected date: ' . $date . ".\n";
        if ($orderNumber !== '') $body .= 'Order number: ' . $orderNumber . ".\n";
        $body .= "We will email you if the expected date changes and again when your pre-order is ready.\n";
        if ($url !== '') $body .= "\nYou can follow your pre-order here: " . $url . "\n";
        $body .= "\nThanks for shopping with SiroCommerce.";
        return ['subject' => 'Your pre-order is confirmed' . ($product !== '' ? ': ' . $product : ''), 'body' => $body];
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderPreorderDateChanged(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $product = self::text($variables, 'product_name', 'your item');
        $old = self::text($variables, 'old_date', 'to be confirmed');
        $new = self::text($variables, 'new_date', 'to be confirmed');
        $orderNumber = self::text($variables, 'order_number', '');
        $url = self::text($variables, 'order_url', '');
        $body = 'Hi ' . $name . ",\n\n";
        $body .= 'The expected date for your pre-order of ' . $product . " has changed.\n";
        $body .= 'Previous expected date: ' . $old . ".\n";
        $body .= 'New expected date: ' . $new . ".\n";
        if ($orderNumber !== '') $body .= 'Order number: ' . $orderNumber . ".\n";
        $body .= "Sorry for the change — we will email you again if the date moves or when your pre-order is ready.\n";
        if ($url !== '') $body .= "\nYou can follow your pre-order here: " . $url . "\n";
        $body .= "\nThanks for shopping with SiroCommerce.";
        return ['subject' => 'Expected date changed for your pre-order' . ($product !== '' ? ': ' . $product : ''), 'body' => $body];
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderPreorderReady(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $product = self::text($variables, 'product_name', 'your item');
        $orderNumber = self::text($variables, 'order_number', '');
        $url = self::text($variables, 'order_url', '');
        $body = 'Hi ' . $name . ",\n\n";
        $body .= 'Good news — your pre-order of ' . $product . " is allocated and being prepared for shipment.\n";
        if ($orderNumber !== '') $body .= 'Order number: ' . $orderNumber . ".\n";
        $body .= "We will let you know once it ships.\n";
        if ($url !== '') $body .= "\nYou can follow your pre-order here: " . $url . "\n";
        $body .= "\nThanks for shopping with SiroCommerce.";
        return ['subject' => 'Your pre-order is ready' . ($product !== '' ? ': ' . $product : ''), 'body' => $body];
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{subject: string, body: string}
     */
    private static function renderPreorderCancelled(array $variables): array
    {
        $name = self::text($variables, 'customer_name', 'there');
        $product = self::text($variables, 'product_name', 'your item');
        $reason = self::text($variables, 'cancel_reason', '');
        $orderNumber = self::text($variables, 'order_number', '');
        $url = self::text($variables, 'order_url', '');
        $body = 'Hi ' . $name . ",\n\n";
        $body .= 'Your pre-order of ' . $product . " has been cancelled.\n";
        if ($reason !== '') $body .= 'Reason: ' . $reason . ".\n";
        if ($orderNumber !== '') $body .= 'Order number: ' . $orderNumber . ".\n";
        $body .= "A refund will follow through the store's normal refund process.\n";
        if ($url !== '') $body .= "\nYou can follow your order here: " . $url . "\n";
        $body .= "\nThanks for shopping with SiroCommerce.";
        return ['subject' => 'Your pre-order was cancelled' . ($product !== '' ? ': ' . $product : ''), 'body' => $body];
    }

    /**
     * @param array<mixed, mixed> $row
     */
    private static function text(array $row, string $key, string $fallback): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) && !is_numeric($value)) return $fallback;
        $trimmed = trim((string) $value);
        return $trimmed === '' ? $fallback : $trimmed;
    }
}
