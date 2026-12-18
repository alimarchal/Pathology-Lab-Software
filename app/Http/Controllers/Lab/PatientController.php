<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\FamilyMemberRequest;
use App\Http\Requests\Lab\PatientRequest;
use App\Models\Party\Household;
use App\Models\Party\Patient;
use App\Services\Lab\HouseholdService;
use App\Services\Lab\LabAudit;
use App\Services\Lab\PatientService;
use App\Services\Messaging\WhatsApp\InvalidPhoneNumber;
use App\Services\Messaging\WhatsApp\OptOuts;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use App\Support\Access\Features;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PatientController extends LabController
{
    public function __construct(private PatientService $patients, private LabAudit $audit, private HouseholdService $households) {}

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

    /**
     * Counter quick-search: MRN, phone/CNIC (exact via blind index) or name (substring + trigram). Every hit comes with the rest of its
     * household (same phone = family), as cards: identity, relation, last visit, balance. `matched` marks the direct hits.
     */
    public function search(Request $request): JsonResponse
    {
        $this->allow('viewAny', Patient::class);
        $q = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'limit' => ['nullable', 'integer', 'between:1,30'], 'household' => ['nullable', 'boolean']]);

        // harvesting guard: a login may search a bounded number of times a minute, and every search leaves an audit entry (the term itself is PHI and is not stored)
        $key = 'patient-search|'.$request->user()->getKey();
        if (RateLimiter::tooManyAttempts($key, (int) config('lab.patient_search_per_minute', 120))) {
            return response()->json(['message' => 'Too many searches. Please wait a moment.', 'reason' => 'too_many_requests'], 429);
        }
        RateLimiter::hit($key, 60);

        $direct = $this->patients->search($q['q'], (int) ($q['limit'] ?? 15));
        $this->audit->custom((string) $request->user()->company_id, app(CurrentTenant::class)->branchId(), 'patient_search', 'patients', (string) $request->user()->getKey(), null, [
            'term_length' => mb_strlen($q['q']), 'results' => $direct->count(),
        ]);
        $isPhone = strlen(preg_replace('/\D+/', '', $q['q']) ?? '') >= 10 && preg_match('/^[\d\s\-+()]+$/', $q['q']) === 1;
        $out = $request->boolean('household', true) ? $this->households->expand($direct, $isPhone ? $q['q'] : null) : ['data' => $this->households->cards($direct, $direct->pluck('id')->all())->all(), 'households' => []];

        return response()->json($out);
    }

    public function checkDuplicates(Request $request): JsonResponse
    {
        $this->allow('create', Patient::class);
        $d = $request->validate(['phone' => ['nullable', 'string', 'max:30'], 'cnic' => ['nullable', 'string', 'max:20'], 'name' => ['nullable', 'string', 'max:150'], 'dob' => ['nullable', 'date'], 'age_years' => ['nullable', 'integer', 'between:0,130'], 'sex' => ['nullable', 'in:male,female,other']]);
        $dob = $d['dob'] ?? (isset($d['age_years']) ? now()->subYears((int) $d['age_years'])->toDateString() : null);

        return response()->json(['data' => $this->patients->findDuplicates($d['phone'] ?? null, $d['cnic'] ?? null, $d['name'] ?? null, $dob, $d['sex'] ?? null)->values()]);
    }

    /** The patient's household: who shares the phone number, with relation, last visit and balance. */
    public function family(Request $request, string $patient): JsonResponse
    {
        $model = Patient::query()->findOrFail($patient);
        $this->allow('view', $model);

        return response()->json(['data' => $this->households->family($model)]);
    }

    /** Add a family member: phone, address and city are reused from the household. 409 `duplicate_patient` only for a likely duplicate (same name + birth date). */
    public function addFamilyMember(FamilyMemberRequest $request, string $patient): JsonResponse|RedirectResponse
    {
        $anchor = Patient::query()->findOrFail($patient);
        $this->allow('create', Patient::class);
        $this->allow('view', $anchor);
        $member = $this->patients->addFamilyMember($anchor, $request->validated(), $request->user(), (bool) $request->boolean('confirm_duplicate'));

        return $this->done($request, 'Family member added.', $this->detail($member) + ['household_id' => $member->household_id, 'household_relation' => $member->household_relation], 201);
    }

    /** Change the relation of a member to the household's primary contact, or flag the guardian of the minors. */
    public function updateMembership(Request $request, string $patient): JsonResponse|RedirectResponse
    {
        $model = Patient::query()->findOrFail($patient);
        $this->allow('update', $model);
        $d = $request->validate(['household_relation' => ['nullable', Rule::in(Household::RELATIONS)], 'is_guardian' => ['nullable', 'boolean']]);
        $m = $this->households->updateMembership($model, $d['household_relation'] ?? null, array_key_exists('is_guardian', $d) ? $d['is_guardian'] : null);

        return $this->done($request, 'Household updated.', ['id' => $m->id, 'household_id' => $m->household_id, 'household_relation' => $m->household_relation, 'is_guardian' => (bool) $m->is_guardian]);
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

        return $this->page($request, 'Lab/Patients/Show', ['patient' => $this->detail($model), 'timeline' => $this->patients->timeline($model, 50), 'family' => $this->households->family($model)]);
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
            'household_id' => $p->household_id, 'household_relation' => $p->household_id === null ? null : $p->household_relation, 'is_guardian' => (bool) $p->is_guardian,
            'dob_is_estimated' => (bool) $p->dob_is_estimated, 'is_difficult_draw' => (bool) $p->is_difficult_draw, 'merged_into_id' => $p->merged_into_id, 'registered_branch_id' => $p->registered_branch_id,
        ] + (Features::whatsapp() ? ['do_not_whatsapp' => (bool) $p->do_not_whatsapp, 'whatsapp_opted_out' => $this->optedOut($p)] : []);   // no WhatsApp fields at all while the feature is off
    }

    /** Did this patient's number reply STOP on WhatsApp? (company-wide registry keyed by a hash of the number; nothing readable is stored) */
    private function optedOut(Patient $p): bool
    {
        if (blank($p->phone)) {
            return false;
        }

        try {
            return app(OptOuts::class)->isOptedOut((string) $p->company_id, PhoneNumber::digits((string) $p->phone));
        } catch (InvalidPhoneNumber) {
            return false;   // a number that is not a mobile cannot have opted out
        }
    }
}
