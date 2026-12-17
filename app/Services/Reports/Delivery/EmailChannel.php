<?php

namespace App\Services\Reports\Delivery;

use App\Mail\ReportReadyMail;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Laravel mail. mode "attachment" attaches the PDF, "link" sends only the secure link (the PDF never leaves the server). */
class EmailChannel implements ReportDeliveryChannel
{
    public function channel(): string
    {
        return 'email';
    }

    public function send(DeliveryPayload $payload): DeliveryResult
    {
        try {
            Mail::to($payload->recipient)->send(new ReportReadyMail($payload));
        } catch (Throwable $e) {
            // SMTP outages are transient; the job retries with back-off. The message is kept short and free of addresses.
            throw new RetryableDeliveryException('mail transport error: '.class_basename($e), 0, $e);
        }

        return DeliveryResult::sent();
    }
}
