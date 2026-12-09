<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\ChannelSync;

/**
 * Decimal-string <-> minor-unit conversion without floats, so remote
 * order totals are preserved verbatim (never recomputed, never rounded
 * through binary floating point).
 */
final class Money
{
    /** ISO 4217 exponents for the currencies Siro scopes support + common channel currencies. */
    private const EXPONENTS = [
        'VND' => 0, 'JPY' => 0, 'KRW' => 0, 'CLP' => 0,
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CNY' => 2, 'AUD' => 2,
        'CAD' => 2, 'SGD' => 2, 'THB' => 2, 'MYR' => 2, 'IDR' => 2,
        'PHP' => 2, 'INR' => 2, 'BHD' => 3, 'KWD' => 3, 'OMR' => 3,
    ];

    public static function exponent(string $currency): int
    {
        return self::EXPONENTS[strtoupper($currency)] ?? 2;
    }

    /** "1234.56" USD -> 123456; "150000" VND -> 150000; invalid -> 0. */
    public static function toMinor(string $amount, string $currency): int
    {
        $amount = trim(str_replace(',', '', $amount));
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $amount, $m) !== 1) {
            return 0;
        }
        $exponent = self::exponent($currency);
        $fraction = str_pad(substr($m[3] ?? '', 0, $exponent), $exponent, '0');
        // Round half-up when the remote sends more precision than the
        // currency exponent (e.g. tax-inclusive unit prices).
        $extra = substr($m[3] ?? '', $exponent);
        $minor = (int) $m[2] * (10 ** $exponent) + (int) ($fraction === '' ? '0' : $fraction);
        if ($extra !== '' && $extra[0] >= '5') {
            $minor++;
        }
        return $m[1] === '-' ? -$minor : $minor;
    }

    /** 123456 USD -> "1234.56"; 150000 VND -> "150000". */
    public static function toDecimal(int $minor, string $currency): string
    {
        $exponent = self::exponent($currency);
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);
        if ($exponent === 0) {
            return $sign . $abs;
        }
        $factor = 10 ** $exponent;
        return $sign . intdiv($abs, $factor) . '.' . str_pad((string) ($abs % $factor), $exponent, '0', STR_PAD_LEFT);
    }
}
