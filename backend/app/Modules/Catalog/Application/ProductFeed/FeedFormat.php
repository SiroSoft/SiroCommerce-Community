<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\ProductFeed;

/** Shared rendering/validation primitives for product feeds. */
final class FeedFormat
{
    /** ISO 4217 minor-unit exponents for the currencies CommerceScope allows (plus common feed currencies). */
    private const EXPONENTS = [
        'VND' => 0, 'JPY' => 0, 'KRW' => 0, 'CLP' => 0,
        'USD' => 2, 'EUR' => 2, 'CNY' => 2, 'GBP' => 2, 'AUD' => 2,
        'CAD' => 2, 'SGD' => 2, 'HKD' => 2, 'INR' => 2, 'THB' => 2,
        'MYR' => 2, 'IDR' => 2, 'PHP' => 2,
        'BHD' => 3, 'KWD' => 3, 'OMR' => 3,
    ];

    public static function exponent(string $currency): int
    {
        return self::EXPONENTS[strtoupper($currency)] ?? 2;
    }

    /** "1299 USD" minor 1299 -> "12.99 USD"; zero-decimal currencies render whole. */
    public static function price(int $minor, string $currency): string
    {
        $currency = strtoupper($currency);
        $exponent = self::exponent($currency);
        if ($exponent === 0) {
            return $minor . ' ' . $currency;
        }
        $divisor = 10 ** $exponent;
        $whole = intdiv($minor, $divisor);
        $fraction = str_pad((string) ($minor % $divisor), $exponent, '0', STR_PAD_LEFT);
        return $whole . '.' . $fraction . ' ' . $currency;
    }

    public static function escape(string $value): string
    {
        // Strip XML-1.0-illegal control characters before escaping so a
        // stray byte in a product name can never break the whole feed.
        $clean = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value);
        return htmlspecialchars($clean ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function plainText(string $value, int $maxLength): string
    {
        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > $maxLength) {
            $text = rtrim(mb_substr($text, 0, $maxLength - 1)) . '…';
        }
        return $text;
    }

    /**
     * GTIN-8/12/13/14 with a valid GS1 check digit. Spaces/hyphens a
     * merchant pasted from packaging are tolerated by normalizeGtin().
     */
    public static function normalizeGtin(string $value): string
    {
        return (string) preg_replace('/[\s-]+/', '', trim($value));
    }

    public static function isValidGtin(string $value): bool
    {
        $gtin = self::normalizeGtin($value);
        if (!in_array(strlen($gtin), [8, 12, 13, 14], true) || !ctype_digit($gtin)) {
            return false;
        }
        $digits = array_map('intval', str_split($gtin));
        $check = array_pop($digits);
        $sum = 0;
        foreach (array_reverse($digits) as $index => $digit) {
            $sum += $digit * ($index % 2 === 0 ? 3 : 1);
        }
        return (10 - ($sum % 10)) % 10 === $check;
    }

    public static function absoluteUrl(string $baseUrl, string $pathOrUrl): string
    {
        $value = trim($pathOrUrl);
        if ($value === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }
        if (str_starts_with($value, '//')) {
            return 'https:' . $value;
        }
        $base = rtrim(trim($baseUrl), '/');
        if ($base === '') {
            return $value;
        }
        return $base . '/' . ltrim($value, '/');
    }

    public static function isHttpsUrl(string $value): bool
    {
        return preg_match('#^https://[^/\s]+#i', trim($value)) === 1;
    }
}
