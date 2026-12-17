<?php

namespace App\Services\Reports\Delivery;

use App\Exceptions\ReportHeldException;
use App\Jobs\Reports\SendReportDeliveryJob;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Platform\NotificationLog;
use App\Models\Result\Report;
use App\Models\Result\ReportDelivery;
use App\Models\User;
use App\Services\ReportAccessService;
use App\Services\Reports\ReportLifecycleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Creates the delivery record, the secure share link and (for e-mail / SMS / WhatsApp API) the queued job. Every send is recorded in
 * report_deliveries + notification_logs; the recipient is masked in both and kept encrypted on the delivery row for retries.
 */
class ReportDeliveryService
{
    public function __construct(
        private readonly ReportLifecycleService $lifecycle,
        private readonly ReportAccessService $access,
        private readonly WhatsAppLinkBuilder $waLinks,
    ) {}

    /**
     * @param  array{mode?: string, via?: string, pin?: bool, require_dob?: bool, expires_days?: int}  $opts
     * @return array{delivery: ReportDelivery, wa_url: ?string, pin: ?string}
     *
     * @throws ReportHeldException when the order is unpaid and the report is not released
     */
    public function send(Report $report, string $channel, ?string $recipient, array $opts = [], ?User $by = null): array
    {
        if (! in_array($channel, ['print', 'email', 'sms', 'whatsapp', 'portal'], true)) {
            throw new InvalidArgumentException('Unknown delivery channel.');
        }

        $this->lifecycle->assertReleasable($report);
        $report->refresh();

        $order = $report->order()->firstOrFail();

        if ($channel === 'print') {
            return ['delivery' => $this->recordOnly($report, 'print', $by), 'wa_url' => null, 'pin' => null];
        }

        if ($channel === 'portal') {
            if (! DB::table('patient_portal_accounts')->where('company_id', $report->company_id)->where('patient_id', $order->patient_id)->whereNull('deleted_at')->exists()) {
                throw new InvalidArgumentException('This patient has no portal login yet.');
            }

            return ['delivery' => $this->recordOnly($report, 'portal', $by), 'wa_url' => null, 'pin' => null];
        }

        $via = $opts['via'] ?? 'api';
        $mode = $opts['mode'] ?? ($channel === 'email' ? 'attachment' : 'link');

        if (! in_array($mode, ['attachment', 'link'], true) || ($channel !== 'email' && $mode === 'attachment')) {
            throw new InvalidArgumentException('Only e-mail can carry the PDF as an attachment.');
        }

        $address = $this->resolveRecipient($channel, $recipient, $order->patient_id);
        $isLink = $channel === 'whatsapp' && $via === 'link';

        $result = DB::transaction(function () use ($report, $order, $channel, $address, $mode, $isLink, $opts, $by) {
            $delivery = new ReportDelivery(['report_id' => $report->getKey(), 'channel' => $channel, 'mode' => $isLink ? 'wa_link' : $mode, 'created_by' => $by?->getKey()]);
            $delivery->forceFill(['recipient' => Recipient::mask($channel, $address), 'recipient_encrypted' => $address, 'status' => 'queued']);

            $log = NotificationLog::query()->create([
                'branch_id' => $order->branch_id, 'channel' => $channel, 'recipient' => Recipient::mask($channel, $address), 'template' => 'report_ready',
                'subject' => 'Report '.$report->report_no, 'body' => 'Report '.$report->report_no.' ready (secure link)', 'status' => 'queued',
                'notifiable_type' => $report->getMorphClass(), 'notifiable_id' => $report->getKey(),
            ]);
            $delivery->notification_log_id = $log->getKey();
            $delivery->save();

            $issued = $this->access->issueDerived(
                $report, ['verify', 'view', 'download'], now()->addDays((int) ($opts['expires_days'] ?? config('reports.share.ttl_days', 30))),
                requireDob: (bool) ($opts['require_dob'] ?? true), withPin: (bool) ($opts['pin'] ?? false), by: $by, deliveryId: $delivery->getKey(),
            );

            return [$delivery, $log, $issued];
        });

        [$delivery, $log, $issued] = $result;
        $waUrl = null;

        if ($isLink) {
            $payload = $this->payload($report, $address, $issued['link_key'], 'link', $issued['pin'] !== null, (bool) ($opts['require_dob'] ?? true));
            $waUrl = $this->waLinks->url($address, $payload->message());
            $delivery->forceFill(['status' => 'sent', 'attempts' => 1, 'last_attempt_at' => now(), 'provider_ref' => 'wa.me'])->save();
            $log->forceFill(['status' => 'sent', 'sent_at' => now(), 'provider_ref' => 'wa.me'])->save();
        } else {
            $this->dispatch($delivery);
        }

        return ['delivery' => $delivery->refresh(), 'wa_url' => $waUrl, 'pin' => $issued['pin']];
    }

    /** Staff pressed "retry" on a failed delivery. */
    public function retry(ReportDelivery $delivery): ReportDelivery
    {
        if ($delivery->status !== 'failed' || $delivery->recipient_encrypted === null) {
            throw new InvalidArgumentException('Only failed e-mail / SMS / WhatsApp deliveries can be retried.');
        }

        $delivery->forceFill(['status' => 'queued', 'last_error' => null, 'next_retry_at' => null])->save();
        $this->dispatch($delivery);

        return $delivery->refresh();
    }

    public function payload(Report $report, string $recipient, string $linkKey, string $mode, bool $hasPin, bool $requireDob, ?\Closure $pdf = null): DeliveryPayload
    {
        $lab = (string) DB::table('companies')->where('id', $report->company_id)->value('name');
        $hint = match (true) {
            $hasPin && $requireDob => "To open it, enter the patient's date of birth and the PIN given to you by the laboratory.",
            $hasPin => 'To open it, enter the PIN given to you by the laboratory.',
            $requireDob => "To open it, enter the patient's date of birth.",
            default => '',
        };

        return new DeliveryPayload(
            recipient: $recipient, link: route('reports.v.show', ['key' => $linkKey]), labName: $lab, reportNo: (string) $report->report_no,
            mode: $mode, pinHint: $hint, pdf: $pdf ?? fn () => $this->lifecycle->pdf($report),
            bundleCount: $this->bundleSize($report),
        );
    }

    /** How many released reports of this visit the link opens: 1 for a combined report, n for a split visit (portal / WhatsApp / e-mail send ONE bundle link). */
    public function bundleSize(Report $report): int
    {
        return max(1, (int) DB::table('reports')->where('company_id', $report->company_id)->where('order_id', $report->order_id)->where('status', 'final')->whereNotNull('released_at')->count());
    }

    /**
     * Send the whole visit in one message: one secure link (it opens the list of every released report of the visit). The first released report
     * carries the link; every other released report of the visit gets its own delivery row (same channel, same notification) so each report's
     * history shows it went out. Reports still held (unpaid) are neither listed nor sent.
     *
     * @param  array<string, mixed>  $opts
     * @return array{delivery: ReportDelivery, wa_url: ?string, pin: ?string, reports: list<string>}
     */
    public function sendBundle(Order $order, string $channel, ?string $recipient, array $opts = [], ?User $by = null): array
    {
        $reports = Report::query()->where('order_id', $order->getKey())->where('status', 'final')->orderBy('report_no')->get();

        foreach ($reports as $r) {
            if ($r->released_at === null) {
                try {
                    $this->lifecycle->assertReleasable($r);
                } catch (ReportHeldException) {
                    // that report stays held; the others still go out
                }
            }
        }

        $released = $reports->fresh()->filter(fn (Report $r) => $r->released_at !== null)->values();

        if ($released->isEmpty()) {
            throw new InvalidArgumentException('No report of this visit has been released yet.');
        }

        $out = $this->send($released->first(), $channel, $recipient, $opts, $by);

        foreach ($released->slice(1) as $other) {
            $d = new ReportDelivery(['report_id' => $other->getKey(), 'channel' => $channel, 'mode' => $out['delivery']->mode, 'created_by' => $by?->getKey()]);
            $d->forceFill([
                'recipient' => $out['delivery']->recipient, 'status' => $out['delivery']->status, 'attempts' => $out['delivery']->attempts,
                'notification_log_id' => $out['delivery']->notification_log_id, 'last_attempt_at' => $out['delivery']->last_attempt_at,
            ])->save();
        }

        return $out + ['reports' => $released->pluck('id')->all()];
    }

    private function dispatch(ReportDelivery $delivery): void
    {
        try {
            SendReportDeliveryJob::dispatch((string) $delivery->getKey())->forTenant((string) $delivery->company_id)->afterCommit();
        } catch (Throwable $e) {
            // sync queue driver: the job already recorded its failure on the row; do not turn that into a 500 for the user
            Log::warning('report.delivery.dispatch_failed', ['delivery' => $delivery->getKey(), 'error' => $e::class]);
        }
    }

    private function recordOnly(Report $report, string $channel, ?User $by): ReportDelivery
    {
        $delivery = new ReportDelivery(['report_id' => $report->getKey(), 'channel' => $channel, 'mode' => 'link', 'created_by' => $by?->getKey()]);
        $delivery->forceFill(['status' => 'delivered', 'delivered_at' => now(), 'attempts' => 1, 'last_attempt_at' => now()])->save();

        return $delivery;
    }

    private function resolveRecipient(string $channel, ?string $given, string $patientId): string
    {
        if ($given === null || trim($given) === '') {
            $patient = Patient::query()->findOrFail($patientId);
            $given = $channel === 'email' ? $patient->email : $patient->phone;

            if ($given === null || $given === '') {
                throw new InvalidArgumentException('The patient has no '.($channel === 'email' ? 'e-mail address' : 'mobile number').' on file.');
            }
        }

        return $channel === 'email' ? Recipient::email($given) : Recipient::phone($given);
    }
}
