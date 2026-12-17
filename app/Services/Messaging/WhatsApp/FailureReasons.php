<?php

namespace App\Services\Messaging\WhatsApp;

/** Plain-English reasons for the Meta error codes staff actually meet. Unknown codes fall back to Meta's own short title. */
final class FailureReasons
{
    private const TEXT = [
        '131026' => 'The number is not on WhatsApp or the message could not be delivered.',
        '131047' => 'More than 24 hours since the patient last wrote: only an approved template can be sent.',
        '131049' => 'WhatsApp chose not to deliver this message (the patient received too many business messages).',
        '131050' => 'The patient stopped receiving messages from businesses.',
        '131051' => 'Unsupported message type.',
        '131053' => 'The document or image could not be uploaded.',
        '131030' => 'The number is not allowed yet (test number list) - add it in Meta, or go live.',
        '132000' => 'The number of template variables does not match the approved template.',
        '132001' => 'The template does not exist in this language: check its name and language code.',
        '132005' => 'The translated template text is too long.',
        '132007' => 'The template text breaks a WhatsApp content policy.',
        '132012' => 'A template variable has the wrong format.',
        '132015' => 'The template is paused because of low quality.',
        '132016' => 'The template is disabled.',
        '190' => 'The access token is invalid or expired.',
        '131056' => 'Too many messages to this number at once: it will be retried.',
        '130429' => 'WhatsApp rate limit reached: it will be retried.',
    ];

    public static function describe(?string $code, ?string $fallback = null): string
    {
        $text = self::TEXT[(string) $code] ?? null;
        $fallback = trim((string) $fallback);

        return $text ?? ($fallback !== '' ? mb_substr($fallback, 0, 200) : 'WhatsApp could not deliver this message.');
    }
}
