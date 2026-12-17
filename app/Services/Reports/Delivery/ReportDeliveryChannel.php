<?php

namespace App\Services\Reports\Delivery;

/**
 * One way of getting a released report to a person. Implementations must be side-effect free until send() is called and must never
 * log the recipient, the link or the PDF. Throw RetryableDeliveryException for transient failures (network, 429, 5xx); return a failed
 * result for permanent ones (bad number, rejected template).
 */
interface ReportDeliveryChannel
{
    /** Matches report_deliveries.channel: print | email | sms | whatsapp | portal */
    public function channel(): string;

    public function send(DeliveryPayload $payload): DeliveryResult;
}
