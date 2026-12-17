<?php

namespace App\Services\Messaging\WhatsApp;

use App\Support\Security\BlindIndex;

/**
 * E.164 normalisation (default country Pakistan, 92). All of these are the same subscriber:
 * 0300-1234567, 0300 1234567, 300 1234567, +92 300 1234567, 0092 300 1234567, 92 300 1234567, 92-0300-1234567.
 * digits() gives the form the Cloud API and wa.me want (no "+"); e164() adds the "+".
 */
final class PhoneNumber
{
    public static function digits(string $value, ?string $defaultCountryCode = null): string
    {
        $cc = preg_replace('/\D+/', '', $defaultCountryCode ?? (string) config('whatsapp.default_country_code', '92')) ?: '92';
        $raw = trim($value);
        $explicitInternational = str_starts_with($raw, '+') || str_starts_with(preg_replace('/[\s\-().]+/', '', $raw) ?? '', '00');
        $d = preg_replace('/\D+/', '', $raw) ?? '';

        if ($d === '') {
            throw new InvalidPhoneNumber('Enter a mobile number.');
        }

        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        } elseif (! $explicitInternational) {
            if (str_starts_with($d, '0')) {
                $d = $cc.ltrim(substr($d, 1), '0');
            } elseif (! str_starts_with($d, $cc) || self::looksNational($d, $cc)) {
                // "300 1234567" (no leading 0, no country code): national number
                $d = $cc.$d;
            }
        }

        // "92 0300 1234567": a trunk zero typed after the country code
        if (str_starts_with($d, $cc.'0')) {
            $d = $cc.ltrim(substr($d, strlen($cc)), '0');
        }

        if (! preg_match('/^[1-9]\d{7,14}$/', $d)) {
            throw new InvalidPhoneNumber('That is not a valid mobile number.');
        }

        // Pakistan: mobiles are 92 3xx xxxxxxx (12 digits), landlines 92 + area code + number (11-12 digits)
        if (str_starts_with($d, '92')) {
            $national = substr($d, 2);

            if (strlen($national) < 9 || strlen($national) > 10 || ($national[0] === '3' && strlen($national) !== 10)) {
                throw new InvalidPhoneNumber('That is not a valid Pakistani mobile number.');
            }
        }

        return $d;
    }

    public static function e164(string $value, ?string $defaultCountryCode = null): string
    {
        return '+'.self::digits($value, $defaultCountryCode);
    }

    public static function valid(string $value): bool
    {
        try {
            self::digits($value);

            return true;
        } catch (InvalidPhoneNumber) {
            return false;
        }
    }

    /** A number that starts with the country code digits but is only 10 digits long is national ("92xxxxxxx..." of a short length). */
    private static function looksNational(string $d, string $cc): bool
    {
        return $cc === '92' ? strlen($d) <= 10 : false;
    }

    /** Keyed digest used for opt-outs, history and the 24 h window; differs per company so tenants cannot correlate numbers. */
    public static function hash(string $companyId, string $digits): string
    {
        return hash_hmac('sha256', $companyId.'|whatsapp|'.$digits, BlindIndex::key());
    }

    public static function mask(string $digits): string
    {
        return strlen($digits) > 5 ? substr($digits, 0, 3).str_repeat('*', max(3, strlen($digits) - 5)).substr($digits, -2) : '***';
    }
}
