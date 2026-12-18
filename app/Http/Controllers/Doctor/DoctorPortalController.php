<?php

namespace App\Http\Controllers\Doctor;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Reports\ReportsController;
use App\Models\Party\Referrer;
use App\Models\Party\ReferrerPortalAccount;
use App\Models\Result\ReportDelivery;
use App\Services\Referrer\ReferrerPortalQueries;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * The referring doctor's own pages. The referrer id and company ALWAYS come from the signed-in account (CurrentTenant::portalReferrerId), never from the
 * URL or the request body: there is no parameter a doctor could change to look at another doctor's data. Report ids from the URL are checked against
 * the doctor's own released reports and answer 404 for "not yours" and "not allowed" alike.
 */
class DoctorPortalController extends Controller
{
    public function __construct(private readonly ReferrerPortalQueries $queries, private readonly CurrentTenant $tenant) {}

    private function ids(): array
    {
        $referrer = $this->tenant->portalReferrerId();
        $company = $this->tenant->companyId();
        abort_if($referrer === null || $company === null, 403);

        return [(string) $company, $referrer];
    }

    private function referrer(string $company, string $id): Referrer
    {
        return Referrer::query()->where('company_id', $company)->findOrFail($id);
    }

    public function home(Request $request)
    {
        [$company, $rid] = $this->ids();
        $ref = $this->referrer($company, $rid);
        $tz = (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: 'UTC');
        $recent = $this->queries->orders($company, $rid, 'ready', null, 5);
        $reports = $this->queries->reportsFor($company, $rid, $recent->pluck('id')->all());

        return Inertia::render('Doctor/Dashboard', [
            'referrer' => $this->profileOf($ref),
            'counts' => $this->queries->stageCounts($company, $rid),
            'monthly' => $this->queries->monthly($company, $rid, $tz),
            'notifications' => $this->notifications($company, $rid),
            'recent' => $recent->getCollection()->map(fn ($o) => $this->orderRow($o, $reports[$o->id] ?? []))->values(),
        ]);
    }

    public function orders(Request $request)
    {
        [$company, $rid] = $this->ids();
        $data = $request->validate(['stage' => ['nullable', 'in:booked,collected,processing,ready,cancelled'], 'q' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $page = $this->queries->orders($company, $rid, $data['stage'] ?? null, $data['q'] ?? null);
        $reports = $this->queries->reportsFor($company, $rid, $page->pluck('id')->all());

        return Inertia::render('Doctor/Orders', [
            'orders' => $page->getCollection()->map(fn ($o) => $this->orderRow($o, $reports[$o->id] ?? []))->values(),
            'meta' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
            'filters' => ['stage' => $data['stage'] ?? '', 'q' => $data['q'] ?? ''],
            'counts' => $this->queries->stageCounts($company, $rid),
        ]);
    }

    public function commissions()
    {
        [$company, $rid] = $this->ids();
        $tz = (string) (DB::table('companies')->where('id', $company)->value('timezone') ?: 'UTC');

        return Inertia::render('Doctor/Commissions', [
            'summary' => $this->queries->commissions($company, $rid),
            'monthly' => $this->queries->monthly($company, $rid, $tz),
            'counts' => $this->queries->stageCounts($company, $rid),
            'currency' => (string) (DB::table('companies')->where('id', $company)->value('currency') ?: 'PKR'),
        ]);
    }

    public function profile()
    {
        [$company, $rid] = $this->ids();

        return Inertia::render('Doctor/Profile', ['referrer' => $this->profileOf($this->referrer($company, $rid)), 'counts' => $this->queries->stageCounts($company, $rid)]);
    }

    /** @return array<string, mixed> */
    private function profileOf(Referrer $of): array
    {
        $a = ReferrerPortalAccount::query()->where('referrer_id', $of->getKey())->first();

        return [
            'name' => $of->name, 'code' => $of->code, 'kind' => $of->kind, 'specialization' => $of->specialization, 'qualification' => $of->qualification,
            'pmdc_no' => $of->pmdc_no, 'phone' => $of->phone, 'email' => $of->email, 'notify_email' => (bool) $a?->notify_email,
            'last_login_at' => $a?->last_login_at?->toIso8601String(),
        ];
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        [, $rid] = $this->ids();
        $data = $request->validate(['notify_email' => ['required', 'boolean']]);
        ReferrerPortalAccount::query()->where('referrer_id', $rid)->firstOrFail()->forceFill(['notify_email' => (bool) $data['notify_email']])->save();

        return back()->with('success', 'Saved.');
    }

    public function pdf(string $report, ReportLifecycleService $lifecycle, ReportAudit $audit): Response
    {
        [$company, $rid] = $this->ids();
        $r = $this->queries->downloadable($company, $rid, $report);
        abort_if($r === null, 404);

        $bytes = $lifecycle->pdf($r);
        $d = new ReportDelivery(['report_id' => $r->getKey(), 'channel' => 'download', 'mode' => 'link', 'created_by' => request()->user()->getKey()]);
        $d->forceFill(['status' => 'delivered', 'delivered_at' => now(), 'attempts' => 1, 'last_attempt_at' => now()])->save();
        $audit->custom($company, null, 'report_downloaded_doctor', $r->getMorphClass(), (string) $r->getKey(), null, ['referrer_id' => $rid]);

        // opening a report clears its notice
        DB::table('referrer_portal_notifications')->where('company_id', $company)->where('referrer_id', $rid)->where('report_id', $r->getKey())->whereNull('read_at')->update(['read_at' => now()]);

        return ReportsController::pdfResponse($bytes, $r->report_no.'.pdf', true);
    }

    public function readNotification(string $notification): RedirectResponse
    {
        [$company, $rid] = $this->ids();
        abort_unless(preg_match('/^[0-9a-f-]{36}$/', $notification) === 1, 404);
        $n = DB::table('referrer_portal_notifications')->where('company_id', $company)->where('referrer_id', $rid)->where('id', $notification)->update(['read_at' => now()]);
        abort_if($n === 0, 404);

        return back();
    }

    public function readAllNotifications(): RedirectResponse
    {
        [$company, $rid] = $this->ids();
        DB::table('referrer_portal_notifications')->where('company_id', $company)->where('referrer_id', $rid)->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    /** @return array{unread: int, items: list<array<string, mixed>>} */
    private function notifications(string $company, string $rid): array
    {
        $rows = DB::select(
            'SELECT n.id, n.kind, n.read_at, n.created_at, o.order_no, n.report_id FROM referrer_portal_notifications n
             JOIN orders o ON o.company_id = n.company_id AND o.id = n.order_id AND o.referrer_id = n.referrer_id
             WHERE n.company_id = ? AND n.referrer_id = ? ORDER BY n.created_at DESC, n.id DESC LIMIT 10',
            [$company, $rid],
        );

        return [
            'unread' => (int) DB::table('referrer_portal_notifications')->where('company_id', $company)->where('referrer_id', $rid)->whereNull('read_at')->count(),
            'items' => array_map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'order_no' => $n->order_no, 'report_id' => $n->report_id, 'read' => $n->read_at !== null, 'at' => CarbonImmutable::parse($n->created_at)->toIso8601String()], $rows),
        ];
    }

    /** @param  list<array<string, mixed>>  $reports */
    private function orderRow(object $o, array $reports): array
    {
        $dob = CarbonImmutable::parse($o->dob);

        return [
            'id' => $o->id, 'order_no' => $o->order_no, 'ordered_at' => CarbonImmutable::parse($o->ordered_at)->toIso8601String(), 'stage' => $o->stage, 'priority' => $o->priority,
            'patient' => ['name' => $o->patient_name, 'sex' => $o->sex, 'age' => (int) floor($dob->diffInYears(CarbonImmutable::now())), 'mrn' => $o->mrn],
            'reports' => $reports,
        ];
    }
}
