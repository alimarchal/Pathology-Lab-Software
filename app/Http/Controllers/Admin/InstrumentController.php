<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\AnalyzerProfile;
use App\Models\Catalog\AnalyzerProfileMap;
use App\Models\Catalog\AnalyzerTestMap;
use App\Models\Catalog\TestParameter;
use App\Models\Inventory\Instrument;
use App\Models\Inventory\MaintenanceLog;
use App\Models\Result\AnalyzerImage;
use App\Models\Result\AnalyzerMessage;
use App\Services\Analyzer\DropFolder;
use App\Services\Analyzer\ProfileService;
use App\Support\Analyzer\AnalyzerMode;
use App\Support\Analyzer\ProfileCatalog;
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

        $drop = in_array($i->interface_type, ['file'], true) || $i->image_kind !== null ? DropFolder::inbox($i) : null;

        return response()->json(['data' => $this->row($i) + ['drop_folder' => $drop, 'manufacturer' => $i->manufacturer, 'model' => $i->model, 'serial_no' => $i->serial_no, 'installed_on' => $i->installed_on?->toDateString(),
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

        $before = $i->analyzer_mode;
        if (array_key_exists('analyzer_mode', $d) && $d['analyzer_mode'] !== $before) {
            $d['analyzer_mode_changed_at'] = now();
        }
        try {
            DB::transaction(function () use ($i, $d, $before) {
                $i->fill($d)->save();
                if (array_key_exists('analyzer_mode', $d) && $d['analyzer_mode'] !== $before) {
                    $this->auditAction('instrument_mode_changed', 'instrument', $i->id, $i->branch_id, ['from' => $before ?? 'department default', 'to' => $d['analyzer_mode'] ?? 'department default']);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, str_contains($e->getMessage(), 'tcp_port') ? 'tcp_port' : 'code');
        }

        return $this->ok('Instrument saved.', ['id' => $i->id]);
    }

    public function destroy(string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);

        if (DB::table('results')->forCompany()->where('instrument_id', $i->id)->exists() || DB::table('analyzer_messages')->forCompany()->where('instrument_id', $i->id)->exists()) {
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

    // ---- department default mode (an instrument without its own mode follows its department) ---------------------------------------------------

    public function departmentModes(): JsonResponse
    {
        $rows = DB::table('departments')->where('company_id', $this->companyId())->whereNull('deleted_at')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'analyzer_mode']);

        return response()->json(['data' => $rows->map(fn ($d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'analyzer_mode' => $d->analyzer_mode])->values()]);
    }

    public function updateDepartmentMode(Request $request, string $department): JsonResponse
    {
        $d = $request->validate(['analyzer_mode' => ['required', Rule::in(AnalyzerMode::values())]]);
        $row = DB::table('departments')->where('company_id', $this->companyId())->whereNull('deleted_at')->where('id', $department)->first(['id', 'analyzer_mode']);
        abort_if($row === null, 404);
        if ($row->analyzer_mode !== $d['analyzer_mode']) {
            DB::table('departments')->forCompany()->where('id', $department)->update(['analyzer_mode' => $d['analyzer_mode'], 'updated_at' => now()]);
            $this->auditAction('department_analyzer_mode_changed', 'department', $department, null, ['from' => $row->analyzer_mode, 'to' => $d['analyzer_mode']]);
        }

        return $this->ok('Department default saved.');
    }

    // ---- tests whose machine pictures print on the report by default ---------------------------------------------------------------------------

    public function printDefaults(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $base = DB::table('tests as t')->join('departments as d', 'd.id', '=', 't.department_id')->where('t.company_id', $this->companyId())->whereNull('t.deleted_at')->where('t.kind', 'lab');
        $rows = $q === ''
            ? (clone $base)->where('t.print_analyzer_images', true)->orderBy('t.name')->limit(100)->get(['t.id', 't.code', 't.name', 'd.name as department', 't.print_analyzer_images'])
            : (clone $base)->where(fn ($w) => $w->where('t.name', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhere('t.code', 'ilike', addcslashes($q, '%_\\').'%'))->orderBy('t.name')->limit(15)->get(['t.id', 't.code', 't.name', 'd.name as department', 't.print_analyzer_images']);

        return response()->json(['data' => $rows->map(fn ($t) => ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'department' => $t->department, 'print' => (bool) $t->print_analyzer_images])->values()]);
    }

    public function setPrintDefault(Request $request, string $test): JsonResponse
    {
        $d = $request->validate(['print' => ['required', 'boolean']]);
        $affected = DB::table('tests')->where('company_id', $this->companyId())->whereNull('deleted_at')->where('id', $test)->update(['print_analyzer_images' => (bool) $d['print'], 'updated_at' => now()]);
        abort_if($affected === 0, 404);
        $this->auditAction('test_print_images_default', 'test', $test, null, ['print' => (bool) $d['print']]);

        return $this->ok('Saved.');
    }

    // ---- analyzer profiles (generic, editable families; addendum 27) ----------------------------------------------------------------------

    public function profiles(): JsonResponse
    {
        app(ProfileService::class)->seedCompany($this->companyId()); // a company is "seeded ready": the families exist the first time anyone looks
        $rows = AnalyzerProfile::query()->withCount('maps')->orderBy('name')->get();

        return response()->json(['data' => $rows->map(fn (AnalyzerProfile $p) => $this->profileRow($p))->values()]);
    }

    public function profile(string $profile): JsonResponse
    {
        $p = AnalyzerProfile::query()->findOrFail($profile);

        return response()->json(['data' => $this->profileRow($p) + ['maps' => $p->maps->map(fn (AnalyzerProfileMap $m) => [
            'id' => $m->id, 'analyzer_code' => $m->analyzer_code, 'parameter_code' => $m->parameter_code, 'test_code' => $m->test_code, 'image_kind' => $m->image_kind, 'multiplier' => rtrim(rtrim(number_format((float) $m->multiplier, 6, '.', ''), '0'), '.'), 'label' => $m->label,
        ])->values()]]);
    }

    public function storeProfile(Request $request): JsonResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.\/-]+$/'], 'name' => ['required', 'string', 'max:150'], 'family' => ['required', Rule::in($this->families())],
            'protocol' => ['required', 'in:hl7,astm,file'], 'description' => ['nullable', 'string', 'max:2000'], 'image_kind' => ['nullable', Rule::in(AnalyzerImage::KINDS)],
            'copy_from' => ['nullable', 'uuid', Rule::exists('analyzer_profiles', 'id')->where('company_id', $this->companyId())],
        ]);

        try {
            $p = DB::transaction(function () use ($d) {
                $p = AnalyzerProfile::query()->create(collect($d)->except('copy_from')->all() + ['is_system' => false, 'verify_note' => ProfileCatalog::VERIFY]);
                if (! empty($d['copy_from'])) {
                    foreach (AnalyzerProfileMap::query()->where('profile_id', $d['copy_from'])->get() as $m) {
                        AnalyzerProfileMap::query()->create($m->only(['analyzer_code', 'parameter_code', 'test_code', 'image_kind', 'multiplier', 'label', 'sort_order']) + ['profile_id' => $p->id]);
                    }
                }

                return $p;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Profile created.', ['id' => $p->id], 201);
    }

    public function updateProfile(Request $request, string $profile): JsonResponse
    {
        $p = AnalyzerProfile::query()->findOrFail($profile);
        $d = $request->validate(['name' => ['sometimes', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:2000'], 'protocol' => ['sometimes', 'in:hl7,astm,file'], 'image_kind' => ['nullable', Rule::in(AnalyzerImage::KINDS)], 'is_active' => ['sometimes', 'boolean']]);
        $p->fill($d)->save();

        return $this->ok('Profile saved.');
    }

    public function destroyProfile(string $profile): JsonResponse
    {
        $p = AnalyzerProfile::query()->findOrFail($profile);
        DB::transaction(function () use ($p) {
            Instrument::allBranches()->where('profile_id', $p->id)->update(['profile_id' => null]);
            $p->delete();
        });

        return $this->ok('Profile deleted. Instruments keep their own code maps.');
    }

    public function storeProfileMap(Request $request, string $profile): JsonResponse
    {
        $p = AnalyzerProfile::query()->findOrFail($profile);
        $d = $request->validate([
            'analyzer_code' => ['required', 'string', 'max:40'], 'parameter_code' => ['nullable', 'string', 'max:30', 'required_without:image_kind'], 'test_code' => ['nullable', 'string', 'max:30'],
            'image_kind' => ['nullable', Rule::in(AnalyzerImage::KINDS), 'required_without:parameter_code', 'prohibited_with:parameter_code'], 'multiplier' => ['sometimes', 'numeric', 'not_in:0', 'between:-1000000,1000000'], 'label' => ['nullable', 'string', 'max:120'],
        ]);
        try {
            $m = DB::transaction(fn () => AnalyzerProfileMap::query()->create($d + ['profile_id' => $p->id, 'sort_order' => (int) AnalyzerProfileMap::query()->where('profile_id', $p->id)->max('sort_order') + 1]));
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, 'analyzer_code');
        }

        return $this->ok('Code added.', ['id' => $m->id], 201);
    }

    public function updateProfileMap(Request $request, string $map): JsonResponse
    {
        $m = AnalyzerProfileMap::query()->findOrFail($map);
        $d = $request->validate(['analyzer_code' => ['sometimes', 'string', 'max:40'], 'parameter_code' => ['sometimes', 'string', 'max:30'], 'test_code' => ['nullable', 'string', 'max:30'], 'multiplier' => ['sometimes', 'numeric', 'not_in:0', 'between:-1000000,1000000'], 'label' => ['nullable', 'string', 'max:120']]);
        try {
            DB::transaction(fn () => $m->fill($d)->save());
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, 'analyzer_code');
        }

        return $this->ok('Code saved.');
    }

    public function destroyProfileMap(string $map): JsonResponse
    {
        AnalyzerProfileMap::query()->findOrFail($map)->delete();

        return $this->ok('Code removed.');
    }

    /** Copy the profile's catalog codes into this instrument's own map (existing maps are kept). */
    public function applyProfile(Request $request, string $instrument): JsonResponse
    {
        $i = $this->scoped()->findOrFail($instrument);
        $p = AnalyzerProfile::query()->findOrFail($request->validate(['profile_id' => ['required', 'uuid']])['profile_id']);
        $r = app(ProfileService::class)->apply($i, $p);

        return $this->ok(sprintf('%d code(s) added, %d kept. Verify against your analyzer\'s interface specification.', $r['mapped'], $r['kept']), $r);
    }

    /** @return list<string> */
    private function families(): array
    {
        return ['haematology_3part', 'haematology_5part', 'biochemistry', 'immunoassay', 'electrolyte', 'urine_strip', 'urine_sediment', 'coagulation', 'blood_gas', 'ecg', 'ultrasound', 'microscope', 'other'];
    }

    /** @return array<string, mixed> */
    private function profileRow(AnalyzerProfile $p): array
    {
        return ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'family' => $p->family, 'protocol' => $p->protocol, 'image_kind' => $p->image_kind, 'description' => $p->description,
            'verify_note' => $p->verify_note, 'is_system' => $p->is_system, 'is_active' => $p->is_active, 'maps_count' => $p->maps_count ?? null];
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
            // addendum 27: mode (null = department default), listener, device pictures
            'analyzer_mode' => ['sometimes', 'nullable', Rule::in(AnalyzerMode::values())],
            'tcp_port' => ['sometimes', 'nullable', 'integer', 'between:1024,65535', Rule::unique('instruments', 'tcp_port')->ignore($i?->id)->whereNull('deleted_at')],
            'tcp_allowed_ips' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[0-9a-fA-F:.\/,;\s]*$/'],
            'image_kind' => ['sometimes', 'nullable', Rule::in(AnalyzerImage::KINDS)],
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
            'analyzer_mode' => $i->analyzer_mode, 'effective_mode' => AnalyzerMode::effective($i)->value, 'profile_id' => $i->profile_id, 'tcp_port' => $i->tcp_port, 'tcp_allowed_ips' => $i->tcp_allowed_ips, 'image_kind' => $i->image_kind,
        ];
    }
}
