<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Models\Insurance\Preauthorization;
use App\Services\Insurance\PreauthService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

class PreauthController extends LabController
{
    public function __construct(private readonly PreauthService $preauths, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->preauths->expireDue();
        $q = DB::table('preauthorizations as p')
            ->join('patient_coverages as pc', fn ($j) => $j->on('pc.id', '=', 'p.patient_coverage_id')->on('pc.company_id', '=', 'p.company_id'))
            ->join('patients as pt', fn ($j) => $j->on('pt.id', '=', 'pc.patient_id')->on('pt.company_id', '=', 'pc.company_id'))
            ->join('insurance_policies as pol', fn ($j) => $j->on('pol.id', '=', 'pc.policy_id')->on('pol.company_id', '=', 'pc.company_id'))
            ->join('insurance_plans as pl', fn ($j) => $j->on('pl.id', '=', 'pol.plan_id')->on('pl.company_id', '=', 'pol.company_id'))
            ->join('insurer_panels as pn', fn ($j) => $j->on('pn.id', '=', 'pl.panel_id')->on('pn.company_id', '=', 'pl.company_id'))
            ->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'pn.insurer_id')->on('i.company_id', '=', 'pn.company_id'))
            ->when($request->query('status'), fn ($q, $s) => $q->where('p.status', $s))
            ->when($request->query('patient_coverage_id'), fn ($q, $s) => $q->where('p.patient_coverage_id', $s))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('p.preauth_no', 'ilike', "%{$s}%")->orWhere('pt.name', 'ilike', "%{$s}%")->orWhere('p.approval_code', 'ilike', "%{$s}%")))
            ->orderByDesc('p.requested_at')
            ->select(['p.id', 'p.preauth_no', 'p.status', 'p.requested_at', 'p.estimated_amount', 'p.approved_amount', 'p.approval_code', 'p.valid_until', 'p.patient_coverage_id', 'pt.name as patient', 'pt.mrn', 'pc.member_no', 'i.name as insurer']);
        // branch-level rows: the current branch only
        $this->tenant->branchId() !== null && $q->where('p.branch_id', $this->tenant->branchId());
        $q->where('p.company_id', $this->tenant->companyId());

        return $this->page($request, 'Insurance/Preauth/Index', ['preauths' => $q->paginate($this->perPage($request))->withQueryString(), 'filters' => $request->query()]);
    }

    public function show(Request $request, string $preauth): JsonResponse
    {
        $p = Preauthorization::query()->findOrFail($preauth);

        return response()->json(['data' => $p->toArray() + ['items' => DB::table('preauthorization_items')->where('company_id', $p->company_id)->where('preauth_id', $p->id)->get()]]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'patient_coverage_id' => ['required', 'uuid'], 'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*.type' => ['required', 'in:test,package'], 'items.*.id' => ['required', 'uuid'],
            'estimated_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $p = $this->preauths->request($d, $request->user());

        return $this->done($request, "Pre-authorisation {$p->preauth_no} requested.", ['id' => $p->id, 'preauth_no' => $p->preauth_no], 201);
    }

    public function decide(Request $request, string $preauth): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'decision' => ['required', 'in:approved,rejected'], 'approval_code' => ['nullable', 'string', 'max:60'], 'approved_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'valid_until' => ['nullable', 'date'],
            'items' => ['nullable', 'array'], 'items.*' => ['in:approved,rejected'], 'note' => ['nullable', 'string', 'max:500'], 'insurer_reference' => ['nullable', 'string', 'max:100'],
        ]);
        $p = $this->preauths->decide($preauth, $d, $request->user());

        return $this->done($request, 'Decision recorded.', ['id' => $p->id, 'status' => $p->status]);
    }

    public function cancel(Request $request, string $preauth): JsonResponse|RedirectResponse
    {
        $p = $this->preauths->cancel($preauth, $request->user());

        return $this->done($request, 'Cancelled.', ['id' => $p->id, 'status' => $p->status]);
    }
}
