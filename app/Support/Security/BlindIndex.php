<?php

namespace App\Support\Security;

use Illuminate\Support\Str;

/**
 * Keyed blind index for exact-match lookups on encrypted columns: HMAC-SHA256(key, company | field | normalised value).
 * The company id is part of the message, so equal phone numbers in two labs give different digests (no cross-tenant correlation),
 * and the key is a separate secret derived from APP_KEY (HKDF) so the index key never equals the encryption key.
 */
class BlindIndex
{
    public static function key(): string
    {
        $configured = config('lab.blind_index_key');

        if (is_string($configured) && $configured !== '') {
            return str_starts_with($configured, 'base64:') ? base64_decode(substr($configured, 7)) : $configured;
        }

        $appKey = (string) config('app.key');
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7)) : $appKey;

        return hash_hkdf('sha256', $raw, 32, 'lab-blind-index-v1');
    }

    /** Normalise before hashing so "0300-123 4567" and "03001234567" hit the same index entry. */
    public static function normalise(string $field, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        $normalised = match ($field) {
            'phone' => self::phone($value),
            'cnic' => preg_replace('/\D+/', '', $value),
            'email' => Str::lower($value),
            default => Str::lower($value),
        };

        return $normalised === '' ? null : $normalised;
    }

    /** Pakistani mobile numbers: 03xx, 3xx, +923xx and 00923xx are the same subscriber; keep the last 10 digits. */
    private static function phone(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }

    public static function hash(string $companyId, string $field, ?string $value): ?string
    {
        $normalised = self::normalise($field, $value);

        return $normalised === null ? null : hash_hmac('sha256', $companyId.'|'.$field.'|'.$normalised, self::key());
    }
}
