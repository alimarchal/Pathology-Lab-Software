<?php

namespace App\Services\Messaging\WhatsApp;

use App\Jobs\Reports\SendReportDeliveryJob;
use App\Models\Messaging\WhatsAppAutoSendRule;
use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Models\Platform\NotificationLog;
use App\Models\Result\Report;
use App\Models\Result\ReportDelivery;
use App\Models\User;
use App\Services\ReportAccessService;
use App\Services\Reports\Delivery\ReportDeliveryService;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Automatically send reports on WhatsApp". Runs after a report is released (hook in WhatsAppServiceProvider) and for the manual
 * "Send PDF on WhatsApp" button. Every send is a normal report_deliveries row (same delivery tab, retry, receipts) carried by the existing
 * SendReportDeliveryJob -> WhatsAppCloudChannel -> ReportDeliveryBridge. The PDF is the stored final A4 report (never re-rendered).
 *
 * Rules: only the final released version; mode on_release_if_paid never sends an unpaid-override release; STOP / per-patient "do not WhatsApp"
 * honoured; one delivery per (report version, number); a household number only ever gets THAT patient's report; amended versions go out again
 * with an "amended" text.
 */
class AutoReportSender
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
        private readonly WhatsAppConfig $cfg,
        private readonly OptOuts $optOuts,
        private readonly ReportAccessService $access,
        private readonly WhatsAppAudit $audit,
    ) {}

    /** Most specific rule: department > branch > company > off. */
    public function ruleFor(Report $report): array
    {
        $order = $report->order()->first();
        $rules = WhatsAppAutoSendRule::query()->get();
        $pick = ($report->department_id !== null ? $rules->first(fn ($r) => $r->scope === 'department' && $r->department_id === $report->department_id) : null)
            ?? ($order?->branch_id !== null ? $rules->first(fn ($r) => $r->scope === 'branch' && $r->branch_id === $order->branch_id) : null)
            ?? $rules->first(fn ($r) => $r->scope === 'company');

        return ['mode' => $pick?->mode ?? 'off', 'content' => $pick?->content ?? 'pdf', 'copy_referrer' => (bool) ($pick?->copy_referrer ?? false), 'scope' => $pick?->scope ?? 'default'];
    }

    /** For the report page banner: is the Cloud API on, and what is the automatic rule for this report? */
    public function statusFor(Report $report): array
    {
        return ['cloud' => $this->whatsapp->active(), 'auto_mode' => $this->ruleFor($report)['mode']];
    }

    /**
     * Called for a freshly released report.
     *
     * @return list<array{to: string, result: string, delivery?: string}> result: queued | skipped:<reason>
     */
    public function onReleased(Report $report): array
    {
        $rule = $this->ruleFor($report);

        if ($rule['mode'] === 'off') {
            return [['to' => 'all', 'result' => 'skipped:off']];
        }

        if ($report->status !== 'final' || $report->released_at === null) {
            return [['to' => 'all', 'result' => 'skipped:not_released']];
        }

        if ($rule['mode'] === 'on_release_if_paid' && $report->released_unpaid) {
            return [['to' => 'all', 'result' => 'skipped:unpaid']];
        }

        if (! $this->whatsapp->active()) {
            return [['to' => 'all', 'result' => 'skipped:not_connected']]; // staff still has the wa.me button on the report
        }

        $out = [];

        foreach ($this->recipients($report, $rule['copy_referrer']) as $r) {
            $out[] = ['to' => $r['masked']] + $this->queueOne($report, $r['digits'], $rule['content'], $r['patient'], auto: true);
        }

        return $out === [] ? [['to' => 'all', 'result' => 'skipped:no_number']] : $out;
    }

    /**
     * Reception pressed "Send PDF on WhatsApp" (or the link). Ignores the automatic-mode setting, never STOP / the patient flag.
     *
     * @throws InvalidArgumentException when it cannot be sent (message is shown to the user)
     */
    public function sendNow(Report $report, ?string $to, string $content, ?User $by): ReportDelivery
    {
        if (! in_array($content, ['pdf', 'link'], true)) {
            throw new InvalidArgumentException('Choose PDF or link.');
        }

        app(ReportLifecycleService::class)->assertReleasable($report);
        $report->refresh();

        if (! $this->whatsapp->active()) {
            throw new InvalidArgumentException('WhatsApp is not connected: use the click-to-chat link instead.');
        }

        $patient = $this->patientOf($report);

        if ($patient?->do_not_whatsapp) {
            throw new InvalidArgumentException('This patient is marked "do not WhatsApp".');
        }

        $digits = $to !== null && trim($to) !== '' ? PhoneNumber::digits($to, $this->cfg->defaultCountryCode()) : ($this->recipients($report, false)[0]['digits'] ?? null);

        if ($digits === null) {
            throw new InvalidArgumentException('The patient has no mobile number on file.');
        }

        $r = $this->queueOne($report, $digits, $content, $patient, auto: false, by: $by);

        if (! isset($r['delivery'])) {
            throw new InvalidArgumentException(match ($r['result']) {
                'skipped:opted_out' => 'This number asked to stop WhatsApp messages (STOP).',
                'skipped:patient_flag' => 'This patient is marked "do not WhatsApp".',
                default => 'The report could not be queued.',
            });
        }

        return ReportDelivery::query()->findOrFail($r['delivery']);
    }

    /**
     * Who gets it: the patient's number, the guardian's for a minor, optionally the referring doctor. A number shared by a household is fine:
     * the message carries only THIS patient's report and first name.
     *
     * @return list<array{digits: string, masked: string, patient: ?Patient}>
     */
    public function recipients(Report $report, bool $copyReferrer): array
    {
        $patient = $this->patientOf($report);
        $out = [];

        if ($patient !== null && ! $patient->do_not_whatsapp) {
            $phone = $this->phoneFor($patient);

            if ($phone !== null) {
                $out[] = ['digits' => $phone, 'masked' => PhoneNumber::mask($phone), 'patient' => $patient];
            }
        } elseif ($patient !== null) {
            $this->audit->event((string) $report->company_id, 'whatsapp_auto_skipped', ['reason' => 'patient_flag', 'report_id' => $report->getKey()]);
        }

        if ($copyReferrer && ($referrerId = $report->order()->first()?->referrer_id) !== null) {
            $ref = Referrer::query()->find($referrerId);

            try {
                $digits = $ref?->phone ? PhoneNumber::digits((string) $ref->phone, $this->cfg->defaultCountryCode()) : null;
            } catch (InvalidPhoneNumber) {
                $digits = null;
            }

            if ($digits !== null && ! in_array($digits, array_column($out, 'digits'), true)) {
                $out[] = ['digits' => $digits, 'masked' => PhoneNumber::mask($digits), 'patient' => $patient];
            }
        }

        return $out;
    }

    /** Minor with a guardian in the household -> the guardian's number; otherwise the patient's own. */
    private function phoneFor(Patient $p): ?string
    {
        $number = $p->phone;

        if ($p->dob !== null && $p->dob->diffInYears(now()) < 18 && $p->household_id !== null) {
            $guardian = Patient::query()->where('household_id', $p->household_id)->where('is_guardian', true)->where('id', '!=', $p->getKey())->whereNull('deleted_at')->get()
                ->first(fn (Patient $g) => filled($g->phone) && ! $g->do_not_whatsapp);
            $number = $guardian?->phone ?? $number;
        }

        try {
            return filled($number) ? PhoneNumber::digits((string) $number, $this->cfg->defaultCountryCode()) : null;
        } catch (InvalidPhoneNumber) {
            return null;
        }
    }

    private function patientOf(Report $report): ?Patient
    {
        return $report->order()->first()?->patient()->first();
    }

    /** @return array{result: string, delivery?: string} */
    private function queueOne(Report $report, string $digits, string $content, ?Patient $patient, bool $auto, ?User $by = null): array
    {
        $companyId = (string) $report->company_id;

        if ($this->optOuts->isOptedOut($companyId, $digits)) {
            $this->audit->event($companyId, 'whatsapp_auto_skipped', ['reason' => 'opted_out', 'report_id' => $report->getKey()]);

            return ['result' => 'skipped:opted_out'];
        }

        $key = $auto ? hash('sha256', $report->getKey().'|'.$digits.'|auto') : null;

        if ($key !== null && ReportDelivery::query()->where('auto_key', $key)->exists()) {
            return ['result' => 'skipped:duplicate'];
        }

        // Link mode on a split visit: ONE message with ONE bundle link for every released report (ReportDeliveryService::sendBundle).
        // A report already covered by an earlier bundle message to this visit is not announced again.
        if ($content === 'link' && ($bundle = app(ReportDeliveryService::class))->bundleSize($report) > 1) {
            if (ReportDelivery::query()->where('report_id', $report->getKey())->where('channel', 'whatsapp')->where('mode', 'link')->where('status', '!=', 'failed')->exists()) {
                return ['result' => 'skipped:duplicate'];
            }

            $out = $bundle->sendBundle($report->order()->firstOrFail(), 'whatsapp', $digits, ['via' => 'api', 'mode' => 'link'], $by);
            $this->audit->event($companyId, 'whatsapp_report_queued', ['report_id' => $report->getKey(), 'delivery_id' => $out['delivery']->getKey(), 'auto' => $auto, 'content' => 'link', 'bundle' => count($out['reports'])]);

            return ['result' => 'queued', 'delivery' => (string) $out['delivery']->getKey()];
        }

        try {
            [$delivery] = DB::transaction(function () use ($report, $digits, $content, $key, $by) {
                $order = $report->order()->firstOrFail();
                $masked = PhoneNumber::mask($digits);
                $d = new ReportDelivery(['report_id' => $report->getKey(), 'channel' => 'whatsapp', 'mode' => $content === 'pdf' ? 'attachment' : 'link', 'created_by' => $by?->getKey()]);
                $d->forceFill(['recipient' => $masked, 'recipient_encrypted' => $digits, 'status' => 'queued', 'auto_key' => $key]);

                $log = NotificationLog::query()->create([
                    'branch_id' => $order->branch_id, 'channel' => 'whatsapp', 'recipient' => $masked, 'template' => $content === 'pdf' ? 'report_document' : 'report_ready',
                    'subject' => 'Report '.$report->report_no, 'body' => 'Report '.$report->report_no.' ready (WhatsApp)', 'status' => 'queued',
                    'notifiable_type' => $report->getMorphClass(), 'notifiable_id' => $report->getKey(),
                ]);
                $d->notification_log_id = $log->getKey();
                $d->save();

                $this->access->issueDerived($report, ['verify', 'view', 'download'], now()->addDays((int) config('reports.share.ttl_days', 30)), requireDob: true, withPin: false, by: $by, deliveryId: $d->getKey());

                return [$d];
            });
        } catch (UniqueConstraintViolationException) {
            return ['result' => 'skipped:duplicate']; // another worker won the race
        }

        $this->audit->event($companyId, 'whatsapp_report_queued', ['report_id' => $report->getKey(), 'delivery_id' => $delivery->getKey(), 'auto' => $auto, 'content' => $content]);
        SendReportDeliveryJob::dispatch((string) $delivery->getKey())->forTenant($companyId)->afterCommit();

        return ['result' => 'queued', 'delivery' => (string) $delivery->getKey()];
    }
}
