<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Models\Insurance\ClaimSubmission;
use App\Services\Insurance\SubmissionService;
use App\Services\Reports\Print\ClaimBundlePrinter;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

class SubmissionController extends LabController
{
    public function __construct(private readonly SubmissionService $submissions, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): Response|JsonResponse
    {
        $co = $this->tenant->companyId();
        $q = DB::table('claim_submissions as s')->join('insurers as i', fn ($j) => $j->on('i.id', '=', 's.insurer_id')->on('i.company_id', '=', 's.company_id'))->where('s.company_id', $co)
            ->when($this->tenant->branchId(), fn ($q, $b) => $q->where('s.branch_id', $b))->when($request->query('status'), fn ($q, $s) => $q->where('s.status', $s))->when($request->query('insurer_id'), fn ($q, $s) => $q->where('s.insurer_id', $s))
            ->orderByDesc('s.created_at')->select(['s.id', 's.submission_no', 's.status', 's.period_from', 's.period_to', 's.claim_count', 's.total_amount', 's.submitted_at', 's.method', 's.reference', 'i.name as insurer']);

        $ready = DB::table('claims as c')->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))->where('c.company_id', $co)->where('c.status', 'ready')
            ->when($this->tenant->branchId(), fn ($q, $b) => $q->where('c.branch_id', $b))->groupBy('i.id', 'i.name')->orderBy('i.name')->selectRaw('i.id AS insurer_id, i.name AS insurer, COUNT(*) AS claims, SUM(c.billed_amount) AS amount')->get();

        return $this->page($request, 'Insurance/Submissions/Index', ['submissions' => $q->paginate($this->perPage($request))->withQueryString(), 'ready' => $ready, 'filters' => $request->query()]);
    }

    public function show(Request $request, string $submission): JsonResponse
    {
        $b = $this->submissions->bundle($submission);

        return response()->json(['data' => ['submission' => $b['submission'], 'claims' => $b['claims']]]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['insurer_id' => ['required', 'uuid'], 'claim_ids' => ['nullable', 'array', 'max:500'], 'claim_ids.*' => ['uuid'], 'period_from' => ['nullable', 'date'], 'period_to' => ['nullable', 'date', 'after_or_equal:period_from'], 'cover_note' => ['nullable', 'string', 'max:2000']]);
        $s = $this->submissions->create($d, $request->user());

        return $this->done($request, "Batch {$s->submission_no} created.", ['id' => $s->id, 'submission_no' => $s->submission_no, 'claim_count' => $s->claim_count], 201);
    }

    public function send(Request $request, string $submission): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['method' => ['required', 'in:email,portal,courier,hand'], 'reference' => ['nullable', 'string', 'max:100']]);
        $s = $this->submissions->markSent($submission, $d['method'], $d['reference'] ?? null, $request->user());

        return $this->done($request, "Batch {$s->submission_no} marked as sent.", ['status' => $s->status]);
    }

    public function cancel(Request $request, string $submission): JsonResponse|RedirectResponse
    {
        return $this->done($request, 'Batch cancelled.', ['status' => $this->submissions->cancel($submission)->status]);
    }

    public function pdf(string $submission, ClaimBundlePrinter $printer): HttpResponse
    {
        $b = $this->submissions->bundle($submission);
        $out = $printer->render($b);

        return response($out['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$b['submission']->submission_no.'.pdf"']);
    }

    public function csv(string $submission): HttpResponse
    {
        ClaimSubmission::query()->findOrFail($submission);
        $no = DB::table('claim_submissions')->forCompany()->where('id', $submission)->value('submission_no');

        return response($this->submissions->csv($submission), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$no.'.csv"']);
    }
}
