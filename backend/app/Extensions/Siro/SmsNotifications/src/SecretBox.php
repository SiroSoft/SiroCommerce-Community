<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SmsNotifications;

use Siro\Core\Env;

/**
 * At-rest encryption for SMS provider credentials stored in extension
 * settings (same pattern as the email-marketing-sync plugin).
 *
 * Values are sealed with sodium secretbox under a key derived from
 * APP_KEY (JWT_SECRET as fallback). The stored value is
 * `enc:v1:<base64(nonce || ciphertext)>`; plaintext credentials never
 * reach the database, logs, or API responses (admin reads are masked).
 * Rotating APP_KEY makes old values undecryptable: reads then report
 * the credential as configured-but-unreadable and the admin must
 * re-enter it.
 */
final class SecretBox
{
    private const PREFIX = 'enc:v1:';

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $key = self::key();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $key);
        sodium_memzero($key);
        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    /** Returns '' for empty or undecryptable values. */
    public static function decrypt(string $stored): string
    {
        if ($stored === '' || !str_starts_with($stored, self::PREFIX)) {
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        try {
            $key = self::key();
        } catch (\RuntimeException) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        sodium_memzero($key);
        return is_string($plain) ? $plain : '';
    }

    /** Masked admin presentation: never reveals more than the last 4 chars. */
    public static function mask(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        $plain = self::decrypt($stored);
        if ($plain === '') {
            return '••••';
        }
        return '••••' . substr($plain, -4);
    }

    public static function isMaskedPlaceholder(string $value): bool
    {
        return str_starts_with(trim($value), '••••');
    }

    /** Keyed hash for OTP codes: a leaked hash cannot be brute-forced offline. */
    public static function hmac(string $data): string
    {
        $key = self::key();
        $hash = hash_hmac('sha256', $data, $key);
        sodium_memzero($key);
        return $hash;
    }

    private static function key(): string
    {
        $material = trim((string) Env::get('APP_KEY', ''));
        if ($material === '') {
            $material = trim((string) Env::get('JWT_SECRET', ''));
        }
        if ($material === '') {
            throw new \RuntimeException('APP_KEY must be configured before provider credentials can be stored');
        }
        return hash('sha256', 'siro-sms-notifications:' . $material, true);
    }
}
