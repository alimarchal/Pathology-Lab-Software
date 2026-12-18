<?php

namespace App\Services\Reports\Delivery;

use App\Services\Sms\SmsGatewayProvider;
use App\Services\Sms\SmsRejected;
use App\Services\Sms\SmsTemplates;
use App\Support\Tenancy\CurrentTenant;

class SmsChannel implements ReportDeliveryChannel
{
    public function channel(): string
    {
        return 'sms';
    }

    public function send(DeliveryPayload $payload): DeliveryResult
    {
        $class = (string) config('reports.sms.provider_class', SmsGatewayProvider::class);
        $provider = app($class);

        if (! $provider instanceof SmsProvider) {
            return DeliveryResult::failed('SMS provider is not configured correctly.');
        }

        // English or Urdu text from the lab's templates (Settings > SMS gateway); the gateway driver, sender id and opt-out list apply inside the provider
        $text = app(SmsTemplates::class)->forPayload($payload, app(CurrentTenant::class)->companyId());

        try {
            return DeliveryResult::sent($provider->send($payload->recipient, $text));
        } catch (SmsRejected $e) {
            return DeliveryResult::failed($e->getMessage()); // permanent: opted out, switched off, invalid number, refused by the gateway
        }
    }
}
