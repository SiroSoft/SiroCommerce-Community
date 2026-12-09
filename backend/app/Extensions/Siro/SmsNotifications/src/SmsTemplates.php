<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SmsNotifications;

/**
 * Default SMS templates (5 locales) plus rendering/validation.
 *
 * Merchants may override any event+locale template in settings; missing
 * overrides fall back to the defaults here, and an unknown locale falls
 * back to English. Placeholders: {store_name}, {order_number},
 * {total}, {amount}, {tracking}, {code} (OTP only). Unknown
 * placeholders are rejected at save time so a typo never reaches a
 * customer's phone as literal braces.
 */
final class SmsTemplates
{
    /** @var list<string> */
    public const EVENTS = ['placed', 'paid', 'shipped', 'delivered', 'cancelled', 'refunded'];

    /** @var list<string> */
    public const LOCALES = ['en', 'vi', 'ja', 'de', 'zh'];

    /** @var list<string> */
    public const PLACEHOLDERS = ['store_name', 'order_number', 'total', 'amount', 'tracking', 'code'];

    public const MAX_LENGTH = 480;

    /** @return array<string, array<string, string>> event => locale => template */
    public static function defaults(): array
    {
        return [
            'placed' => [
                'en' => '{store_name}: Order {order_number} received. Total {total}. We will text you when it ships.',
                'vi' => '{store_name}: Đã nhận đơn {order_number}. Tổng {total}. Shop sẽ nhắn khi đơn được giao đi.',
                'ja' => '{store_name}: ご注文 {order_number} を受け付けました。合計 {total}。発送時にSMSでお知らせします。',
                'de' => '{store_name}: Bestellung {order_number} erhalten. Gesamt {total}. Wir melden uns per SMS beim Versand.',
                'zh' => '{store_name}：已收到订单 {order_number}，总计 {total}。发货时我们会短信通知您。',
            ],
            'paid' => [
                'en' => '{store_name}: Payment received for order {order_number} ({total}). Thank you!',
                'vi' => '{store_name}: Đã nhận thanh toán cho đơn {order_number} ({total}). Cảm ơn bạn!',
                'ja' => '{store_name}: ご注文 {order_number} のお支払いを確認しました（{total}）。ありがとうございます。',
                'de' => '{store_name}: Zahlung für Bestellung {order_number} erhalten ({total}). Vielen Dank!',
                'zh' => '{store_name}：订单 {order_number} 已付款（{total}），感谢您的购买！',
            ],
            'shipped' => [
                'en' => '{store_name}: Order {order_number} has shipped. Tracking: {tracking}',
                'vi' => '{store_name}: Đơn {order_number} đã được giao cho đơn vị vận chuyển. Mã vận đơn: {tracking}',
                'ja' => '{store_name}: ご注文 {order_number} を発送しました。追跡番号: {tracking}',
                'de' => '{store_name}: Bestellung {order_number} wurde versandt. Sendungsverfolgung: {tracking}',
                'zh' => '{store_name}：订单 {order_number} 已发货，物流单号：{tracking}',
            ],
            'delivered' => [
                'en' => '{store_name}: Order {order_number} was delivered. Enjoy!',
                'vi' => '{store_name}: Đơn {order_number} đã giao thành công. Chúc bạn hài lòng!',
                'ja' => '{store_name}: ご注文 {order_number} が配達されました。ありがとうございました。',
                'de' => '{store_name}: Bestellung {order_number} wurde zugestellt. Viel Freude!',
                'zh' => '{store_name}：订单 {order_number} 已送达，祝您购物愉快！',
            ],
            'cancelled' => [
                'en' => '{store_name}: Order {order_number} was cancelled. Contact us if this was a mistake.',
                'vi' => '{store_name}: Đơn {order_number} đã bị hủy. Liên hệ shop nếu đây là nhầm lẫn.',
                'ja' => '{store_name}: ご注文 {order_number} はキャンセルされました。お心当たりがない場合はご連絡ください。',
                'de' => '{store_name}: Bestellung {order_number} wurde storniert. Melden Sie sich bei Fragen.',
                'zh' => '{store_name}：订单 {order_number} 已取消。如有疑问请联系我们。',
            ],
            'refunded' => [
                'en' => '{store_name}: A refund of {amount} for order {order_number} is on its way.',
                'vi' => '{store_name}: Khoản hoàn {amount} cho đơn {order_number} đang được xử lý.',
                'ja' => '{store_name}: ご注文 {order_number} の返金 {amount} を処理中です。',
                'de' => '{store_name}: Eine Rückerstattung von {amount} für Bestellung {order_number} ist unterwegs.',
                'zh' => '{store_name}：订单 {order_number} 的退款 {amount} 正在处理中。',
            ],
            'otp' => [
                'en' => '{store_name}: Your verification code is {code}. It expires in 5 minutes. Never share it.',
                'vi' => '{store_name}: Mã xác thực của bạn là {code}. Mã hết hạn sau 5 phút. Không chia sẻ mã này.',
                'ja' => '{store_name}: 認証コードは {code} です。5分で期限切れになります。共有しないでください。',
                'de' => '{store_name}: Ihr Bestätigungscode lautet {code}. Er ist 5 Minuten gültig. Teilen Sie ihn nicht.',
                'zh' => '{store_name}：您的验证码是 {code}，5分钟内有效。请勿泄露。',
            ],
            'test' => [
                'en' => '{store_name}: This is a test SMS from your store. SMS notifications are working.',
                'vi' => '{store_name}: Đây là tin nhắn thử từ cửa hàng của bạn. Thông báo SMS đang hoạt động.',
                'ja' => '{store_name}: これはテストSMSです。SMS通知は正常に動作しています。',
                'de' => '{store_name}: Dies ist eine Test-SMS Ihres Shops. SMS-Benachrichtigungen funktionieren.',
                'zh' => '{store_name}：这是一条测试短信，短信通知功能正常。',
            ],
        ];
    }

    /**
     * Merge merchant overrides over defaults. Invalid shapes are
     * rejected by validateOverrides() before this is called on save;
     * on read, anything unexpected is ignored defensively.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, array<string, string>>
     */
    public static function merged(array $overrides): array
    {
        $templates = self::defaults();
        foreach ($templates as $event => $byLocale) {
            $override = $overrides[$event] ?? null;
            if (!is_array($override)) {
                continue;
            }
            foreach ($byLocale as $locale => $default) {
                $value = $override[$locale] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $templates[$event][$locale] = trim($value);
                }
            }
        }
        return $templates;
    }

    /**
     * @param array<string, array<string, string>> $templates merged templates
     * @param array<string, string> $vars
     */
    public static function render(array $templates, string $event, string $locale, array $vars): string
    {
        $byLocale = $templates[$event] ?? self::defaults()[$event] ?? [];
        $template = $byLocale[$locale] ?? $byLocale['en'] ?? '';
        $replacements = [];
        foreach (self::PLACEHOLDERS as $placeholder) {
            $replacements['{' . $placeholder . '}'] = $vars[$placeholder] ?? '';
        }
        $rendered = strtr($template, $replacements);
        // Missing values (e.g. no tracking yet) must not leave double
        // spaces or a dangling separator before punctuation.
        $rendered = (string) preg_replace('/[ \t]{2,}/', ' ', $rendered);
        $rendered = (string) preg_replace('/\s+([.,:;!?])/', '$1', $rendered);
        return trim($rendered);
    }

    /**
     * Validate merchant-supplied overrides. Returns the cleaned
     * override map (only non-default, non-empty entries are kept, so
     * clearing a field restores the default template).
     *
     * @param array<string, mixed> $overrides
     * @return array<string, array<string, string>>
     */
    public static function validateOverrides(array $overrides): array
    {
        $defaults = self::defaults();
        $clean = [];
        foreach ($overrides as $event => $byLocale) {
            if (!isset($defaults[$event])) {
                throw new \InvalidArgumentException('templates contain an unknown event: ' . $event);
            }
            if (!is_array($byLocale)) {
                throw new \InvalidArgumentException('templates.' . $event . ' must be an object keyed by locale');
            }
            foreach ($byLocale as $locale => $value) {
                if (!is_string($locale) || !in_array($locale, self::LOCALES, true)) {
                    throw new \InvalidArgumentException('templates.' . $event . ' contains an unknown locale: ' . (string) $locale);
                }
                if (!is_string($value)) {
                    throw new \InvalidArgumentException('templates.' . $event . '.' . $locale . ' must be a string');
                }
                $value = trim($value);
                if ($value === '' || $value === $defaults[$event][$locale]) {
                    continue;
                }
                if (mb_strlen($value) > self::MAX_LENGTH) {
                    throw new \InvalidArgumentException(
                        'templates.' . $event . '.' . $locale . ' must be at most ' . self::MAX_LENGTH . ' characters'
                    );
                }
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                    throw new \InvalidArgumentException('templates.' . $event . '.' . $locale . ' contains control characters');
                }
                if (preg_match_all('/\{([a-z_]+)\}/', $value, $matches) > 0) {
                    foreach ($matches[1] as $placeholder) {
                        if (!in_array($placeholder, self::PLACEHOLDERS, true)) {
                            throw new \InvalidArgumentException(
                                'templates.' . $event . '.' . $locale . ' uses unknown placeholder {' . $placeholder . '}'
                            );
                        }
                        if ($placeholder === 'code' && $event !== 'otp') {
                            throw new \InvalidArgumentException(
                                'templates.' . $event . '.' . $locale . ' may not use {code}; it is OTP-only'
                            );
                        }
                    }
                }
                if ($event === 'otp' && !str_contains($value, '{code}')) {
                    throw new \InvalidArgumentException('templates.otp.' . $locale . ' must contain {code}');
                }
                $clean[$event][$locale] = $value;
            }
        }
        return $clean;
    }
}
