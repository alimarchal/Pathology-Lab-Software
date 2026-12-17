<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\AnalyzerTestMap;
use App\Models\Catalog\TestParameter;
use App\Models\Inventory\Instrument;
use App\Models\Inventory\MaintenanceLog;
use App\Models\Result\AnalyzerMessage;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Instruments & analyzers: CRUD, HMAC key rotation (secret shown once), channel-code mapping, message log, maintenance log. */
class InstrumentController extends AdminController
{
    private function scoped()
    {
        return Instrument::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds());
    }

    public function index(Request $request): JsonResponse
    {
        $page = QueryBuilder::for($this->scoped()->with(['department:id,name', 'branch:id,name'])->withCount('analyzerTestMaps'))
            ->allowedFilters(AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::exact('status'), AllowedFilter::exact('interface_type'), AllowedFilter::exact('department_id'),
                AllowedFilter::exact('branch_id'), AllowedFilter::exact('is_active'),
                AllowedFilter::callback('calibration_due', fn ($q, $v) => $q->whereNotNull('calibration_due_on')->where('calibration_due_on', '<=', now()->addDays((int) $v)->toDateString())),
                AllowedFilter::callback('connected', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('api_key_id') : $q->whereNull('api_key_id')))
            ->allowedSorts('name', 'code', 'status', 'calibration_due_on', 'last_message_at')->defaultSort('name')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (Instrument $i) => $this->row($i));

        return response()->json($page);
    }

    public function show(string $instrument): JsonResponse
    {
        $i = $this->scoped()->with(['department:id,name', 'branch:id,name'])->withCount('analyzerTestMaps')->findOrFail($instrument);
        $maps = AnalyzerTestMap::query()->where('instrument_id', $i->id)->join('test_parameters as tp', 'tp.id', '=', 'analyzer_test_maps.parameter_id')->join('tests as t', 't.id', '=', 'tp.test_id')
            ->orderBy('analyzer_test_maps.analyzer_code')->get(['analyzer_test_maps.id', 'analyzer_test_maps.analyzer_code', 'analyzer_test_maps.multiplier', 'analyzer_test_maps.is_active', 'analyzer_test_maps.parameter_id', 'tp.name as parameter_name', 'tp.code as parameter_code', 't.name as test_name']);

        return response()->json(['data' => $this->row($i) + ['manufacturer' => $i->manufacturer, 'model' => $i->model, 'serial_no' => $i->serial_no, 'installed_on' => $i->installed_on?->toDateString(),
            'maps' => $maps->map(fn ($m) => ['id' => $m->id, 'analyzer_code' => $m->analyzer_code, 'multiplier' => rtrim(rtrim(number_format((float) $m->multiplier, 6, '.', ''), '0'), '.'), 'is_active' => (bool) $m->is_active, 'parameter_id' => $m->parameter_id,
                'parameter' => $m->parameter_name, 'parameter_code' => $m->parameter_code, 'test' => $m->test_name])->values()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules(null) + ['branch_id' => ['required', 'uuid', Rule::exists('branches', 'id')->where('company_id', $this->companyId())]]);
        $d['code'] = strtoupper($d['code']);

        try {
            $i = DB::transaction(fn () => app(CurrentTenant::class)->runAs($this->companyId(), $d['branch_id'], fn () => Instrument::query()->create($d)));
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Instrument added.', ['id' => $i->id], 201);
    }

    public function update(Request $request, string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);
        $d = $request->validate($this->rules($i));
        if (isset($d['code'])) {
            $d['code'] = strtoupper($d['code']);
        }

        try {
            DB::transaction(fn () => $i->fill($d)->save());
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Instrument saved.', ['id' => $i->id]);
    }

    public function destroy(string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);

        if (DB::table('results')->where('instrument_id', $i->id)->exists() || DB::table('analyzer_messages')->where('instrument_id', $i->id)->exists()) {
            return response()->json(['message' => 'This instrument has produced results. Mark it retired instead of deleting.', 'reason' => 'in_use'], 409);
        }

        $i->forceFill(['api_key_id' => null, 'api_secret' => null])->save();
        $i->delete();

        return $this->ok('Instrument deleted.');
    }

    /** New HMAC credentials. The secret is returned ONCE here and stored only encrypted; the old key stops working immediately. */
    public function rotateKey(string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);
        $keyId = 'ik_'.Str::lower(Str::random(16));
        $secret = Str::random(48);

        $i->forceFill(['api_key_id' => $keyId, 'api_secret' => $secret, 'api_key_rotated_at' => now()])->save();
        $this->auditAction('instrument_key_rotated', 'instrument', $i->id, $i->branch_id);

        return response()->json(['message' => 'New key created. Copy the secret now: it cannot be shown again.', 'data' => ['api_key_id' => $keyId, 'api_secret' => $secret, 'shown_once' => true]])->header('Cache-Control', 'no-store');
    }

    public function revokeKey(string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);
        $i->forceFill(['api_key_id' => null, 'api_secret' => null, 'api_key_rotated_at' => now()])->save();
        $this->auditAction('instrument_key_revoked', 'instrument', $i->id, $i->branch_id);

        return $this->ok('Key revoked. The instrument can no longer send results.');
    }

    // ---- analyzer channel mapping -------------------------------------------------------------------------------------------------------

    public function storeMap(Request $request, string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);
        $d = $request->validate([
            'parameter_id' => ['required', 'uuid', Rule::exists('test_parameters', 'id')->where('company_id', $this->companyId())->where('kind', 'parameter')->whereNull('deleted_at')],
            'analyzer_code' => ['required', 'string', 'max:40'], 'multiplier' => ['sometimes', 'numeric', 'not_in:0', 'between:-1000000,1000000'], 'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $m = DB::transaction(fn () => AnalyzerTestMap::query()->create($d + ['instrument_id' => $i->id]));
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, 'analyzer_code');
        }
        $this->audit($m, 'created', null, $d);

        return $this->ok('Mapping added.', ['id' => $m->id], 201);
    }

    public function updateMap(Request $request, string $map): JsonResponse
    {
        $m = AnalyzerTestMap::query()->whereIn('instrument_id', $this->scoped()->select('instruments.id'))->findOrFail($map);
        $d = $request->validate(['analyzer_code' => ['sometimes', 'string', 'max:40'], 'multiplier' => ['sometimes', 'numeric', 'not_in:0', 'between:-1000000,1000000'], 'is_active' => ['sometimes', 'boolean']]);

        try {
            DB::transaction(fn () => $m->fill($d)->save());
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, 'analyzer_code');
        }
        $this->audit($m, 'updated', null, $d);

        return $this->ok('Mapping saved.');
    }

    public function destroyMap(string $map): JsonResponse
    {
        $m = AnalyzerTestMap::query()->whereIn('instrument_id', $this->scoped()->select('instruments.id'))->findOrFail($map);
        $m->delete();
        $this->audit($m, 'deleted', ['analyzer_code' => $m->analyzer_code]);

        return $this->ok('Mapping removed.');
    }

    /** Parameter picker for the mapping screen: "HB - Hemoglobin (CBC)". */
    public function parameterSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        abort_if(mb_strlen($q) < 2, 422, 'Type at least 2 characters.');

        $rows = TestParameter::query()->where('test_parameters.kind', 'parameter')->join('tests as t', 't.id', '=', 'test_parameters.test_id')->whereNull('t.deleted_at')
            ->where(fn ($w) => $w->where('test_parameters.name', 'ilike', "%{$q}%")->orWhere('test_parameters.code', 'ilike', "%{$q}%")->orWhere('t.name', 'ilike', "%{$q}%"))
            ->orderBy('t.name')->limit(25)->get(['test_parameters.id', 'test_parameters.code', 'test_parameters.name', 't.name as test_name', 't.code as test_code']);

        return response()->json(['data' => $rows->map(fn ($r) => ['id' => $r->id, 'name' => "{$r->code} - {$r->name} ({$r->test_name})"])->values()]);
    }

    // ---- message log -----------------------------------------------------------------------------------------------------------------------

    public function messages(Request $request): JsonResponse
    {
        $page = QueryBuilder::for(AnalyzerMessage::allBranches()->whereIn('analyzer_messages.branch_id', app(CurrentTenant::class)->accessibleBranchIds())->with('instrument:id,name,code'))
            ->allowedFilters(AllowedFilter::exact('instrument_id'), AllowedFilter::exact('status'), AllowedFilter::exact('protocol'), AllowedFilter::partial('sample_barcode'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('received_at', '>=', $v)), AllowedFilter::callback('to', fn ($q, $v) => $q->where('received_at', '<', Carbon::parse($v)->addDay()->startOfDay())))
            ->allowedSorts('received_at', 'status')->defaultSort('-received_at')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (AnalyzerMessage $m) => [
            'id' => $m->id, 'instrument' => $m->instrument?->name, 'instrument_id' => $m->instrument_id, 'protocol' => $m->protocol, 'status' => $m->status, 'sample_barcode' => $m->sample_barcode,
            'run_id' => $m->run_id, 'results_created' => $m->results_created, 'results_queued' => $m->results_queued, 'error' => $m->error, 'received_at' => $m->received_at?->toIso8601String(),
        ]);

        return response()->json($page);
    }

    // ---- maintenance ---------------------------------------------------------------------------------------------------------------------------

    public function maintenance(string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);

        return response()->json(['data' => MaintenanceLog::query()->where('instrument_id', $i->id)->orderByDesc('performed_on')->limit(100)->get()
            ->map(fn ($l) => ['id' => $l->id, 'kind' => $l->kind, 'performed_on' => $l->performed_on->toDateString(), 'vendor' => $l->vendor, 'description' => $l->description, 'cost' => (string) $l->cost,
                'downtime_hours' => (string) $l->downtime_hours, 'next_due_on' => $l->next_due_on?->toDateString()])->values()]);
    }

    public function storeMaintenance(Request $request, string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);
        $d = $request->validate([
            'kind' => ['required', 'in:preventive,corrective,calibration,verification'], 'performed_on' => ['required', 'date', 'before_or_equal:today'], 'vendor' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'], 'cost' => ['sometimes', 'numeric', 'min:0', 'max:99999999'], 'downtime_hours' => ['sometimes', 'numeric', 'min:0', 'max:9999'],
            'next_due_on' => ['nullable', 'date', 'after_or_equal:performed_on'],
        ]);

        $log = DB::transaction(function () use ($i, $d, $request) {
            $log = MaintenanceLog::query()->create($d + ['instrument_id' => $i->id, 'performed_by' => $request->user()->id]);
            if ($d['kind'] === 'calibration' && ! empty($d['next_due_on'])) {
                $i->forceFill(['calibration_due_on' => $d['next_due_on']])->save();
            }

            return $log;
        });
        $this->audit($log, 'created', null, $d);

        return $this->ok('Maintenance logged.', ['id' => $log->id], 201);
    }

    /** @return array<string, mixed> */
    private function rules(?Instrument $i): array
    {
        $req = $i ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9_.\/-]+$/'], 'name' => [$req, 'string', 'max:150'],
            'department_id' => ['nullable', 'uuid', Rule::exists('departments', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'manufacturer' => ['nullable', 'string', 'max:120'], 'model' => ['nullable', 'string', 'max:120'], 'serial_no' => ['nullable', 'string', 'max:80'],
            'status' => ['sometimes', 'in:active,maintenance,retired'], 'interface_type' => ['sometimes', 'in:none,hl7,astm,file'],
            'installed_on' => ['nullable', 'date'], 'calibration_due_on' => ['nullable', 'date'], 'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function row(Instrument $i): array
    {
        return [
            'id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'branch_id' => $i->branch_id, 'branch' => $i->branch?->name, 'department_id' => $i->department_id, 'department' => $i->department?->name,
            'status' => $i->status, 'interface_type' => $i->interface_type, 'is_active' => $i->is_active, 'calibration_due_on' => $i->calibration_due_on?->toDateString(),
            'has_key' => $i->api_key_id !== null, 'api_key_id' => $i->api_key_id, 'api_key_rotated_at' => $i->api_key_rotated_at,
            'last_message_at' => $i->last_message_at?->toIso8601String(), 'maps_count' => $i->analyzer_test_maps_count ?? null,
        ];
    }
}
