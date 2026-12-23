<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Models\Insurance\Claim;
use App\Services\Insurance\ClaimService;
use App\Services\Insurance\RemittanceService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

class ClaimController extends LabController
{
    public function __construct(private readonly ClaimService $claims, private readonly RemittanceService $remittances, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): Response|JsonResponse
    {
        $q = DB::table('claims as c')->where('c.company_id', $this->tenant->companyId())
            ->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))
            ->join('patients as pt', fn ($j) => $j->on('pt.id', '=', 'c.patient_id')->on('pt.company_id', '=', 'c.company_id'))
            ->when($this->tenant->branchId(), fn ($q, $b) => $q->where('c.branch_id', $b))
            ->when($request->query('status'), fn ($q, $s) => $q->whereIn('c.status', explode(',', $s)))
            ->when($request->query('exact'), fn ($q, $s) => $q->where('c.status', (string) $s))
            ->when($request->query('insurer_id'), fn ($q, $s) => $q->where('c.insurer_id', $s))
            ->when($request->query('from'), fn ($q, $s) => $q->where('c.service_date', '>=', $s))->when($request->query('to'), fn ($q, $s) => $q->where('c.service_date', '<=', $s))
            ->when($request->boolean('open'), fn ($q) => $q->where('c.outstanding', '>', 0)->where('c.status', '<>', 'cancelled'))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('c.claim_no', 'ilike', "%{$s}%")->orWhere('pt.name', 'ilike', "%{$s}%")->orWhere('pt.mrn', 'ilike', "%{$s}%")->orWhere('c.insurer_claim_ref', 'ilike', "%{$s}%")))
            ->orderByDesc('c.created_at')
            ->select(['c.id', 'c.claim_no', 'c.status', 'c.service_date', 'c.submit_by', 'c.billed_amount', 'c.approved_amount', 'c.paid_amount', 'c.written_off_amount', 'c.outstanding', 'i.name as insurer', 'c.insurer_id', 'pt.name as patient', 'pt.mrn']);

        $insurers = DB::table('insurers')->where('company_id', $this->tenant->companyId())->orderBy('name')->get(['id', 'name']);

        return $this->page($request, 'Insurance/Claims/Index', ['claims' => $q->paginate($this->perPage($request))->withQueryString(), 'filters' => $request->query(), 'insurers' => $insurers, 'statuses' => array_keys(ClaimService::TRANSITIONS)]);
    }

    public function show(Request $request, string $claim): Response|JsonResponse
    {
        $c = Claim::query()->findOrFail($claim);
        $co = $this->tenant->companyId();

        $head = DB::table('claims as c')
            ->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))
            ->join('patients as pt', fn ($j) => $j->on('pt.id', '=', 'c.patient_id')->on('pt.company_id', '=', 'c.company_id'))
            ->join('patient_coverages as pc', fn ($j) => $j->on('pc.id', '=', 'c.patient_coverage_id')->on('pc.company_id', '=', 'c.company_id'))
            ->join('insurance_policies as pol', fn ($j) => $j->on('pol.id', '=', 'pc.policy_id')->on('pol.company_id', '=', 'pc.company_id'))
            ->join('order_coverages as oc', fn ($j) => $j->on('oc.id', '=', 'c.order_coverage_id')->on('oc.company_id', '=', 'c.company_id'))
            ->join('orders as o', fn ($j) => $j->on('o.id', '=', 'oc.order_id')->on('o.company_id', '=', 'oc.company_id'))
            ->leftJoin('preauthorizations as pa', fn ($j) => $j->on('pa.id', '=', 'oc.preauth_id')->on('pa.company_id', '=', 'oc.company_id'))
            ->where('c.company_id', $co)->where('c.id', $c->id)
            ->first(['c.*', 'i.name as insurer', 'pt.name as patient', 'pt.mrn', 'pc.member_no', 'pol.policy_no', 'o.id as order_id', 'o.order_no', 'oc.copay_total', 'oc.patient_share', 'pa.preauth_no', 'pa.approval_code']);

        $lines = DB::table('claim_lines as cl')->join('order_coverage_lines as ocl', fn ($j) => $j->on('ocl.id', '=', 'cl.order_coverage_line_id')->on('ocl.company_id', '=', 'cl.company_id'))
            ->leftJoin('denial_reasons as d', fn ($j) => $j->on('d.id', '=', 'cl.denial_reason_id')->on('d.company_id', '=', 'cl.company_id'))->where('cl.company_id', $co)->where('cl.claim_id', $c->id)->orderBy('cl.description')
            ->get(['cl.id', 'cl.description', 'cl.billed_amount', 'cl.approved_amount', 'cl.rejected_amount', 'cl.note', 'd.code as reason_code', 'd.name as reason', 'ocl.preauth_status']);
        $events = DB::table('claim_events as e')->join('users as u', fn ($j) => $j->on('u.id', '=', 'e.actor_id')->on('u.company_id', '=', 'e.company_id'))->leftJoin('denial_reasons as d', fn ($j) => $j->on('d.id', '=', 'e.denial_reason_id')->on('d.company_id', '=', 'e.company_id'))
            ->where('e.company_id', $co)->where('e.claim_id', $c->id)->orderBy('e.created_at')->get(['e.event', 'e.from_status', 'e.to_status', 'e.note', 'e.created_at', 'u.name as by', 'd.code as reason_code']);
        $payments = DB::table('remittance_allocations as a')->join('insurer_remittances as r', fn ($j) => $j->on('r.id', '=', 'a.remittance_id')->on('r.company_id', '=', 'a.company_id'))->where('a.company_id', $co)->where('a.claim_id', $c->id)
            ->orderBy('r.received_on')->get(['r.remittance_no', 'r.reference', 'r.received_on', 'r.status', 'a.amount', 'a.shortfall_amount']);
        $writeOffs = DB::table('claim_write_offs as w')->join('users as u', fn ($j) => $j->on('u.id', '=', 'w.approved_by')->on('u.company_id', '=', 'w.company_id'))->where('w.company_id', $co)->where('w.claim_id', $c->id)->get(['w.kind', 'w.amount', 'w.reason', 'w.created_at', 'u.name as approved_by']);

        $next = array_values(array_diff(ClaimService::TRANSITIONS[$c->status] ?? [], ['draft']));

        return $this->page($request, 'Insurance/Claims/Show', [
            'claim' => $head, 'lines' => $lines, 'events' => $events, 'payments' => $payments, 'write_offs' => $writeOffs, 'next' => $next, 'reasons' => DB::table('denial_reasons')->where('company_id', $co)->where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'name', 'is_appealable']),
        ]);
    }

    // ---- actions. claims.create: ready/unready/cancel/close. claims.submit: the insurer's side. claims.write_off: write-off.

    public function ready(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['late_reason' => ['nullable', 'string', 'max:255'], 'duplicate_reason' => ['nullable', 'string', 'max:255']]);
        $c = $this->claims->ready($claim, $request->user(), $d['late_reason'] ?? null, $d['duplicate_reason'] ?? null);

        return $this->done($request, 'The claim is ready to send.', ['id' => $c->id, 'status' => $c->status]);
    }

    public function unready(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        return $this->done($request, 'Back to draft.', ['status' => $this->claims->unready($claim, $request->user())->status]);
    }

    public function cancel(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return $this->done($request, 'Claim cancelled.', ['status' => $this->claims->cancel($claim, $d['reason'], $request->user())->status]);
    }

    public function close(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        return $this->done($request, 'Claim closed.', ['status' => $this->claims->close($claim, $request->user())->status]);
    }

    public function acknowledge(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['insurer_claim_ref' => ['nullable', 'string', 'max:80']]);

        return $this->done($request, 'Acknowledged.', ['status' => $this->claims->acknowledge($claim, $request->user(), $d['insurer_claim_ref'] ?? null)->status]);
    }

    public function review(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        return $this->done($request, 'Marked as under review.', ['status' => $this->claims->review($claim, $request->user())->status]);
    }

    public function decide(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'decision' => ['required', 'in:approved,partially_approved,rejected'], 'denial_reason_id' => ['nullable', 'uuid'], 'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['nullable', 'array'], 'lines.*.approved_amount' => ['nullable', 'numeric', 'min:0'], 'lines.*.denial_reason_id' => ['nullable', 'uuid'], 'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);
        $c = $this->claims->adjudicate($claim, $d['decision'], $d['lines'] ?? [], $d['denial_reason_id'] ?? null, $d['note'] ?? null, $request->user());

        return $this->done($request, 'Decision recorded.', ['status' => $c->status]);
    }

    public function appeal(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'denial_reason_id' => ['nullable', 'uuid']]);

        return $this->done($request, 'Appeal recorded.', ['status' => $this->claims->appeal($claim, $d['reason'], $d['denial_reason_id'] ?? null, $request->user())->status]);
    }

    public function resubmit(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500'], 'denial_reason_id' => ['nullable', 'uuid']]);

        return $this->done($request, 'Resubmission recorded.', ['status' => $this->claims->resubmit($claim, $d['note'], $d['denial_reason_id'] ?? null, $request->user())->status]);
    }

    public function writeOff(Request $request, string $claim): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['kind' => ['required', 'in:contractual,short_pay,bad_debt'], 'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'reason' => ['required', 'string', 'min:3', 'max:255'], 'denial_reason_id' => ['nullable', 'uuid']]);
        $w = $this->remittances->writeOff($claim, $d['kind'], $d['amount'], $d['reason'], $d['denial_reason_id'] ?? null, $request->user());

        return $this->done($request, 'Written off.', ['id' => $w->id], 201);
    }
}
