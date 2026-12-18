<?php

namespace App\Services\Appointments;

use App\Models\Appointment\Appointment;
use App\Models\Messaging\WhatsAppMessage;
use App\Models\Platform\NotificationLog;
use App\Notifications\AppointmentNotification;
use App\Services\Messaging\WhatsApp\SendContext;
use App\Services\Messaging\WhatsApp\WhatsAppService;
use App\Services\Reports\Delivery\Recipient;
use App\Services\Reports\Delivery\SmsProvider;
use App\Services\Reports\Delivery\WhatsAppLinkBuilder;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Confirmations and reminders through the existing delivery building blocks (SmsProvider, the WhatsApp service / wa.me link, mail).
 * Exactly-once: every automatic message first claims a unique (appointment, kind, channel) row. WhatsApp while the Cloud API is off (or for a cancellation, which has no template) becomes a
 * "link" row = one click for the receptionist (wa.me). Message logs keep the channel and a masked recipient, never the text.
 */
class AppointmentNotifier
{
    public function __construct(private AppointmentPrep $prep, private AppointmentLinks $links, private SlotService $slots, private CurrentTenant $tenant) {}

    /**
     * @param  'confirmation'|'reminder_24h'|'reminder_2h'|'rescheduled'|'cancelled'|'manual'  $kind
     * @return list<array{channel: string, status: string}>
     */
    public function send(Appointment $a, string $kind, ?string $sentBy = null): array
    {
        $settings = $this->slots->settings($a->branch_id);
        if ($kind !== 'manual' && ! ($kind === 'confirmation' || $kind === 'rescheduled' || $kind === 'cancelled' ? $settings->send_confirmation : $settings->send_reminders)) {
            return [];
        }

        $out = [];
        foreach ($settings->channels ?: ['sms'] as $channel) {
            if (! in_array($channel, ['whatsapp', 'sms', 'email'], true)) {
                continue;
            }
            $out[] = ['channel' => $channel, 'status' => $this->sendOne($a, $kind, $channel, $sentBy)];
        }

        return $out;
    }

    /** Message text + the wa.me click-to-send URL for the reception screen. @return array{text: string, whatsapp_url: ?string, prep: list<string>} */
    public function preview(Appointment $a, string $kind = 'manual'): array
    {
        $text = $this->text($a, $kind);
        $phone = $this->phone($a);

        return ['text' => $text, 'whatsapp_url' => $phone === null ? null : (new WhatsAppLinkBuilder)->url($phone, $text), 'prep' => $this->prep->lines($a->id, $a->type, $this->locale())];
    }

    public function whenText(Appointment $a): string
    {
        return $a->starts_at->setTimezone($this->slots->timezone())->format('D j M Y, H:i');
    }

    public function text(Appointment $a, string $kind): string
    {
        $locale = $this->locale();
        $lab = (string) DB::table('branches')->forCompany()->where('id', $a->branch_id)->value('name');
        $first = Str::before(trim((string) $a->patient?->name), ' ');
        $when = $this->whenText($a);
        $link = $this->links->manage($a);
        $prep = $this->prep->text($a->id, $a->type, $locale);
        $where = $a->type === 'home_collection' ? ($locale === 'ur' ? 'گھر پر نمونہ' : 'home collection') : $lab;

        if ($locale === 'ur') {
            return match ($kind) {
                'cancelled' => "{$lab}: {$first}، آپ کی اپائنٹمنٹ {$when} منسوخ کر دی گئی ہے۔",
                'rescheduled' => "{$lab}: {$first}، آپ کی اپائنٹمنٹ اب {$when} کو ہے۔ {$prep} تبدیلی: {$link}",
                'reminder_24h', 'reminder_2h' => "{$lab}: {$first}، یاد دہانی: اپائنٹمنٹ {$when} ({$where})۔ {$prep} تبدیلی: {$link}",
                default => "{$lab}: {$first}، آپ کی اپائنٹمنٹ {$when} ({$where}) طے ہو گئی۔ {$prep} تبدیلی یا منسوخی: {$link}",
            };
        }

        return match ($kind) {
            'cancelled' => "{$lab}: Hello {$first}, your appointment on {$when} was cancelled.",
            'rescheduled' => "{$lab}: Hello {$first}, your appointment is now on {$when}. {$prep} Change: {$link}",
            'reminder_24h', 'reminder_2h' => "{$lab}: Reminder for {$first}: appointment {$when} ({$where}). {$prep} Change: {$link}",
            default => "{$lab}: Hello {$first}, your appointment is booked for {$when} ({$where}). {$prep} Change or cancel: {$link}",
        };
    }

    private function sendOne(Appointment $a, string $kind, string $channel, ?string $sentBy): string
    {
        $row = $this->claim($a, $kind, $channel, $sentBy);
        if ($row === null) {
            return 'already';
        }

        $recipient = $channel === 'email' ? $this->email($a) : $this->phone($a);
        if ($recipient === null) {
            return $this->finish($row, 'skipped', null, $channel === 'email' ? 'No e-mail address' : 'No valid mobile number');
        }

        try {
            $text = $this->text($a, $kind);
            $ref = null;
            $status = 'sent';

            if ($channel === 'whatsapp') {
                if ($a->patient?->do_not_whatsapp) {
                    return $this->finish($row, 'skipped', null, 'Patient asked not to be contacted on WhatsApp');
                }
                $queued = $this->queueWhatsApp($recipient, $a, $kind, $sentBy);
                if ($queued === null) {
                    // Cloud API off / no template for this message: one click for the receptionist (wa.me), never a silent loss
                    return $this->finish($row, 'link', null, null, $this->log($a, 'whatsapp', $recipient, $kind, 'queued', null, null));
                }
                if ($queued->status === 'blocked') {
                    return $this->finish($row, 'skipped', null, mb_substr((string) ($queued->error ?: 'WhatsApp message blocked'), 0, 250));
                }
                $ref = (string) $queued->getKey();
            } elseif ($channel === 'sms') {
                $provider = app((string) config('reports.sms.provider_class'));
                $ref = $provider instanceof SmsProvider ? $provider->send($recipient, $text) : throw new \RuntimeException('SMS provider is not configured correctly.');
            } else {
                Notification::route('mail', $recipient)->notify(new AppointmentNotification($this->subject($a, $kind), $text));
            }

            return $this->finish($row, $status, $ref, null, $this->log($a, $channel, $recipient, $kind, 'sent', $ref, null));
        } catch (Throwable $e) {
            return $this->finish($row, 'failed', null, mb_substr($e::class === \InvalidArgumentException::class ? $e->getMessage() : 'Delivery failed ('.class_basename($e).')', 0, 250), $this->log($a, $channel, $recipient, $kind, 'failed', null, 'delivery failed'));
        }
    }

    /** Insert-or-claim the message row. Null = somebody else already sent / holds it. @return object|null */
    private function claim(Appointment $a, string $kind, string $channel, ?string $sentBy): ?object
    {
        $id = (string) Str::uuid7();
        $inserted = DB::table('appointment_messages')->insertOrIgnore([
            'id' => $id, 'company_id' => $a->company_id, 'branch_id' => $a->branch_id, 'appointment_id' => $a->id, 'kind' => $kind, 'channel' => $channel, 'status' => 'pending', 'attempts' => 1, 'sent_by' => $sentBy,
        ]);
        if ($inserted === 1) {
            return DB::table('appointment_messages')->forCompany()->where('id', $id)->first();
        }

        // an automatic message exists already: retry it only when it failed (bounded) or was claimed and then abandoned
        $row = DB::table('appointment_messages')->forCompany()->where('appointment_id', $a->id)->where('kind', $kind)->where('channel', $channel)->lockForUpdate()->first();
        $stale = $row && $row->status === 'pending' && now()->diffInMinutes($row->updated_at, true) > 10;
        if ($row && ($stale || ($row->status === 'failed' && $row->attempts < (int) config('appointments.max_attempts', 3)))) {
            DB::table('appointment_messages')->forCompany()->where('id', $row->id)->update(['status' => 'pending', 'attempts' => $row->attempts + 1, 'updated_at' => now()]);

            return $row;
        }

        return null;
    }

    private function finish(object $row, string $status, ?string $ref, ?string $error, ?string $logId = null): string
    {
        DB::table('appointment_messages')->forCompany()->where('id', $row->id)->update([
            'status' => $status, 'error' => $error, 'notification_log_id' => $logId, 'sent_at' => in_array($status, ['sent', 'link'], true) ? now() : null, 'updated_at' => now(),
        ]);

        return $status;
    }

    private function log(Appointment $a, string $channel, string $recipient, string $kind, string $status, ?string $ref, ?string $error): string
    {
        return NotificationLog::query()->create([
            'branch_id' => $a->branch_id, 'channel' => $channel, 'recipient' => Recipient::mask($channel, $recipient), 'template' => 'appointment.'.$kind, 'subject' => null, 'body' => null,
            'status' => $status, 'provider_ref' => $ref, 'error' => $error, 'notifiable_type' => $a->getMorphClass(), 'notifiable_id' => $a->id, 'sent_at' => $status === 'sent' ? now() : null,
        ])->id;
    }

    /**
     * Hands the message to the WhatsApp layer (queue, retry, opt-out STOP, daily cap, approved templates). Null = not available right now.
     * Appointment confirmations and moves use `appointment_confirmation`, reminders `appointment_reminder`; a cancellation has no template.
     */
    private function queueWhatsApp(string $to, Appointment $a, string $kind, ?string $sentBy): ?WhatsAppMessage
    {
        $wa = app(WhatsAppService::class);
        if ($kind === 'cancelled' || ! $wa->active()) {
            return null;
        }

        return $wa->sendTemplate(
            str_starts_with($kind, 'reminder') ? 'appointment_reminder' : 'appointment_confirmation',
            $to,
            ['lab' => (string) DB::table('companies')->where('id', $a->company_id)->value('name'), 'when' => $this->whenText($a), 'where' => (string) DB::table('branches')->forCompany()->where('id', $a->branch_id)->value('name')],
            new SendContext(branchId: $a->branch_id, relatedType: 'appointment', relatedId: $a->id, locale: $this->locale(), createdBy: $sentBy, idempotencyKey: "appt:{$a->id}:{$kind}"),
        );
    }

    private function subject(Appointment $a, string $kind): string
    {
        return match ($kind) {
            'cancelled' => 'Appointment cancelled',
            'rescheduled' => 'Appointment rescheduled',
            'reminder_24h', 'reminder_2h' => 'Appointment reminder',
            default => 'Appointment '.$a->appointment_no,
        };
    }

    private function phone(Appointment $a): ?string
    {
        try {
            $raw = $a->contact_phone ?: $a->patient?->phone;

            return blank($raw) ? null : Recipient::phone((string) $raw);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function email(Appointment $a): ?string
    {
        try {
            $raw = $a->patient?->email;

            return blank($raw) ? null : Recipient::email((string) $raw);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function locale(): string
    {
        $l = (string) DB::table('companies')->where('id', $this->tenant->companyId())->value('locale');

        return str_starts_with($l, 'ur') ? 'ur' : 'en';
    }
}
