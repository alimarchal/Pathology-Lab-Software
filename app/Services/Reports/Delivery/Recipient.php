<?php

namespace App\Services\Reports\Delivery;

use InvalidArgumentException;

/** Validation, normalisation and masking of phone numbers / e-mail addresses. */
final class Recipient
{
    public static function email(string $value): string
    {
        $v = strtolower(trim($value));

        if (! filter_var($v, FILTER_VALIDATE_EMAIL) || strlen($v) > 190) {
            throw new InvalidArgumentException('That is not a valid e-mail address.');
        }

        return $v;
    }

    /** International digits without "+" (the form wa.me and the Cloud API want): 0300-1234567 -> 923001234567. */
    public static function phone(string $value, ?string $defaultCountryCode = null): string
    {
        $cc = $defaultCountryCode ?? (string) config('reports.whatsapp.default_country_code', '92');
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = $cc.substr($digits, 1);
        }

        if (! preg_match('/^[1-9]\d{9,14}$/', $digits)) {
            throw new InvalidArgumentException('That is not a valid mobile number.');
        }

        return $digits;
    }

    public static function mask(string $channel, string $value): string
    {
        if ($channel === 'email' && str_contains($value, '@')) {
            [$u, $d] = explode('@', $value, 2);

            return substr($u, 0, 1).str_repeat('*', max(1, min(6, strlen($u) - 1))).'@'.$d;
        }

        return strlen($value) > 5 ? substr($value, 0, 3).str_repeat('*', max(3, strlen($value) - 5)).substr($value, -2) : '***';
    }
}
