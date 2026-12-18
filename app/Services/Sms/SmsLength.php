<?php

namespace App\Services\Sms;

/**
 * How many SMS parts a text costs. GSM-7 text: 160 characters in one part, 153 per part when joined. Any character outside GSM-7 (Urdu, Arabic,
 * most emoji, curly quotes) turns the WHOLE message into UCS-2: 70 characters in one part, 67 per part when joined. An estimate: gateways differ slightly.
 */
final class SmsLength
{
    private const GSM = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Costs two septets. */
    private const GSM_EXT = "^{}\\[~]|€\f";

    /** @return array{encoding: 'GSM-7'|'UCS-2', unicode: bool, units: int, segments: int, per_segment: int, remaining: int} */
    public static function estimate(string $text): array
    {
        $units = 0;
        $unicode = false;

        foreach (mb_str_split($text) as $ch) {
            if (str_contains(self::GSM, $ch)) {
                $units++;
            } elseif (str_contains(self::GSM_EXT, $ch)) {
                $units += 2;
            } else {
                $unicode = true;

                break;
            }
        }

        if ($unicode) {
            // UTF-16 code units: characters above U+FFFF (emoji) take two
            $units = 0;
            foreach (mb_str_split($text) as $ch) {
                $units += mb_ord($ch) > 0xFFFF ? 2 : 1;
            }
        }

        [$single, $multi] = $unicode ? [70, 67] : [160, 153];
        $segments = $units === 0 ? 0 : ($units <= $single ? 1 : (int) ceil($units / $multi));
        $capacity = $segments <= 1 ? $single : $segments * $multi;

        return ['encoding' => $unicode ? 'UCS-2' : 'GSM-7', 'unicode' => $unicode, 'units' => $units, 'segments' => $segments, 'per_segment' => $segments <= 1 ? $single : $multi, 'remaining' => max(0, $capacity - $units)];
    }
}
