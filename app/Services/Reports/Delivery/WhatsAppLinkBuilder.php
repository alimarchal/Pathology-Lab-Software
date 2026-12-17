<?php

namespace App\Services\Reports\Delivery;

/** Click-to-send: opens WhatsApp (app or web) with the message prefilled; the staff member presses send. No API, no keys. */
class WhatsAppLinkBuilder
{
    public function url(string $phoneDigits, string $message): string
    {
        return 'https://wa.me/'.Recipient::phone($phoneDigits).'?text='.rawurlencode($message);
    }
}
