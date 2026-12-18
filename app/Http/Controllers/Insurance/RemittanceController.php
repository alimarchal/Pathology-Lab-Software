<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Services\Insurance\RemittanceService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

class RemittanceController extends LabController
{
    public function __construct(private readonly RemittanceService $remittances, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): Response|JsonResponse
    {
        $co = $this->tenant->companyId();
        $q = DB::table('insurer_remittances as r')->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'r.insurer_id')->on('i.company_id', '=', 'r.company_id'))->where('r.company_id', $co)
            ->when($this->tenant->branchId(), fn ($q, $b) => $q->where('r.branch_id', $b))->when($request->query('insurer_id'), fn ($q, $s) => $q->where('r.insurer_id', $s))
            ->orderByDesc('r.received_on')->orderByDesc('r.created_at')->select(['r.id', 'r.remittance_no', 'r.received_on', 'r.method', 'r.reference', 'r.amount', 'r.allocated_amount', 'r.unapplied_amount', 'r.status', 'i.name as insurer', 'r.insurer_id']);

        return $this->page($request, 'Insurance/Remittances/Index', [
            'remittances' => $q->paginate($this->perPage($request))->withQueryString(), 'filters' => $request->query(),
            'insurers' => DB::table('insurers')->where('company_id', $co)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'bank_accounts' => DB::table('accounting_bank_accounts')->where('company_id', $co)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Open claims of an insurer, oldest first: what a payment advice can be applied to. */
    public function openClaims(Request $request, string $insurer): JsonResponse
    {
        $rows = DB::table('claims as c')->join('patients as pt', fn ($j) => $j->on('pt.id', '=', 'c.patient_id')->on('pt.company_id', '=', 'c.company_id'))->where('c.company_id', $this->tenant->companyId())->where('c.insurer_id', $insurer)
            ->whereIn('c.status', ['submitted', 'acknowledged', 'under_review', 'approved', 'partially_approved', 'rejected', 'appealed', 'resubmitted', 'partially_paid', 'paid'])->where('c.outstanding', '>', 0)
            ->when($this->tenant->branchId(), fn ($q, $b) => $q->where('c.branch_id', $b))
            ->orderBy('c.service_date')->orderBy('c.claim_no')->limit(300)->get(['c.id', 'c.claim_no', 'c.service_date', 'c.status', 'c.billed_amount', 'c.approved_amount', 'c.outstanding', 'pt.name as patient']);

        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, string $remittance): JsonResponse
    {
        $co = $this->tenant->companyId();
        $r = DB::table('insurer_remittances')->where('company_id', $co)->where('id', $remittance)->first() ?? abort(404);
        $lines = DB::table('remittance_allocations as a')->join('claims as c', fn ($j) => $j->on('c.id', '=', 'a.claim_id')->on('c.company_id', '=', 'a.company_id'))->where('a.company_id', $co)->where('a.remittance_id', $remittance)->get(['c.claim_no', 'a.amount', 'a.shortfall_amount']);

        return response()->json(['data' => ['remittance' => $r, 'allocations' => $lines]]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'insurer_id' => ['required', 'uuid'], 'received_on' => ['required', 'date', 'before_or_equal:tomorrow'], 'method' => ['nullable', 'in:bank_transfer,cheque,online'], 'bank_account_id' => ['nullable', 'uuid'],
            'reference' => ['required', 'string', 'max:100'], 'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'], 'notes' => ['nullable', 'string', 'max:1000'],
            'allocations' => ['nullable', 'array', 'max:300'], 'allocations.*.claim_id' => ['required', 'uuid'], 'allocations.*.amount' => ['required', 'numeric', 'gt:0'], 'allocations.*.shortfall' => ['nullable', 'numeric', 'min:0'], 'allocations.*.denial_reason_id' => ['nullable', 'uuid'],
        ]);
        $r = $this->remittances->post($d, $request->user());

        return $this->done($request, "Payment {$r->remittance_no} recorded.", ['id' => $r->id, 'remittance_no' => $r->remittance_no, 'unapplied' => $r->unapplied_amount], 201);
    }

    public function apply(Request $request, string $remittance): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['allocations' => ['required', 'array', 'min:1', 'max:300'], 'allocations.*.claim_id' => ['required', 'uuid'], 'allocations.*.amount' => ['required', 'numeric', 'gt:0'], 'allocations.*.shortfall' => ['nullable', 'numeric', 'min:0'], 'allocations.*.denial_reason_id' => ['nullable', 'uuid']]);
        $r = $this->remittances->apply($remittance, $d['allocations'], $request->user());

        return $this->done($request, 'Applied to the claims.', ['unapplied' => $r->unapplied_amount]);
    }

    public function void(Request $request, string $remittance): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return $this->done($request, 'Payment cancelled.', ['status' => $this->remittances->void($remittance, $d['reason'], $request->user())->status]);
    }
}
