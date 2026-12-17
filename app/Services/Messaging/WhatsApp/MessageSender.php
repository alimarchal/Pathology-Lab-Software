<?php

namespace App\Services\Messaging\WhatsApp;

use App\Models\Messaging\WhatsAppMessage;
use App\Models\Messaging\WhatsAppSetting;
use App\Models\Platform\NotificationLog;

/**
 * Performs ONE send attempt for a stored message: opt-out and daily-cap guards, request building, provider call, result bookkeeping,
 * audit. Used by the queued job and (inline, already inside a queued job) by the report-delivery channel. Idempotent: a message that already
 * left (sent / delivered / read) or was refused (failed / blocked) is never sent again.
 */
class MessageSender
{
    public function __construct(
        private readonly WhatsAppConfig $cfg,
        private readonly GraphClient $graph,
        private readonly OptOuts $optOuts,
        private readonly WhatsAppAudit $audit,
    ) {}

    /** @throws WhatsAppRetryable when the provider/network is temporarily unavailable (the message stays queued) */
    public function deliver(WhatsAppMessage $m): WhatsAppMessage
    {
        if ($m->status !== 'queued') {
            return $m;
        }

        $digits = (string) $m->recipient_encrypted;

        if ($this->optOuts->isOptedOut((string) $m->company_id, $digits)) {
            return $this->block($m, 'opted_out', 'The patient asked to stop WhatsApp messages (STOP).');
        }

        if ($this->capReached($m)) {
            return $this->block($m, 'daily_cap', 'The daily WhatsApp limit of this company has been reached.');
        }

        if (! $this->cfg->cloudActive()) {
            return $this->fail($m, 'not_configured', 'WhatsApp Cloud API is not configured (WHATSAPP_ACCESS_TOKEN / WHATSAPP_PHONE_NUMBER_ID).');
        }

        $m->forceFill(['attempts' => $m->attempts + 1])->save();

        try {
            $ref = $this->graph->send($this->body($m, $digits));
        } catch (WhatsAppRetryable $e) {
            $m->forceFill(['error' => mb_substr($e->getMessage(), 0, 300), 'next_retry_at' => now()->addSeconds($this->backoff($m->attempts))])->save();
            $this->touchLog($m, 'queued', null, $e->getMessage());

            throw $e;
        } catch (WhatsAppRejected $e) {
            return $this->fail($m, $e->providerCode ?? 'rejected', $e->getMessage());
        }

        $m->forceFill(['status' => 'sent', 'provider_ref' => $ref, 'provider_status' => 'sent', 'sent_at' => now(), 'error' => null, 'error_code' => null, 'next_retry_at' => null])->save();
        $this->touchLog($m, 'sent', $ref, null);
        $this->audit->message($m, 'whatsapp_sent');

        return $m;
    }

    /** Terminal failure (attempts used up, link revoked ...). */
    public function giveUp(WhatsAppMessage $m, string $reason): WhatsAppMessage
    {
        return $m->status === 'queued' ? $this->fail($m, 'gave_up', $reason) : $m;
    }

    /** @return array<string, mixed> */
    private function body(WhatsAppMessage $m, string $digits): array
    {
        $p = (array) ($m->params_encrypted ?? []);

        if ($m->kind === 'text') {
            return ['to' => $digits, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr((string) $m->body_encrypted, 0, 4096)]];
        }

        if ($m->kind === 'template') {
            $components = [];
            $header = TemplateCatalog::PURPOSES[$m->purpose]['header'] ?? null;

            if ($header === 'document') {
                $components[] = ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => $this->media($m, MediaSource::fromArray((array) ($p['_media'] ?? [])))]]];
            }

            $components[] = ['type' => 'body', 'parameters' => TemplateCatalog::bodyParameters($m->purpose, array_diff_key($p, ['_media' => 1]))];

            return ['to' => $digits, 'type' => 'template', 'template' => ['name' => $m->template_name, 'language' => ['code' => $m->language], 'components' => $components]];
        }

        $source = MediaSource::fromArray((array) ($p['_media'] ?? []));
        $type = $m->kind === 'image' ? 'image' : 'document';
        $media = $this->media($m, $source);

        if ($m->kind === 'document') {
            $media['filename'] = $source->filename;
        }
        if (($caption = trim((string) ($p['caption'] ?? ''))) !== '') {
            $media['caption'] = mb_substr($caption, 0, 1024);
        }

        return ['to' => $digits, 'type' => $type, $type => $media];
    }

    /** @return array{id?: string, link?: string, filename?: string} */
    private function media(WhatsAppMessage $m, MediaSource $source): array
    {
        $bytes = $source->bytes();

        if ($bytes === null) {
            return ['link' => $source->ref];
        }

        return ['id' => $this->graph->uploadMedia($bytes, $source->mime, $source->filename)] + ($m->kind === 'template' ? ['filename' => $source->filename] : []);
    }

    private function capReached(WhatsAppMessage $m): bool
    {
        $setting = WhatsAppSetting::query()->where('company_id', $m->company_id)->first();
        $cap = $setting?->daily_cap ?? $this->cfg->dailyCap();

        if ($cap <= 0) {
            return false;
        }

        $sentToday = WhatsAppMessage::query()->where('direction', 'out')->whereIn('status', ['queued', 'sent', 'delivered', 'read'])
            ->where('created_at', '>=', now()->startOfDay())->where('id', '!=', $m->getKey())->count();

        return $sentToday >= $cap;
    }

    private function block(WhatsAppMessage $m, string $code, string $reason): WhatsAppMessage
    {
        $m->forceFill(['status' => 'blocked', 'error_code' => $code, 'error' => $reason, 'failed_at' => now(), 'next_retry_at' => null])->save();
        $this->touchLog($m, 'failed', null, $reason);
        $this->audit->message($m, 'whatsapp_blocked', ['reason' => $code]);

        return $m;
    }

    private function fail(WhatsAppMessage $m, string $code, string $reason): WhatsAppMessage
    {
        $reason = $this->cfg->scrub($reason);
        $m->forceFill(['status' => 'failed', 'error_code' => $code, 'error' => mb_substr($reason, 0, 500), 'failed_at' => now(), 'next_retry_at' => null])->save();
        $this->touchLog($m, 'failed', null, $reason);
        $this->audit->message($m, 'whatsapp_failed', ['reason' => $code]);

        return $m;
    }

    private function touchLog(WhatsAppMessage $m, string $status, ?string $ref, ?string $error): void
    {
        if ($m->notification_log_id === null) {
            return;
        }

        $attrs = ['status' => $status, 'error' => $error === null ? null : mb_substr($error, 0, 500)];

        if ($ref !== null) {
            $attrs += ['provider_ref' => $ref, 'sent_at' => now()];
        }

        NotificationLog::query()->whereKey($m->notification_log_id)->update($attrs + ['updated_at' => now()]);
    }

    private function backoff(int $attempt): int
    {
        $b = array_values((array) config('whatsapp.backoff', [30, 120, 600, 3600]));

        return (int) ($b[min(max($attempt, 1) - 1, count($b) - 1)] ?? 60);
    }
}
