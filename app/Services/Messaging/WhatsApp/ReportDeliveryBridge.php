<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppSetting;
use App\Models\Result\Report;
use App\Services\Reports\Delivery\DeliveryPayload;
use App\Services\Reports\Delivery\DeliveryResult;
use App\Services\Reports\Delivery\RetryableDeliveryException;
use App\Support\Tenancy\CurrentTenant;

/**
 * Contract between the report delivery channel (already running inside SendReportDeliveryJob, which owns retry/back-off) and WhatsApp.
 * One whatsapp_messages row per delivery (idempotency key = the secure link + number), so retries of the job reuse it and the webhook can
 * attach delivered / read / failed to the same row, the notification log and the delivery.
 */
class ReportDeliveryBridge
{
    public function __construct(
        private readonly WhatsAppConfig $cfg,
        private readonly MessageSender $sender,
        private readonly WhatsAppAudit $audit,
        private readonly CurrentTenant $tenant,
    ) {}

    /** @throws RetryableDeliveryException */
    public function send(DeliveryPayload $payload): DeliveryResult
    {
        if (! WhatsAppSetting::current()->enabled) {
            return DeliveryResult::failed('WhatsApp sending is switched off in Settings > Integrations.');
        }

        $companyId = (string) $this->tenant->companyId();
        try {
            $digits = PhoneNumber::digits($payload->recipient, $this->cfg->defaultCountryCode());
        } catch (InvalidPhoneNumber $e) {
            return DeliveryResult::failed($e->getMessage());
        }

        $key = 'rd:'.substr(hash('sha256', $payload->link.'|'.$digits.'|'.$payload->mode), 0, 40);

        $m = WhatsAppMessage::query()->where('idempotency_key', $key)->first() ?? $this->create($payload, $digits, $companyId, $key);

        if ($m->status === 'failed') {
            $m->forceFill(['status' => 'queued', 'error' => null, 'error_code' => null, 'failed_at' => null])->save(); // staff pressed Retry
        }

        try {
            $m = $this->sender->deliver($m);
        } catch (WhatsAppRetryable $e) {
            throw new RetryableDeliveryException($e->getMessage(), 0, $e);
        }

        return in_array($m->status, ['sent', 'delivered', 'read'], true)
            ? DeliveryResult::sent($m->provider_ref)
            : DeliveryResult::failed((string) $m->error);
    }

    private function create(DeliveryPayload $payload, string $digits, string $companyId, string $key): WhatsAppMessage
    {
        $setting = WhatsAppSetting::current();
        $locale = $payload->locale === 'ur' ? 'ur' : 'en';
        $document = null;
        $purpose = 'report_ready';
        $params = ['lab' => $payload->labName, 'report_no' => $payload->reportNo, 'link' => $payload->link];

        $report = Report::query()->where('report_no', $payload->reportNo)->first();
        $amended = $report !== null && (int) $report->version > 1;

        if ($payload->mode === 'attachment' && $report !== null) {
            $purpose = $amended ? 'report_amended' : 'report_document';
            $document = MediaSource::reportPdf($report);
            $first = trim((string) strtok((string) $report->order()->first()?->patient()->first()?->name, ' '));
            $params = ['lab' => $payload->labName, 'patient' => $first !== '' ? $first : 'the patient', 'report_no' => $payload->reportNo, 'link' => $payload->link, '_media' => $document->toArray()];
        } elseif ($amended) {
            $params['report_no'] .= ' (amended)';
        }

        $tpl = TemplateCatalog::resolve($purpose, $locale, $setting);

        $m = new WhatsAppMessage([
            'direction' => 'out', 'purpose' => $purpose, 'kind' => 'template', 'template_name' => $tpl['name'], 'language' => $tpl['language'],
            'recipient_hash' => PhoneNumber::hash($companyId, $digits), 'recipient_masked' => PhoneNumber::mask($digits), 'recipient_encrypted' => $digits,
            'params_encrypted' => $params, 'status' => 'queued', 'idempotency_key' => $key, 'created_by' => $this->tenant->user()?->getKey(),
        ]);
        $m->save();
        $this->audit->message($m, 'whatsapp_queued', ['via' => 'report_delivery']);

        return $m;
    }
}
