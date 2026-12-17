<?php

namespace App\Services\Reports\Delivery;

use App\Services\Messaging\WhatsApp\ReportDeliveryBridge;
use App\Services\Messaging\WhatsApp\WhatsAppConfig;

/**
 * WhatsApp Business Cloud API (Meta), official request shape:
 *   POST {base}/{version}/{phone-number-id}/messages   Authorization: Bearer {token}
 *   {"messaging_product":"whatsapp","to":"923001234567","type":"template",
 *    "template":{"name":"report_ready","language":{"code":"en"},"components":[{"type":"body","parameters":[{"type":"text","text":"..."}]}]}}
 * Reply: {"messages":[{"id":"wamid.XXX"}]} or {"error":{"message","type","code","error_data"...}}.
 *
 * Business-initiated messages must use an APPROVED template. Create it in Meta Business Manager with a body of exactly three variables, e.g.
 *   "{{1}}: your report {{2}} is ready. Open it here: {{3}}"   (category: Utility)
 * and put its name in Settings > Integrations (default report_ready). Credentials come from .env only (WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID).
 */
class WhatsAppCloudChannel implements ReportDeliveryChannel
{
    public function channel(): string
    {
        return 'whatsapp';
    }

    public function configured(): bool
    {
        return app(WhatsAppConfig::class)->cloudActive();
    }

    /** Sending, template mapping, opt-out, daily cap, audit and delivery receipts live in App\Services\Messaging\WhatsApp (addendum 25). */
    public function send(DeliveryPayload $payload): DeliveryResult
    {
        if (! $this->configured()) {
            return DeliveryResult::failed('WhatsApp Cloud API is not configured (WHATSAPP_ACCESS_TOKEN / WHATSAPP_PHONE_NUMBER_ID).');
        }

        return app(ReportDeliveryBridge::class)->send($payload);
    }
}
