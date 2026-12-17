<?php

namespace App\Services\Messaging\WhatsApp;

use App\Jobs\Messaging\SendWhatsAppMessageJob;
use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppSetting;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * The one door other modules use to talk to patients on WhatsApp (appointments, billing, portal, reports).
 *
 *   $svc = app(WhatsAppService::class);
 *   $msg = $svc->sendTemplate('appointment_reminder', $patient->phone, ['lab' => $lab, 'when' => '12 Jan 10:30', 'where' => 'Main Branch'],
 *              new SendContext(relatedType: 'appointment', relatedId: $a->id, locale: 'ur', idempotencyKey: "appt:{$a->id}:reminder"));
 *   if ($msg === null) { $url = $svc->fallbackLink('appointment_reminder', $phone, $params, 'ur'); } // integration off: staff clicks wa.me
 *
 * Every send* method queues the message (retry/backoff/rate limit run in SendWhatsAppMessageJob) and returns the stored row:
 *   status queued  -> will be sent; blocked (error_code opted_out | daily_cap) -> will never be sent; null -> Cloud API is not connected.
 * Must run inside a tenant (a user, or CurrentTenant::runAs) - the company comes from there, never from the caller.
 */
class WhatsAppService
{
    public function __construct(
        private readonly WhatsAppConfig $cfg,
        private readonly OptOuts $optOuts,
        private readonly WhatsAppAudit $audit,
        private readonly CurrentTenant $tenant,
        private readonly MessageSender $sender,
    ) {}

    /** True when sends go through the Cloud API for the current company (keys present, not switched off in .env or in Settings). */
    public function active(): bool
    {
        return $this->cfg->cloudActive() && WhatsAppSetting::current()->enabled;
    }

    /**
     * Business-initiated message from an approved template.
     *
     * @param  array<string, scalar>  $params  variables by name, see TemplateCatalog::PURPOSES[purpose]['vars']
     */
    public function sendTemplate(string $purpose, string $to, array $params, ?SendContext $ctx = null, ?MediaSource $document = null): ?WhatsAppMessage
    {
        if (! TemplateCatalog::known($purpose)) {
            throw new InvalidArgumentException("Unknown WhatsApp message type [{$purpose}].");
        }

        TemplateCatalog::bodyParameters($purpose, $params); // fail early on a missing variable
        $ctx ??= new SendContext;

        if ((TemplateCatalog::PURPOSES[$purpose]['header'] ?? null) === 'document' && $document === null) {
            throw new InvalidArgumentException('This message needs a document.');
        }

        $setting = WhatsAppSetting::current();
        $locale = $ctx->locale === 'ur' ? 'ur' : ($ctx->locale === 'en' ? 'en' : $setting->default_language);
        $tpl = TemplateCatalog::resolve($purpose, $locale, $setting);
        $stored = $params + ($document ? ['_media' => $document->toArray()] : []);

        return $this->queue($purpose, 'template', $to, $ctx, ['template_name' => $tpl['name'], 'language' => $tpl['language'], 'params_encrypted' => $stored]);
    }

    /** Free-form reply. Only allowed within 24 hours of the patient's last message (Meta rule). */
    public function sendText(string $to, string $text, ?SendContext $ctx = null): ?WhatsAppMessage
    {
        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException('The message is empty.');
        }

        $digits = PhoneNumber::digits($to, $this->cfg->defaultCountryCode());

        if (! $this->sessionOpen($digits)) {
            throw new SessionWindowClosed('The patient has not written in the last '.config('whatsapp.session_window_hours', 24).' hours. Send an approved template instead.');
        }

        return $this->queue('session_reply', 'text', $to, $ctx ?? new SendContext, ['body_encrypted' => $text]);
    }

    /** A document (report PDF, receipt ...) or image as a free-form message (inside the 24 h window) with an optional caption. */
    public function sendMedia(string $to, MediaSource $media, ?string $caption = null, ?SendContext $ctx = null): ?WhatsAppMessage
    {
        $digits = PhoneNumber::digits($to, $this->cfg->defaultCountryCode());

        if (! $this->sessionOpen($digits)) {
            throw new SessionWindowClosed('Documents and images can only be sent within 24 hours of the patient\'s last message. Use the "report document" template.');
        }

        return $this->queue($media->isImage() ? 'image' : 'document', $media->isImage() ? 'image' : 'document', $to, $ctx ?? new SendContext,
            ['params_encrypted' => ['_media' => $media->toArray(), 'caption' => (string) $caption], 'media_kind' => $media->kind, 'media_ref' => mb_substr($media->ref, 0, 190)]);
    }

    /** "Report ready": secure link as a text template, or the PDF itself (document template, link as fallback in the text). */
    public function sendReportReady(string $to, string $lab, string $reportNo, ?string $link = null, ?MediaSource $pdf = null, ?SendContext $ctx = null, string $patient = 'the patient', bool $amended = false): ?WhatsAppMessage
    {
        if ($pdf !== null) {
            return $this->sendTemplate($amended ? 'report_amended' : 'report_document', $to, ['lab' => $lab, 'patient' => $patient, 'report_no' => $reportNo, 'link' => (string) $link], $ctx, $pdf);
        }

        return $this->sendTemplate('report_ready', $to, ['lab' => $lab, 'report_no' => $reportNo.($amended ? ' (amended)' : ''), 'link' => (string) $link], $ctx);
    }

    /**
     * Click-to-chat wa.me link prefilled with the template text, for when the Cloud API is not connected (or a send was blocked).
     *
     * @param  array<string, scalar>  $params
     */
    public function fallbackLink(string $purpose, string $to, array $params, string $locale = 'en'): string
    {
        $text = TemplateCatalog::PURPOSES[$purpose][$locale === 'ur' ? 'ur' : 'en'] ?? throw new InvalidArgumentException("Unknown WhatsApp message type [{$purpose}].");

        foreach (array_values(TemplateCatalog::PURPOSES[$purpose]['vars']) as $i => $var) {
            $text = str_replace('{{'.($i + 1).'}}', (string) ($params[$var] ?? ''), $text);
        }

        return 'https://wa.me/'.PhoneNumber::digits($to, $this->cfg->defaultCountryCode()).'?text='.rawurlencode($text);
    }

    /** Has this number written to the lab in the last 24 h? (inbound log) */
    public function sessionOpen(string $digits): bool
    {
        $company = (string) $this->tenant->companyId();
        $hours = (int) config('whatsapp.session_window_hours', 24);

        return WhatsAppMessage::query()->where('direction', 'in')->where('recipient_hash', PhoneNumber::hash($company, $digits))
            ->where('created_at', '>=', now()->subHours($hours))->exists();
    }

    /** Queue a failed / waiting message again (staff pressed Retry). */
    public function retry(WhatsAppMessage $m): WhatsAppMessage
    {
        if ($m->direction !== 'out' || ! in_array($m->status, ['failed'], true) || $m->error_code === 'opted_out') {
            throw new InvalidArgumentException('Only a failed message can be retried (not one the patient opted out of).');
        }

        $m->forceFill(['status' => 'queued', 'error' => null, 'error_code' => null, 'failed_at' => null, 'next_retry_at' => null])->save();
        $this->audit->message($m, 'whatsapp_retry');
        $this->dispatch($m);

        return $m->refresh();
    }

    /** @param  array<string, mixed>  $attrs */
    private function queue(string $purpose, string $kind, string $to, SendContext $ctx, array $attrs): ?WhatsAppMessage
    {
        if (! $this->active()) {
            return null;
        }

        $companyId = (string) $this->tenant->companyId();
        $digits = PhoneNumber::digits($to, $this->cfg->defaultCountryCode());

        if ($ctx->idempotencyKey !== null && ($existing = WhatsAppMessage::query()->where('idempotency_key', $ctx->idempotencyKey)->first()) !== null) {
            return $existing;
        }

        try {
            $m = DB::transaction(function () use ($purpose, $kind, $digits, $ctx, $attrs, $companyId) {
                $m = new WhatsAppMessage($attrs + [
                    'branch_id' => $ctx->branchId, 'direction' => 'out', 'purpose' => $purpose, 'kind' => $kind,
                    'recipient_hash' => PhoneNumber::hash($companyId, $digits), 'recipient_masked' => PhoneNumber::mask($digits), 'recipient_encrypted' => $digits,
                    'status' => 'queued', 'related_type' => $ctx->relatedType, 'related_id' => $ctx->relatedId, 'notification_log_id' => $ctx->notificationLogId,
                    'idempotency_key' => $ctx->idempotencyKey, 'created_by' => $ctx->createdBy ?? $this->tenant->user()?->getKey(),
                ]);
                $m->save();
                $this->audit->message($m, 'whatsapp_queued');

                return $m;
            });
        } catch (UniqueConstraintViolationException) {
            return WhatsAppMessage::query()->where('idempotency_key', $ctx->idempotencyKey)->firstOrFail(); // lost a race with an identical request
        }

        $this->dispatch($m);

        return $m->refresh();
    }

    private function dispatch(WhatsAppMessage $m): void
    {
        try {
            SendWhatsAppMessageJob::dispatch((string) $m->getKey())->forTenant((string) $m->company_id, $m->branch_id)->afterCommit();
        } catch (Throwable $e) {
            // sync queue driver: the job already recorded its outcome on the row; never turn that into an error for the caller
            report($e);
        }
    }
}
