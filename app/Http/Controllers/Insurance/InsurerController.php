<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Models\Insurance\DenialReason;
use App\Models\Insurance\InsurancePlan;
use App\Models\Insurance\Insurer;
use App\Models\Insurance\InsurerPanel;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Response;

/** Who pays: insurers / payers, their panel agreements, plans, per-test coverage rules and the managed list of denial reasons. Permission: insurance.view to read, insurance.manage to change. */
class InsurerController extends LabController
{
    public const KINDS = ['private_insurer', 'tpa', 'government_scheme', 'employer', 'takaful'];

    public function index(Request $request): Response|JsonResponse
    {
        $insurers = DB::table('insurers as i')->where('i.company_id', app(CurrentTenant::class)->companyId())->whereNull('i.deleted_at')->orderBy('i.name')
            ->selectRaw('i.id, i.code, i.name, i.kind, i.contact_person, i.is_active, (SELECT COUNT(*) FROM insurer_panels p WHERE p.company_id = i.company_id AND p.insurer_id = i.id AND p.deleted_at IS NULL) AS panels')->get();

        return $this->page($request, 'Insurance/Insurers/Index', ['insurers' => $insurers, 'kinds' => self::KINDS, 'denial_reasons' => $this->reasons($request)]);
    }

    public function show(Request $request, string $insurer): Response|JsonResponse
    {
        $i = Insurer::query()->findOrFail($insurer);
        $panels = InsurerPanel::query()->where('insurer_id', $i->id)->orderBy('name')->get()->map(fn ($p) => $p->toArray() + ['plans' => []])->keyBy('id');
        foreach (InsurancePlan::query()->whereIn('panel_id', $panels->keys())->orderBy('name')->get() as $plan) {
            $x = $panels[$plan->panel_id];
            $x['plans'] = array_merge($x['plans'], [$plan->toArray()]);
            $panels[$plan->panel_id] = $x;
        }
        $rules = DB::table('panel_test_rules as r')->leftJoin('tests as t', fn ($j) => $j->on('t.id', '=', 'r.test_id')->on('t.company_id', '=', 'r.company_id'))
            ->leftJoin('packages as k', fn ($j) => $j->on('k.id', '=', 'r.package_id')->on('k.company_id', '=', 'r.company_id'))->leftJoin('departments as d', fn ($j) => $j->on('d.id', '=', 'r.department_id')->on('d.company_id', '=', 'r.company_id'))
            ->where('r.company_id', $i->company_id)->whereIn('r.panel_id', $panels->keys())->orderBy('r.created_at')
            ->get(['r.id', 'r.panel_id', 'r.test_id', 'r.package_id', 'r.department_id', 'r.coverage', 'r.contract_price', 'r.note', DB::raw('COALESCE(t.name, k.name, d.name) AS target'), DB::raw("CASE WHEN r.test_id IS NOT NULL THEN 'test' WHEN r.package_id IS NOT NULL THEN 'package' ELSE 'department' END AS target_type")]);

        return $this->page($request, 'Insurance/Insurers/Show', [
            'insurer' => $i->toArray(), 'panels' => $panels->values(), 'rules' => $rules, 'price_lists' => DB::table('price_lists')->where('company_id', $i->company_id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $d = $this->validated($request);
        $i = Insurer::query()->create($d);

        return $this->done($request, 'Insurer added.', $i->toArray(), 201);
    }

    public function update(Request $request, string $insurer): JsonResponse|RedirectResponse
    {
        $i = Insurer::query()->findOrFail($insurer);
        $i->update($this->validated($request, $i));

        return $this->done($request, 'Saved.', $i->refresh()->toArray());
    }

    private function validated(Request $request, ?Insurer $on = null): array
    {
        $company = app(CurrentTenant::class)->companyId();

        return $request->validate([
            'code' => ['required', 'string', 'max:30', fn ($a, $v, $fail) => DB::table('insurers')->where('company_id', $company)->whereRaw('lower(code) = ?', [mb_strtolower((string) $v)])->when($on, fn ($q) => $q->where('id', '<>', $on->id))->exists() ? $fail('This code is already used by another insurer.') : null],
            'name' => ['required', 'string', 'max:200'], 'kind' => ['required', Rule::in(self::KINDS)], 'contact_person' => ['nullable', 'string', 'max:200'], 'notes' => ['nullable', 'string', 'max:2000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    // ---- panels / plans / rules

    public function storePanel(Request $request, string $insurer): JsonResponse|RedirectResponse
    {
        $i = Insurer::query()->findOrFail($insurer);
        $p = InsurerPanel::query()->create($this->panelData($request) + ['insurer_id' => $i->id]);

        return $this->done($request, 'Panel agreement added.', $p->toArray(), 201);
    }

    public function updatePanel(Request $request, string $panel): JsonResponse|RedirectResponse
    {
        $p = InsurerPanel::query()->findOrFail($panel);
        $p->update($this->panelData($request));

        return $this->done($request, 'Saved.', $p->refresh()->toArray());
    }

    private function panelData(Request $request): array
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:30'], 'name' => ['required', 'string', 'max:200'], 'effective_from' => ['required', 'date'], 'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'price_list_id' => ['nullable', 'uuid'], 'discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'copay_type' => ['required', 'in:none,percent,fixed'], 'copay_value' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'copay_cap' => ['nullable', 'numeric', 'min:0'],
            'preauth_policy' => ['required', 'in:never,per_test,always,threshold'], 'preauth_threshold' => ['required_if:preauth_policy,threshold', 'nullable', 'numeric', 'min:0'],
            'credit_period_days' => ['nullable', 'integer', 'between:0,365'], 'submission_window_days' => ['nullable', 'integer', 'between:1,365'], 'submission_cadence' => ['nullable', 'in:per_claim,weekly,monthly'],
            'terms' => ['nullable', 'string', 'max:4000'], 'is_active' => ['sometimes', 'boolean'],
        ]);
        if ($d['copay_type'] === 'percent' && (float) ($d['copay_value'] ?? 0) > 100) {
            abort(422, 'A percentage copay cannot be more than 100.');
        }
        if (! empty($d['price_list_id']) && ! DB::table('price_lists')->where('company_id', app(CurrentTenant::class)->companyId())->where('id', $d['price_list_id'])->exists()) {
            abort(422, 'Unknown price list.');
        }

        return $d + ['discount_percent' => 0, 'copay_value' => 0, 'credit_period_days' => 30, 'submission_window_days' => 30, 'submission_cadence' => 'monthly'];
    }

    public function storePlan(Request $request, string $panel): JsonResponse|RedirectResponse
    {
        $p = InsurerPanel::query()->findOrFail($panel);
        $plan = InsurancePlan::query()->create($this->planData($request) + ['panel_id' => $p->id]);

        return $this->done($request, 'Plan added.', $plan->toArray(), 201);
    }

    public function updatePlan(Request $request, string $plan): JsonResponse|RedirectResponse
    {
        $p = InsurancePlan::query()->findOrFail($plan);
        $p->update($this->planData($request));

        return $this->done($request, 'Saved.', $p->refresh()->toArray());
    }

    private function planData(Request $request): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:30'], 'name' => ['required', 'string', 'max:200'], 'copay_type' => ['nullable', 'in:none,percent,fixed'], 'copay_value' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'required_with:copay_type'],
            'annual_limit' => ['nullable', 'numeric', 'min:0'], 'per_visit_limit' => ['nullable', 'numeric', 'min:0'], 'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** Replace the coverage rules of a panel: which tests / packages / departments are excluded, need pre-authorisation, or have their own contract price. */
    public function syncRules(Request $request, string $panel): JsonResponse|RedirectResponse
    {
        $p = InsurerPanel::query()->findOrFail($panel);
        $d = $request->validate([
            'rules' => ['present', 'array', 'max:500'], 'rules.*.type' => ['required', 'in:test,package,department'], 'rules.*.id' => ['required', 'uuid'], 'rules.*.coverage' => ['required', 'in:covered,excluded,preauth'],
            'rules.*.contract_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'rules.*.note' => ['nullable', 'string', 'max:255'],
        ]);
        DB::transaction(function () use ($p, $d) {
            DB::table('panel_test_rules')->where('company_id', $p->company_id)->where('panel_id', $p->id)->delete();
            $now = now();
            DB::table('panel_test_rules')->insert(array_map(fn ($r) => [
                'id' => Str::uuid7()->toString(), 'company_id' => $p->company_id, 'panel_id' => $p->id, 'test_id' => $r['type'] === 'test' ? $r['id'] : null, 'package_id' => $r['type'] === 'package' ? $r['id'] : null,
                'department_id' => $r['type'] === 'department' ? $r['id'] : null, 'coverage' => $r['coverage'], 'contract_price' => $r['contract_price'] ?? null, 'note' => $r['note'] ?? null, 'created_at' => $now,
            ], $d['rules']));
        });

        return $this->done($request, 'Coverage rules saved.', ['count' => count($d['rules'])]);
    }

    // ---- denial reasons

    private function reasons(Request $request)
    {
        return DenialReason::query()->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'category', 'is_appealable', 'is_active']);
    }

    public function reasonsIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reasons($request)]);
    }

    public function storeReason(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:20', Rule::unique('denial_reasons', 'code')->where('company_id', app(CurrentTenant::class)->companyId())], 'name' => ['required', 'string', 'max:200'],
            'category' => ['required', 'in:eligibility,coverage,preauth,documentation,pricing,duplicate,timely_filing,clinical,other'], 'is_appealable' => ['sometimes', 'boolean']]);

        return $this->done($request, 'Reason added.', DenialReason::query()->create($d + ['sort_order' => 500])->toArray(), 201);
    }

    public function updateReason(Request $request, string $reason): JsonResponse|RedirectResponse
    {
        $r = DenialReason::query()->findOrFail($reason);
        $r->update($request->validate(['name' => ['required', 'string', 'max:200'], 'is_appealable' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean']]));

        return $this->done($request, 'Saved.', $r->refresh()->toArray());
    }
}
