<?php

namespace App\Services\Reports\Delivery;

class SmsChannel implements ReportDeliveryChannel
{
    public function channel(): string
    {
        return 'sms';
    }

    public function send(DeliveryPayload $payload): DeliveryResult
    {
        $class = (string) config('reports.sms.provider_class', LogSmsProvider::class);
        $provider = app($class);

        if (! $provider instanceof SmsProvider) {
            return DeliveryResult::failed('SMS provider is not configured correctly.');
        }

        return DeliveryResult::sent($provider->send($payload->recipient, $payload->message()));
    }
}
