<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Result\Report;
use App\Models\Result\ReportAccessToken;
use App\Services\ReportAccessService;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Public pages behind the QR code / secure link. No login. Until the visitor proves the date of birth (and PIN when the lab set one) the page
 * shows ONLY: report number, laboratory, report date and valid / amended / revoked. After a correct proof it also offers the PDF.
 * Unknown, malformed and tampered links all get the same neutral 404 page (nothing to enumerate); every response is no-store.
 */
class VerificationController extends Controller
{
    public function __construct(private readonly ReportAccessService $access, private readonly CurrentTenant $tenant) {}

    public function show(Request $request, string $key)
    {
        $token = $this->access->locateAny($key);

        if ($token === null) {
            return $this->invalid();
        }

        $info = $this->info($token);

        if ($info === null) {
            return $this->invalid();
        }

        $unlocked = $this->unlocked($request, $token) && $info['state'] === 'valid';
        $details = $unlocked ? $this->details($token) : null;

        return $this->noStore(response()->view('reports.verify.show', [
            'key' => $key, 'info' => $info, 'token' => $token, 'unlocked' => $unlocked, 'details' => $details,
            'canUnlock' => $info['state'] === 'valid' && in_array('view', $token->scopes, true),
            'needsPin' => $token->pin_hash !== null, 'needsDob' => (bool) $token->require_dob,
            'locked' => $token->locked_until !== null && $token->locked_until->isFuture(),
            'error' => session('verify_error'),
        ]));
    }

    public function unlock(Request $request, string $key)
    {
        $token = $this->access->locateAny($key);

        if ($token === null || $this->info($token) === null) {
            return $this->invalid();
        }

        $data = $request->validate([
            'dob' => ['nullable', 'string', 'max:20'],
            'pin' => ['nullable', 'string', 'max:12', Rule::when($token->pin_hash !== null, ['required'])],
        ]);

        $live = $this->access->locate($key);

        if ($live === null) {
            return redirect()->route('reports.v.show', $key);
        }

        if ($live->locked_until !== null && $live->locked_until->isFuture()) {
            return redirect()->route('reports.v.show', $key)->with('verify_error', 'locked');
        }

        $ok = $this->access->authorise($live, 'view', $data['pin'] ?? null, $this->normaliseDob($data['dob'] ?? null));

        if (! $ok) {
            $fresh = $this->access->locateAny($key);
            $locked = $fresh?->locked_until !== null && $fresh->locked_until->isFuture();

            return redirect()->route('reports.v.show', $key)->with('verify_error', $locked ? 'locked' : 'mismatch');
        }

        $request->session()->put($this->grantKey($token), now()->addMinutes((int) config('reports.share.grant_minutes', 15))->getTimestamp());

        return redirect()->route('reports.v.show', $key);
    }

    /** $sibling: another report of the SAME visit (bundle link). The proof of identity given for this link covers the visit's other released reports. */
    public function pdf(Request $request, string $key, ?string $sibling = null)
    {
        $token = $this->access->locate($key);

        if ($token === null || ! $this->unlocked($request, $token)) {
            return $this->invalid();
        }

        $info = $this->info($token);

        if ($info === null || $info['state'] !== 'valid' || ! array_intersect(['view', 'download'], $token->scopes)) {
            return $this->invalid();
        }

        $reportId = $token->report_id;

        if ($sibling !== null) {
            $reportId = $this->bundleReports($token)->firstWhere('id', $sibling)?->id;

            if ($reportId === null) {
                return $this->invalid();
            }
        }

        $row = DB::table('reports')->where('company_id', $token->company_id)->where('id', $reportId)->first();

        if ($row === null || $row->released_at === null) {
            return $this->noStore(response()->view('reports.verify.invalid', ['message' => 'This report has not been released yet. Please contact the laboratory.'], 409));
        }

        $bytes = $this->tenant->runAs((string) $token->company_id, null, function () use ($token, $reportId) {
            $report = Report::query()->withoutGlobalScopes()->where('company_id', $token->company_id)->findOrFail($reportId);

            return app(ReportLifecycleService::class)->pdf($report);
        });

        app(ReportAudit::class)->custom((string) $token->company_id, null, 'report_viewed_via_link', 'reports', (string) $reportId, null, ['via' => 'link', 'token' => $token->getKey(), 'bundle' => $sibling !== null]);

        return $this->noStore(response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="report-'.Str::slug($row->report_no ?: 'report').'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    /**
     * Validity facts only. Reads across tenants on purpose (the visitor has no tenant); selects nothing about the patient.
     *
     * @return array{state: string, report_no: ?string, lab: string, date: ?string, version: int, newer: bool}|null
     */
    private function info(ReportAccessToken $token): ?array
    {
        $row = DB::selectOne(
            'SELECT r.report_no, r.status, r.version, r.signed_at, c.name AS lab, c.timezone,
                    EXISTS (SELECT 1 FROM reports r2 WHERE r2.order_id = r.order_id AND r2.group_key = r.group_key AND r2.version > r.version AND r2.status = \'final\') AS newer
             FROM reports r JOIN companies c ON c.id = r.company_id
             WHERE r.company_id = ? AND r.id = ?',
            [$token->company_id, $token->report_id],
        );

        if ($row === null || $row->status === 'draft') {
            return null;
        }

        $state = match (true) {
            $token->revoked_at !== null || $row->status === 'cancelled' => 'revoked',
            $token->expires_at->isPast() => 'expired',
            $row->status === 'superseded' || $row->newer => 'amended',
            default => 'valid',
        };

        return [
            'state' => $state, 'report_no' => $row->report_no, 'lab' => $row->lab, 'version' => (int) $row->version, 'newer' => (bool) $row->newer,
            'date' => $row->signed_at ? CarbonImmutable::parse($row->signed_at)->setTimezone($row->timezone ?: 'UTC')->format('d M Y') : null,
        ];
    }

    /** Shown only after the date-of-birth / PIN proof. */
    private function details(ReportAccessToken $token): array
    {
        $head = DB::selectOne(
            'SELECT p.name, o.order_no, r.page_count FROM reports r JOIN orders o ON o.company_id = r.company_id AND o.id = r.order_id
             JOIN patients p ON p.company_id = o.company_id AND p.id = o.patient_id WHERE r.company_id = ? AND r.id = ?',
            [$token->company_id, $token->report_id],
        );
        $tests = DB::table('order_items as oi')->join('reports as r', fn ($j) => $j->on('oi.company_id', '=', 'r.company_id')->on('oi.order_id', '=', 'r.order_id'))
            ->join('tests as t', fn ($j) => $j->on('t.company_id', '=', 'oi.company_id')->on('t.id', '=', 'oi.test_id'))
            ->where('r.company_id', $token->company_id)->where('r.id', $token->report_id)->where('oi.status', '!=', 'cancelled')
            // a split report names only its own tests (report_items); legacy reports have none stored -> every line of the order
            ->where(fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('report_items as ri')->whereColumn('ri.report_id', 'r.id')->whereColumn('ri.order_item_id', 'oi.id'))
                ->orWhereNotExists(fn ($e) => $e->selectRaw('1')->from('report_items as ri2')->whereColumn('ri2.report_id', 'r.id')))
            ->orderBy('t.name')->pluck('t.name')->all();

        $bundle = $this->bundleReports($token)->map(fn ($b) => [
            'id' => $b->id, 'report_no' => $b->report_no, 'label' => $b->group_label, 'pages' => $b->page_count, 'current' => $b->id === $token->report_id,
        ])->values()->all();

        return ['patient' => $head?->name, 'pages' => $head?->page_count, 'tests' => $tests, 'bundle' => count($bundle) > 1 ? $bundle : []];
    }

    /** Released, current reports of the visit the token's report belongs to (the token's own report included), same company only. */
    private function bundleReports(ReportAccessToken $token): Collection
    {
        return DB::table('reports as b')->join('reports as me', fn ($j) => $j->on('me.company_id', '=', 'b.company_id')->on('me.order_id', '=', 'b.order_id'))
            ->where('me.company_id', $token->company_id)->where('me.id', $token->report_id)->where('b.status', 'final')->whereNotNull('b.released_at')
            ->orderBy('b.report_no')->get(['b.id', 'b.report_no', 'b.group_label', 'b.page_count']);
    }

    private function unlocked(Request $request, ReportAccessToken $token): bool
    {
        $until = (int) $request->session()->get($this->grantKey($token), 0);

        return $until > now()->getTimestamp() && array_intersect(['view', 'download'], $token->scopes) !== [];
    }

    private function grantKey(ReportAccessToken $token): string
    {
        return 'report_grant.'.$token->getKey();
    }

    private function normaliseDob(?string $dob): ?string
    {
        if ($dob === null || trim($dob) === '') {
            return null;
        }

        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($dob));

            if ($d !== false && $d->format($format) === trim($dob)) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    private function invalid(string $message = 'This link is not valid.')
    {
        return $this->noStore(response()->view('reports.verify.invalid', ['message' => $message], 404));
    }

    private function noStore(Response|RedirectResponse $response)
    {
        return $response->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
