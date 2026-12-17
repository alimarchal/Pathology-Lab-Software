<?php

namespace App\Services\Analyzer;

/** HMAC-SHA256 over "<unix timestamp>\n<raw body>", hex encoded. Timestamp window guards against replay of captured requests. */
final class AnalyzerSignature
{
    public const WINDOW_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp."\n".$body, $secret);
    }

    public static function verify(string $secret, string $timestamp, string $body, string $signature, ?int $now = null): bool
    {
        if (! ctype_digit($timestamp) || ! preg_match('/^[0-9a-f]{64}$/i', $signature)) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > self::WINDOW_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($secret, (int) $timestamp, $body), strtolower($signature));
    }
}
