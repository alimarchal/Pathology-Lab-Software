<?php

namespace App\Services\Reports\Delivery;

/** "Printed at the counter": nothing is sent, the delivery row is the audit trail. */
class PrintChannel implements ReportDeliveryChannel
{
    public function channel(): string
    {
        return 'print';
    }

    public function send(DeliveryPayload $payload): DeliveryResult
    {
        return DeliveryResult::sent(null, 'delivered');
    }
}
