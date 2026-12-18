<?php

namespace App\Listeners;

use App\Events\ReportFinalized;
use App\Events\ReportReleased;
use App\Mail\ReferrerReportReadyMail;
use App\Models\Platform\NotificationLog;
use App\Models\Result\Report;
use App\Services\Referrer\ReferrerPortalQueries;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * A report of an order that names a referring doctor is released: put a "report ready" notice in the doctor's portal inbox and, if the doctor opted in and
 * has an e-mail address, send a short e-mail (order number only). It honours the patient's consent and the confidential-test rule: when the doctor may not
 * open the report there is no notice and no e-mail. Never blocks or fails the release: any error is logged.
 */
class NotifyReferrerOfReleasedReport
{
    public function __construct(private readonly ReferrerPortalQueries $queries) {}

    public function handleFinalized(ReportFinalized $event): void
    {
        if ($event->released) {
            $this->notify($event->report);
        }
    }

    public function handleReleased(ReportReleased $event): void
    {
        $this->notify($event->report);
    }

    public function notify(Report $report): void
    {
        try {
            app(CurrentTenant::class)->withoutTenancy(fn () => $this->send($report->company_id, $report->getKey()));
        } catch (Throwable $e) {
            Log::warning('referrer.notify.failed', ['report' => $report->getKey(), 'error' => $e::class]);
            report($e);
        }
    }

    private function send(string $companyId, string $reportId): void
    {
        $r = DB::selectOne(
            'SELECT rp.id, rp.version, rp.status, rp.released_at, o.id AS order_id, o.order_no, o.branch_id, o.referrer_id,
                    a.id AS account_id, a.notify_email, rf.email, c.name AS lab
             FROM reports rp
             JOIN orders o ON o.company_id = rp.company_id AND o.id = rp.order_id
             JOIN referrer_portal_accounts a ON a.company_id = o.company_id AND a.referrer_id = o.referrer_id AND a.is_active AND a.deleted_at IS NULL
             JOIN referrers rf ON rf.company_id = o.company_id AND rf.id = o.referrer_id AND rf.is_active AND rf.deleted_at IS NULL
             JOIN companies c ON c.id = rp.company_id
             WHERE rp.company_id = ? AND rp.id = ?',
            [$companyId, $reportId],
        );

        if ($r === null || $r->status !== 'final' || $r->released_at === null) {
            return;
        }

        $mine = $this->queries->reportsFor($companyId, $r->referrer_id, [$r->order_id])[$r->order_id] ?? [];
        $allowed = collect($mine)->contains(fn ($x) => $x['id'] === $reportId && $x['can_download']);

        if (! $allowed) {
            return; // the patient said no, or the report holds a confidential test
        }

        $amended = (int) $r->version > 1;
        $inserted = DB::table('referrer_portal_notifications')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'referrer_id' => $r->referrer_id, 'order_id' => $r->order_id, 'report_id' => $reportId,
            'kind' => $amended ? 'report_amended' : 'report_ready', 'created_at' => now(),
        ]);

        if ($inserted === 0 || ! $r->notify_email || blank($r->email)) {
            return;
        }

        $this->email($companyId, $r->branch_id, $reportId, (string) $r->email, new ReferrerReportReadyMail((string) $r->lab, (string) $r->order_no, rtrim((string) config('app.url'), '/').'/doctor/login', $amended));
    }

    private function email(string $companyId, string $branchId, string $reportId, string $to, ReferrerReportReadyMail $mail): void
    {
        $at = (int) strpos($to, '@');
        $masked = substr($to, 0, min(2, $at)).str_repeat('*', max(1, $at - 2)).substr($to, $at);
        $tenant = app(CurrentTenant::class);

        // the notification log is a tenant table: write it as the report's company and branch (this listener runs with tenancy bypassed)
        $tenant->withTenancy(fn () => $tenant->runAs($companyId, $branchId, function () use ($branchId, $reportId, $to, $masked, $mail): void {
            $log = NotificationLog::query()->create([
                'branch_id' => $branchId, 'channel' => 'email', 'recipient' => $masked, 'template' => 'referrer_report_ready', 'subject' => $mail->envelope()->subject,
                'body' => 'Report ready notice for the referring doctor (no patient data)', 'status' => 'queued', 'notifiable_type' => (new Report)->getMorphClass(), 'notifiable_id' => $reportId,
            ]);

            try {
                Mail::to($to)->send($mail);
                $log->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
            } catch (Throwable $e) {
                $log->forceFill(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 200)])->save();
                Log::warning('referrer.notify.mail_failed', ['report' => $reportId, 'error' => $e::class]);
            }
        }));
    }
}
