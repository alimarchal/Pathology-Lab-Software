<?php

namespace App\Services\Sms;

use App\Services\Messaging\WhatsApp\InvalidPhoneNumber;
use App\Services\Messaging\WhatsApp\PhoneNumber;

/**
 * Pakistani mobile numbers in every way people type them: 0300-1234567, 0300 1234567, 300 1234567, +92 300 1234567, 0092 300 1234567,
 * 92 300 1234567, 92-0300-1234567 all become 923001234567. Other countries are accepted when typed with + or 00. Reuses the WhatsApp normaliser
 * so both channels agree on what a valid number is.
 */
final class SmsNumber
{
    /** @return array{digits: string, e164: string, national: string} @throws SmsRejected */
    public static function parse(string $value): array
    {
        try {
            $digits = PhoneNumber::digits($value, (string) config('sms.default_country_code', '92'));
        } catch (InvalidPhoneNumber $e) {
            throw new SmsRejected($e->getMessage());
        }

        return ['digits' => $digits, 'e164' => '+'.$digits, 'national' => str_starts_with($digits, '92') ? '0'.substr($digits, 2) : '+'.$digits];
    }

    public static function valid(string $value): bool
    {
        try {
            self::parse($value);

            return true;
        } catch (SmsRejected) {
            return false;
        }
    }

    public static function format(string $value, string $format): string
    {
        $n = self::parse($value);

        return match ($format) {
            'e164' => $n['e164'],
            'national' => $n['national'],
            default => $n['digits'],
        };
    }

    public static function mask(string $digits): string
    {
        return PhoneNumber::mask($digits);
    }
}
