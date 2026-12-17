<?php

namespace App\Services\Reports\Delivery;

/** SMS gateway contract. Implement it for the lab's gateway and point config('reports.sms.provider_class') at the class. */
interface SmsProvider
{
    /**
     * @param  string  $to  digits only, international format (923001234567)
     * @return string|null provider message id
     *
     * @throws RetryableDeliveryException transient failure
     */
    public function send(string $to, string $message): ?string;
}
