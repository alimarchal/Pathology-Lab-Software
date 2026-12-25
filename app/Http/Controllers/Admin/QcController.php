<?php

namespace App\Http\Controllers\Admin;

use App\Models\Inventory\Instrument;
use App\Models\Quality\QcMaterial;
use App\Models\Quality\QcRun;
use App\Models\Quality\QcTarget;
use App\Services\Admin\QcService;
use App\Support\Lab\LabDay;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** QC: target mean/SD per lot + parameter, runs with Westgard flags, review with corrective action, Levey-Jennings chart data. */
class QcController extends AdminController
{
    public function __construct(private readonly QcService $qc) {}

    public function targets(string $material): JsonResponse
    {
        $m = QcMaterial::query()->findOrFail($material);
        $rows = QcTarget::query()->where('material_id', $m->id)->join('test_parameters as tp', 'tp.id', '=', 'qc_targets.parameter_id')->leftJoin('instruments as i', 'i.id', '=', 'qc_targets.instrument_id')
            ->orderBy('tp.name')->get(['qc_targets.id', 'qc_targets.parameter_id', 'qc_targets.instrument_id', 'qc_targets.mean', 'qc_targets.sd', 'tp.name as parameter', 'tp.code', 'i.name as instrument']);

        return response()->json(['data' => $rows->map(fn ($r) => ['id' => $r->id, 'parameter_id' => $r->parameter_id, 'parameter' => $r->parameter, 'code' => $r->code, 'instrument_id' => $r->instrument_id,
            'instrument' => $r->instrument, 'mean' => $this->n($r->mean), 'sd' => $this->n($r->sd)])->values()]);
    }

    public function saveTarget(Request $request, string $material): JsonResponse
    {
        $m = QcMaterial::query()->findOrFail($material);
        $d = $request->validate([
            'parameter_id' => ['required', 'uuid', Rule::exists('test_parameters', 'id')->where('company_id', $this->companyId())->where('kind', 'parameter')->whereNull('deleted_at')],
            'instrument_id' => ['nullable', 'uuid', Rule::exists('instruments', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'mean' => ['required', 'numeric', 'between:-1000000000,1000000000'], 'sd' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
        ]);

        try {
            $t = QcTarget::query()->where('material_id', $m->id)->where('parameter_id', $d['parameter_id'])->when($d['instrument_id'] ?? null, fn ($q, $i) => $q->where('instrument_id', $i), fn ($q) => $q->whereNull('instrument_id'))->first();
            DB::transaction(fn () => $t ? $t->fill(['mean' => $d['mean'], 'sd' => $d['sd']])->save() : QcTarget::query()->create($d + ['material_id' => $m->id]));
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, 'parameter_id');
        }
        $this->auditAction('qc_target_saved', 'qc_material', $m->id, null, ['parameter_id' => $d['parameter_id'], 'mean' => $d['mean'], 'sd' => $d['sd']]);

        return $this->ok('Target saved.', [], 201);
    }

    public function destroyTarget(string $target): JsonResponse
    {
        QcTarget::query()->findOrFail($target)->delete();

        return $this->ok('Target removed.');
    }

    public function runs(Request $request): JsonResponse
    {
        $q = QcRun::allBranches()->whereIn('qc_runs.branch_id', app(CurrentTenant::class)->accessibleBranchIds())->with(['material:id,name,lot_no,level', 'instrument:id,name', 'performedBy:id,name', 'reviewedBy:id,name'])->withCount('qcResults');

        $page = QueryBuilder::for($q)
            ->allowedFilters(AllowedFilter::exact('material_id'), AllowedFilter::exact('instrument_id'), AllowedFilter::exact('status'), AllowedFilter::exact('branch_id'),
                AllowedFilter::callback('unreviewed', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNull('reviewed_at')->whereIn('status', ['warning', 'fail']) : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('run_at', '>=', LabDay::start($v))), AllowedFilter::callback('to', fn ($q, $v) => $q->where('run_at', '<', LabDay::after($v))))
            ->allowedSorts('run_at', 'status')->defaultSort('-run_at')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (QcRun $r) => $this->run($r) + ['results_count' => $r->qc_results_count]);

        return response()->json($page);
    }

    public function showRun(string $run): JsonResponse
    {
        $r = QcRun::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->with(['material:id,name,lot_no,level', 'instrument:id,name', 'performedBy:id,name', 'reviewedBy:id,name'])->findOrFail($run);
        $results = DB::table('qc_results as r')->join('test_parameters as tp', 'tp.id', '=', 'r.parameter_id')->where('r.qc_run_id', $r->id)->orderBy('tp.name')
            ->get(['r.id', 'tp.name as parameter', 'tp.code', 'r.value', 'r.target_mean', 'r.target_sd', 'r.z_score', 'r.westgard_rule', 'r.status']);

        return response()->json(['data' => $this->run($r) + ['corrective_action' => $r->corrective_action, 'results' => $results->map(fn ($x) => ['id' => $x->id, 'parameter' => $x->parameter, 'code' => $x->code, 'value' => $this->n($x->value),
            'mean' => $this->n($x->target_mean), 'sd' => $this->n($x->target_sd), 'z' => (float) $x->z_score, 'rule' => $x->westgard_rule, 'status' => $x->status])->values()]]);
    }

    public function storeRun(Request $request): JsonResponse
    {
        abort_if(app(CurrentTenant::class)->branchId() === null, 422, 'Pick a branch first (branch switcher), then record a QC run.');
        $d = $request->validate([
            'material_id' => ['required', 'uuid', Rule::exists('qc_materials', 'id')->where('company_id', $this->companyId())], 'instrument_id' => ['nullable', 'uuid'],
            'run_at' => ['nullable', 'date', 'before_or_equal:now'],
            'results' => ['required', 'array', 'min:1', 'max:60'], 'results.*.parameter_id' => ['required', 'uuid', 'distinct'], 'results.*.value' => ['required', 'numeric', 'between:-1000000000,1000000000'],
        ]);

        $material = QcMaterial::query()->findOrFail($d['material_id']);
        if ($material->expiry_date !== null && $material->expiry_date->isPast() && ! $material->expiry_date->isToday()) {
            throw ValidationException::withMessages(['material_id' => ['This control lot has expired.']]);
        }
        if (! empty($d['instrument_id'])) {
            Instrument::query()->findOrFail($d['instrument_id']);
        }

        $run = $this->qc->record($material, $d['instrument_id'] ?? null, $d['results'], $request->user(), $d['run_at'] ?? null);

        return $this->ok($run->status === 'fail' ? 'QC run FAILED. Do not release patient results for these parameters until corrective action is documented.' : 'QC run recorded.', ['id' => $run->id, 'status' => $run->status], 201);
    }

    public function review(Request $request, string $run): JsonResponse
    {
        $r = QcRun::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->findOrFail($run);
        $d = $request->validate(['corrective_action' => [in_array($r->status, ['warning', 'fail'], true) ? 'required' : 'nullable', 'string', 'min:5', 'max:2000']]);

        $r->forceFill(['reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'corrective_action' => $d['corrective_action'] ?? null])->save();
        $this->auditAction('qc_run_reviewed', 'qc_run', $r->id, $r->branch_id, ['status' => $r->status]);

        return $this->ok('QC run reviewed.');
    }

    /** Levey-Jennings data: target lines (+/- 1,2,3 SD) and the points with Westgard flags. */
    public function chart(Request $request): JsonResponse
    {
        $d = $request->validate(['material_id' => ['required', 'uuid'], 'parameter_id' => ['required', 'uuid'], 'instrument_id' => ['nullable', 'uuid'], 'days' => ['sometimes', 'integer', 'between:7,365']]);
        $material = QcMaterial::query()->findOrFail($d['material_id']);
        $ids = app(CurrentTenant::class)->accessibleBranchIds();

        $points = DB::table('qc_results as r')->join('qc_runs as q', 'q.id', '=', 'r.qc_run_id')->where('q.company_id', $this->companyId())->where('q.material_id', $material->id)->where('r.parameter_id', $d['parameter_id'])
            ->whereIn('q.branch_id', $ids)->when($d['instrument_id'] ?? null, fn ($w, $i) => $w->where('q.instrument_id', $i))
            ->where('q.run_at', '>=', now()->subDays((int) ($d['days'] ?? 30)))->orderBy('q.run_at')->limit(500)
            ->get(['q.id as run_id', 'q.run_at', 'r.value', 'r.z_score', 'r.status', 'r.westgard_rule', 'r.target_mean', 'r.target_sd']);

        $target = QcTarget::query()->where('material_id', $material->id)->where('parameter_id', $d['parameter_id'])->orderByRaw('instrument_id is null')->first();
        $mean = $target ? (float) $target->mean : (float) ($points->last()->target_mean ?? 0);
        $sd = $target ? (float) $target->sd : (float) ($points->last()->target_sd ?? 1);
        $stats = $points->count() > 1 ? ['n' => $points->count(), 'mean' => round($points->avg(fn ($p) => (float) $p->value), 4)] : ['n' => $points->count(), 'mean' => null];
        if ($points->count() > 1) {
            $m = $stats['mean'];
            $stats['sd'] = round(sqrt($points->sum(fn ($p) => ((float) $p->value - $m) ** 2) / ($points->count() - 1)), 4);
            $stats['cv_percent'] = $m != 0 ? round($stats['sd'] / abs($m) * 100, 2) : null;
        }

        return response()->json(['data' => ['material' => $material->name.' lot '.$material->lot_no, 'mean' => $mean, 'sd' => $sd, 'stats' => $stats,
            'points' => $points->map(fn ($p) => ['run_id' => $p->run_id, 'at' => Carbon::parse($p->run_at)->toIso8601String(), 'value' => (float) $p->value, 'z' => (float) $p->z_score, 'status' => $p->status, 'rule' => $p->westgard_rule])->values()]]);
    }

    /** Overview rows: latest run per material with its status (for the QC landing page). */
    public function summary(): JsonResponse
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds();
        $rows = DB::select(<<<'SQL'
SELECT m.id, m.name, m.lot_no, m.level, m.expiry_date, lr.id AS run_id, lr.run_at, lr.status, lr.reviewed_at,
       (SELECT count(*) FROM qc_targets t WHERE t.material_id = m.id) AS targets,
       (SELECT count(*) FROM qc_runs q WHERE q.material_id = m.id AND q.branch_id = ANY(?::uuid[]) AND q.run_at >= now() - interval '30 days') AS runs_30d
FROM qc_materials m
LEFT JOIN LATERAL (SELECT q.id, q.run_at, q.status, q.reviewed_at FROM qc_runs q WHERE q.material_id = m.id AND q.branch_id = ANY(?::uuid[]) ORDER BY q.run_at DESC LIMIT 1) lr ON true
WHERE m.company_id = ? AND m.is_active ORDER BY m.name, m.level
SQL, ['{'.implode(',', $ids).'}', '{'.implode(',', $ids).'}', $this->companyId()]);

        return response()->json(['data' => collect($rows)->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'lot_no' => $r->lot_no, 'level' => (int) $r->level, 'expiry_date' => $r->expiry_date, 'targets' => (int) $r->targets,
            'runs_30d' => (int) $r->runs_30d, 'last_run_id' => $r->run_id, 'last_run_at' => $r->run_at ? Carbon::parse($r->run_at)->toIso8601String() : null, 'last_status' => $r->status, 'needs_review' => $r->status !== null && in_array($r->status, ['warning', 'fail'], true) && $r->reviewed_at === null])->values()]);
    }

    /** @return array<string, mixed> */
    private function run(QcRun $r): array
    {
        return ['id' => $r->id, 'material_id' => $r->material_id, 'material' => $r->material ? "{$r->material->name} L{$r->material->level} ({$r->material->lot_no})" : null, 'instrument' => $r->instrument?->name,
            'run_at' => $r->run_at?->toIso8601String(), 'status' => $r->status, 'performed_by' => $r->performedBy?->name, 'reviewed_by' => $r->reviewedBy?->name, 'reviewed_at' => $r->reviewed_at?->toIso8601String()];
    }

    private function n(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.') ?: '0';
    }
}
