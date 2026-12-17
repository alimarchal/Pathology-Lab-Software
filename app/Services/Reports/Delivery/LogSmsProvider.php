<?php

namespace App\Services\Reports\Delivery;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Stub used until a real gateway is configured: records that a message WOULD have gone out. Never logs the number or the text. */
class LogSmsProvider implements SmsProvider
{
    public function send(string $to, string $message): ?string
    {
        Log::info('sms.stub', ['to' => Recipient::mask('sms', $to), 'chars' => mb_strlen($message)]);

        return 'stub-'.Str::uuid7();
    }
}
