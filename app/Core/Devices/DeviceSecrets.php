<?php

namespace App\Core\Devices;

/**
 * ADR-967 — generation and hashing of device secrets. Plain values exist only in the response that hands them over ;
 * the database keeps hashes.
 *
 * - Tokens and device codes : 40 random base62 characters behind a short typed prefix, SHA-256 hashed (as ADR-871).
 * - User codes (RFC 8628 §6.1) : 8 characters from 20 consonants without vowels nor look-alikes (about 34 bits),
 *   shown "XXXX-XXXX", normalised on input (case, dash, spaces), HMAC-SHA256 keyed by the application key so a
 *   leaked table cannot be reversed by enumerating the small code space.
 */
final class DeviceSecrets
{
    public const USER_CODE_ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    public const PREFIX_ACCESS = 'lzd_at_';
    public const PREFIX_REFRESH = 'lzd_rt_';
    public const PREFIX_DEVICE_CODE = 'lzd_dc_';

    public static function token(string $prefix): string
    {
        return $prefix.self::randomBase62(40);
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Masked form kept for display : prefix + 4 first characters of the random part. */
    public static function displayPrefix(string $plain): string
    {
        $cut = strrpos($plain, '_');

        return substr($plain, 0, ($cut === false ? 0 : $cut + 1) + 4);
    }

    public static function userCode(): string
    {
        $alphabet = self::USER_CODE_ALPHABET;
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /** null when the input cannot be a user code (wrong length or characters) : no hash lookup is attempted. */
    public static function normaliseUserCode(string $input): ?string
    {
        $code = strtoupper(preg_replace('/[\s\-]/', '', $input) ?? '');

        return strlen($code) === 8 && strspn($code, self::USER_CODE_ALPHABET) === 8 ? $code : null;
    }

    public static function hashUserCode(string $normalised): string
    {
        return hash_hmac('sha256', $normalised, (string) config('app.key'));
    }

    private static function randomBase62(int $length): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, 61)];
        }

        return $out;
    }
}
