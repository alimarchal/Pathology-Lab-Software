<?php

namespace App\Services\Audit;

/**
 * What the audit viewer is allowed to show. Models already keep PHI/PII and secrets out of the log (auditMask / auditExclude); this is the second
 * lock on the way out, so an older row or a forgotten column can never leak: anything whose NAME looks sensitive, and anything whose VALUE looks like
 * an encrypted payload or a hash/blob, is replaced by a marker. Nothing here reads or reveals the original value.
 */
final class AuditMasker
{
    public const MASK = '••••••';

    public const ENCRYPTED = '[encrypted]';

    /** Column-name fragments (lower case) that are never displayed. */
    private const SENSITIVE = [
        'password', 'passwd', 'secret', 'token', 'api_key', 'apikey', 'private_key', 'credential', 'authorization', 'bearer', 'otp', 'pin_hash', 'pin',
        'remember', 'two_factor', 'recovery', 'signature_image', 'cnic', 'nic_no', 'phone', 'mobile', 'whatsapp', 'email', 'address', 'dob', 'date_of_birth',
        'guardian', 'bidx', '_enc', 'encrypted', 'cipher', 'hash', 'iban', 'account_no', 'card', 'cvv', 'raw_output', 'payload',
    ];

    /** @param  array<string, mixed>|null  $values @return array<string, mixed>|null */
    public static function mask(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $out = [];

        foreach ($values as $key => $value) {
            $out[$key] = self::value((string) $key, $value);
        }

        return $out;
    }

    public static function sensitiveKey(string $key): bool
    {
        $k = strtolower($key);

        // "pin" must not hide "pinned", "spinal" ... only exact words / suffixes
        foreach (self::SENSITIVE as $needle) {
            if ($needle === 'pin' ? (bool) preg_match('/(^|_)pin($|_)/', $k) : str_contains($k, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** A Laravel encrypted payload, a long base64/hex blob or a bcrypt/argon hash. */
    public static function looksEncrypted(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) < 24) {
            return false;
        }

        if (str_starts_with($value, 'eyJpdiI6') || str_starts_with($value, '$2y$') || str_starts_with($value, '$argon') || str_starts_with($value, 'eyJ')) {
            return true;
        }

        $decoded = base64_decode($value, true);

        if ($decoded !== false && str_contains($decoded, '"iv"') && str_contains($decoded, '"mac"')) {
            return true;
        }

        return strlen($value) >= 60 && preg_match('/^[A-Za-z0-9+\/=_-]+$/', $value) === 1 && ! preg_match('/^[a-z\s]+$/i', $value);
    }

    private static function value(string $key, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (self::sensitiveKey($key)) {
            return self::MASK;
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = self::value((string) $k, $v);
            }

            return $out;
        }

        if (self::looksEncrypted($value)) {
            return self::ENCRYPTED;
        }

        if (is_string($value) && mb_strlen($value) > 400) {
            return mb_substr($value, 0, 400).'…';
        }

        return $value;
    }

    /**
     * Field-by-field difference of two RAW value sets (compared before masking so a changed password still shows as changed); every value in
     * the result is masked.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @return list<array{field: string, old: mixed, new: mixed, kind: string, masked: bool}>
     */
    public static function diff(?array $old, ?array $new): array
    {
        $fields = array_values(array_unique([...array_keys($old ?? []), ...array_keys($new ?? [])]));
        $out = [];

        foreach ($fields as $f) {
            $has = fn (?array $a) => $a !== null && array_key_exists($f, $a);
            $o = $old[$f] ?? null;
            $n = $new[$f] ?? null;

            if ($has($old) && $has($new) && $o === $n) {
                continue;
            }

            $mo = self::value((string) $f, $o);
            $mn = self::value((string) $f, $n);
            $out[] = [
                'field' => (string) $f, 'old' => $mo, 'new' => $mn,
                'kind' => ! $has($old) ? 'added' : (! $has($new) ? 'removed' : 'changed'),
                'masked' => $mo === self::MASK || $mn === self::MASK || $mo === self::ENCRYPTED || $mn === self::ENCRYPTED,
            ];
        }

        return $out;
    }
}
