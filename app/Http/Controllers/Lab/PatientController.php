<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\PatientRequest;
use App\Models\Party\Patient;
use App\Services\Lab\LabAudit;
use App\Services\Lab\PatientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PatientController extends LabController
{
    public function __construct(private PatientService $patients, private LabAudit $audit) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Patient::class);

        $list = QueryBuilder::for(Patient::query()->whereNull('merged_into_id'))
            ->select(['patients.id', 'patients.mrn', 'patients.name', 'patients.sex', 'patients.dob', 'patients.city', 'patients.is_vip', 'patients.is_infectious_risk', 'patients.is_pregnant', 'patients.alert_note', 'patients.registered_branch_id', 'patients.created_at'])
            ->allowedFilters(
                AllowedFilter::partial('name'), AllowedFilter::partial('mrn'), AllowedFilter::exact('sex'), AllowedFilter::partial('city'),
                AllowedFilter::exact('is_vip'), AllowedFilter::exact('is_infectious_risk'), AllowedFilter::exact('is_pregnant'), AllowedFilter::exact('registered_branch_id'),
                AllowedFilter::exact('blood_group'), AllowedFilter::exact('dob'),
                AllowedFilter::callback('phone', fn ($q, $v) => $q->whereBlind('phone', (string) $v)),
                AllowedFilter::callback('cnic', fn ($q, $v) => $q->whereBlind('cnic', (string) $v)),
                AllowedFilter::callback('email', fn ($q, $v) => $q->whereBlind('email', (string) $v)),
                AllowedFilter::callback('registered_from', fn ($q, $v) => $q->where('patients.created_at', '>=', $v)),
                AllowedFilter::callback('registered_to', fn ($q, $v) => $q->where('patients.created_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
                AllowedFilter::callback('born_after', fn ($q, $v) => $q->where('patients.dob', '>=', $v)),
                AllowedFilter::callback('born_before', fn ($q, $v) => $q->where('patients.dob', '<=', $v)),
                AllowedFilter::callback('with_orders', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('orders')->whereColumn('orders.patient_id', 'patients.id')) : $q),
            )
            ->allowedSorts('name', 'mrn', 'dob', 'created_at', 'city')
            ->defaultSort('-created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Patients/Index', ['patients' => $list, 'filters' => $request->query('filter', [])]);
    }

    /** Counter quick-search: MRN, phone/CNIC (exact via blind index) or name (substring + trigram). */
    public function search(Request $request): JsonResponse
    {
        $this->allow('viewAny', Patient::class);
        $q = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'limit' => ['nullable', 'integer', 'between:1,30']]);

        return response()->json(['data' => $this->patients->search($q['q'], (int) ($q['limit'] ?? 15))->map(fn (Patient $p) => $this->brief($p))->values()]);
    }

    public function checkDuplicates(Request $request): JsonResponse
    {
        $this->allow('create', Patient::class);
        $d = $request->validate(['phone' => ['nullable', 'string', 'max:30'], 'cnic' => ['nullable', 'string', 'max:20'], 'name' => ['nullable', 'string', 'max:150'], 'dob' => ['nullable', 'date'], 'sex' => ['nullable', 'in:male,female,other']]);

        return response()->json(['data' => $this->patients->findDuplicates($d['phone'] ?? null, $d['cnic'] ?? null, $d['name'] ?? null, $d['dob'] ?? null, $d['sex'] ?? null)->values()]);
    }

    public function store(PatientRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('create', Patient::class);
        $patient = $this->patients->register($request->validated(), $request->user(), (bool) $request->boolean('confirm_duplicate'));

        return $this->done($request, 'Patient registered.', $this->detail($patient), 201);
    }

    public function show(Request $request, string $patient): Response|JsonResponse
    {
        $model = Patient::query()->findOrFail($patient);
        $this->allow('view', $model);
        $this->audit->viewed($model);

        return $this->page($request, 'Lab/Patients/Show', ['patient' => $this->detail($model), 'timeline' => $this->patients->timeline($model, 50)]);
    }

    public function update(PatientRequest $request, string $patient): JsonResponse|RedirectResponse
    {
        $model = Patient::query()->findOrFail($patient);
        $this->allow('update', $model);

        return $this->done($request, 'Patient updated.', $this->detail($this->patients->update($model, $request->validated())));
    }

    public function merge(Request $request, string $patient): JsonResponse|RedirectResponse
    {
        $duplicate = Patient::query()->findOrFail($patient);
        $this->allow('merge', $duplicate);
        $survivorId = $request->validate(['survivor_id' => ['required', 'uuid', 'different:duplicate']] + [])['survivor_id'];
        $survivor = Patient::query()->findOrFail($survivorId);

        return $this->done($request, 'Patients merged.', $this->detail($this->patients->merge($duplicate, $survivor, $request->user())));
    }

    public function timeline(Request $request, string $patient): JsonResponse
    {
        $model = Patient::query()->findOrFail($patient);
        $this->allow('view', $model);

        return response()->json(['data' => $this->patients->timeline($model, $this->perPage($request, 100))]);
    }

    /** @return array<string, mixed> */
    private function brief(Patient $p): array
    {
        return ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->name, 'sex' => $p->sex, 'dob' => $p->dob?->toDateString(), 'is_vip' => (bool) $p->is_vip, 'is_infectious_risk' => (bool) $p->is_infectious_risk, 'is_pregnant' => (bool) $p->is_pregnant, 'alert_note' => $p->alert_note];
    }

    /** @return array<string, mixed> */
    private function detail(Patient $p): array
    {
        return $this->brief($p) + [
            'phone' => $p->phone, 'cnic' => $p->cnic, 'email' => $p->email, 'address' => $p->address, 'city' => $p->city, 'guardian_name' => $p->guardian_name, 'blood_group' => $p->blood_group,
            'dob_is_estimated' => (bool) $p->dob_is_estimated, 'is_difficult_draw' => (bool) $p->is_difficult_draw, 'merged_into_id' => $p->merged_into_id, 'registered_branch_id' => $p->registered_branch_id,
        ];
    }
}
