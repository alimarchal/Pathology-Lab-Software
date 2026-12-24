<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\ParameterOption;
use App\Models\Catalog\ReferenceRange;
use App\Models\Catalog\Test;
use App\Models\Catalog\TestParameter;
use App\Services\Admin\ParameterRules;
use App\Services\Admin\ReferenceRangeService;
use App\Support\Lab\RangeProvenance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Parameters of a test (units, result type, decimals, defaults, formulas), their options and reference ranges (+ review queue and sign-off). */
class ParameterController extends AdminController
{
    public function __construct(private readonly ParameterRules $rules, private readonly ReferenceRangeService $ranges) {}

    public function store(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $data = $this->validated($request, $t->id, null);

        try {
            $p = DB::transaction(function () use ($t, $data) {
                $data['sort_order'] ??= (int) TestParameter::query()->where('test_id', $t->id)->max('sort_order') + 1;
                $p = new TestParameter(['test_id' => $t->id] + $data);
                $p->save();

                return $p;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Parameter added.', ['id' => $p->id], 201);
    }

    public function update(Request $request, string $parameter): JsonResponse
    {
        $p = TestParameter::query()->findOrFail($parameter);
        $data = $this->validated($request, $p->test_id, $p);

        try {
            DB::transaction(function () use ($p, $data) {
                $p->fill($data);
                $unitChanged = $p->isDirty('unit_id'); // DB trigger test_parameters_reset_verified_ranges does the reset; this only audits it
                $p->save();
                if ($unitChanged && DB::table('reference_ranges')->forCompany()->where('parameter_id', $p->id)->where('updated_at', '>=', now()->subSeconds(5))->where('source_type', '!=', 'unverified')->exists()) {
                    $this->auditAction('range_verification_reset', 'test_parameter', $p->id, null, ['reason' => 'unit changed']);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Parameter saved.', ['id' => $p->id]);
    }

    public function destroy(string $parameter): JsonResponse
    {
        $p = TestParameter::query()->findOrFail($parameter);

        if (DB::table('results')->forCompany()->where('parameter_id', $p->id)->exists()) {
            return response()->json(['message' => 'Results exist for this parameter. Deactivate it instead of deleting.', 'reason' => 'in_use'], 409);
        }

        if (TestParameter::query()->where('test_id', $p->test_id)->where('formula', 'ilike', '%['.$p->code.']%')->exists()) {
            return response()->json(['message' => 'Another parameter calculates from this one. Change that formula first.', 'reason' => 'in_use'], 409);
        }

        DB::transaction(function () use ($p) {
            ReferenceRange::query()->where('parameter_id', $p->id)->get()->each->delete();
            $p->delete();
        });

        return $this->ok('Parameter deleted.');
    }

    public function reorder(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $data = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['uuid', 'distinct']]);

        DB::transaction(function () use ($t, $data) {
            foreach ($data['ids'] as $i => $id) {
                TestParameter::query()->where('test_id', $t->id)->whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });

        return $this->ok('Order saved.');
    }

    /** Live formula check for the editor: grammar, sibling codes, cycles. */
    public function checkFormula(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $d = $request->validate(['formula' => ['required', 'string', 'max:500'], 'code' => ['nullable', 'string', 'max:30'], 'parameter_id' => ['nullable', 'uuid']]);
        $codes = $this->rules->checkFormula($t->id, $d['formula'], $d['code'] ?? null, $d['parameter_id'] ?? null);

        return $this->ok('Formula is valid.', ['uses' => $codes]);
    }

    /** PUT options: [{label, is_abnormal}] replaces the list (option-type parameters). */
    public function options(Request $request, string $parameter): JsonResponse
    {
        $p = TestParameter::query()->findOrFail($parameter);
        $data = $request->validate(['options' => ['present', 'array', 'max:60'], 'options.*.label' => ['required', 'string', 'max:120', 'distinct:ignore_case'], 'options.*.is_abnormal' => ['sometimes', 'boolean']]);

        if ($p->result_type !== 'option' && $data['options'] !== []) {
            throw ValidationException::withMessages(['options' => ['Only option-type parameters have a list of choices.']]);
        }

        DB::transaction(function () use ($p, $data) {
            ParameterOption::query()->where('parameter_id', $p->id)->delete();
            foreach ($data['options'] as $i => $o) {
                ParameterOption::query()->create(['parameter_id' => $p->id, 'label' => trim($o['label']), 'is_abnormal' => (bool) ($o['is_abnormal'] ?? false), 'sort_order' => $i + 1]);
            }
        });

        return $this->ok('Options saved.');
    }

    // ---- reference ranges -----------------------------------------------------------------------------------------------------------

    public function storeRange(Request $request, string $parameter): JsonResponse
    {
        $p = TestParameter::query()->findOrFail($parameter);
        abort_if($p->kind !== 'parameter', 422, 'Headings have no reference range.');
        $range = $this->ranges->save($p, $this->rangeData($request), $request->user(), null, $this->wantsSignOff($request));

        return $this->ok('Range added.', TestController::range($range->refresh()), 201);
    }

    public function updateRange(Request $request, string $range): JsonResponse
    {
        $r = ReferenceRange::query()->findOrFail($range);
        $p = TestParameter::query()->findOrFail($r->parameter_id);
        $r = $this->ranges->save($p, $this->rangeData($request), $request->user(), $r, $this->wantsSignOff($request));

        return $this->ok('Range saved.', TestController::range($r->refresh()));
    }

    public function destroyRange(string $range): JsonResponse
    {
        ReferenceRange::query()->findOrFail($range)->delete();

        return $this->ok('Range deleted.');
    }

    /** Review queue: ranges still marked needs_review, with the test and parameter they belong to. */
    public function reviewQueue(Request $request): JsonResponse
    {
        $query = ReferenceRange::query()->select('reference_ranges.*')->where('reference_ranges.condition', 'needs_review')
            ->join('test_parameters as tp', 'tp.id', '=', 'reference_ranges.parameter_id')->join('tests as t', 't.id', '=', 'tp.test_id')
            ->whereNull('tp.deleted_at')->whereNull('t.deleted_at')
            ->addSelect('tp.name as parameter_name', 'tp.code as parameter_code', 't.id as test_id', 't.name as test_name', 't.code as test_code', 't.department_id');

        $page = QueryBuilder::for($query)
            ->allowedFilters(
                AllowedFilter::callback('test_id', fn ($q, $v) => $q->where('t.id', $v)), AllowedFilter::callback('department_id', fn ($q, $v) => $q->where('t.department_id', $v)),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('t.name', 'ilike', "%{$v}%")->orWhere('t.code', 'ilike', "%{$v}%")->orWhere('tp.name', 'ilike', "%{$v}%"))),
                AllowedFilter::callback('critical_only', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where(fn ($w) => $w->whereNotNull('reference_ranges.critical_low')->orWhereNotNull('reference_ranges.critical_high')) : $q),
            )
            ->allowedSorts('test_name', 'parameter_name')
            ->defaultSort('test_name')
            ->paginate($this->perPage($request, 50))->withQueryString();

        $page->through(fn ($r) => TestController::range($r) + ['test_id' => $r->test_id, 'test_name' => $r->test_name, 'test_code' => $r->test_code, 'parameter_name' => $r->parameter_name, 'parameter_code' => $r->parameter_code]);

        return response()->json($page);
    }

    /** Pathologist sign-off: ids[] or every range of one test. Needs results.approve (route middleware). */
    public function signOff(Request $request): JsonResponse
    {
        $d = $request->validate(['ids' => ['required_without:test_id', 'array', 'max:2000'], 'ids.*' => ['uuid'], 'test_id' => ['required_without:ids', 'uuid']]);
        $ids = $d['ids'] ?? ReferenceRange::query()->join('test_parameters as tp', 'tp.id', '=', 'reference_ranges.parameter_id')->where('tp.test_id', $d['test_id'])->pluck('reference_ranges.id')->all();
        $n = $this->ranges->signOff($ids, $request->user());
        $this->auditAction('ranges_signed_off', 'reference_range', $ids[0] ?? $this->companyId(), null, ['count' => $n]);

        return $this->ok("{$n} range(s) signed off.", ['signed' => $n]);
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------------------

    private function wantsSignOff(Request $request): bool
    {
        if (! $request->boolean('sign_off')) {
            return false;
        }

        abort_unless($request->user()->isPathologistApprover(), 403, 'Only a pathologist (results.approve) can sign off reference ranges.');

        return true;
    }

    /** @return array<string, mixed> */
    private function rangeData(Request $request): array
    {
        abort_if($request->boolean('verified_from_primary_source') && ! $request->user()->isPathologistApprover(), 403, 'Only a pathologist (results.approve) can mark a range verified from a primary source.');

        return $request->validate([
            'sex' => ['sometimes', 'in:any,male,female'], 'age_min_days' => ['sometimes', 'integer', 'min:0', 'max:60000'], 'age_max_days' => ['nullable', 'integer', 'min:1', 'max:60000'],
            'low' => ['nullable', 'numeric'], 'high' => ['nullable', 'numeric'], 'critical_low' => ['nullable', 'numeric'], 'critical_high' => ['nullable', 'numeric'],
            'text_range' => ['nullable', 'string', 'max:255'], 'method_id' => ['nullable', 'uuid', Rule::exists('methods', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'effective_from' => ['nullable', 'date'], 'effective_to' => ['nullable', 'date'], 'sign_off' => ['sometimes', 'boolean'],
            'source_type' => ['sometimes', Rule::in(RangeProvenance::TYPES)], 'citation' => ['nullable', 'string', 'max:2000'], 'source_year' => ['nullable', 'integer', 'between:1900,2100'],
            'verified_from_primary_source' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, string $testId, ?TestParameter $p): array
    {
        $req = $p ? 'sometimes' : 'required';
        $d = $request->validate([
            'kind' => [$req, 'in:parameter,heading'], 'parent_id' => ['nullable', 'uuid', Rule::exists('test_parameters', 'id')->where('test_id', $testId)->where('kind', 'heading')->whereNull('deleted_at')],
            'code' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9_.\/-]+$/'], 'name' => [$req, 'string', 'max:200'],
            'unit_id' => ['nullable', 'uuid', Rule::exists('units', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'result_type' => ['nullable', 'in:numeric,text,option,formula'], 'decimals' => ['nullable', 'integer', 'between:0,6'], 'formula' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['sometimes', 'integer', 'between:0,100000'], 'is_reportable' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'],
            'allow_default' => ['sometimes', 'boolean'], 'default_value' => ['nullable', 'string', 'max:255'],
        ]);

        if (isset($d['code'])) {
            $d['code'] = strtoupper(trim($d['code']));
        }

        $kind = $d['kind'] ?? $p?->kind ?? 'parameter';
        $type = array_key_exists('result_type', $d) ? $d['result_type'] : $p?->result_type;

        if ($kind === 'heading') {
            return $d + ['result_type' => null, 'unit_id' => null, 'decimals' => null, 'formula' => null, 'allow_default' => false, 'default_value' => null];
        }

        if ($type === null) {
            throw ValidationException::withMessages(['result_type' => ['Choose how the result is entered.']]);
        }

        $d['result_type'] = $type;
        if ($type === 'formula') {
            $formula = array_key_exists('formula', $d) ? $d['formula'] : $p?->formula;
            if (blank($formula)) {
                throw ValidationException::withMessages(['formula' => ['Enter the formula, for example [TBIL] - [DBIL].']]);
            }
            $this->rules->checkFormula($testId, $formula, $d['code'] ?? $p?->code, $p?->id);
            $d['formula'] = $formula;
        } else {
            $d['formula'] = null;
        }

        $allow = array_key_exists('allow_default', $d) ? $d['allow_default'] : ($p?->allow_default ?? false);
        if ($allow) {
            if (! in_array($type, ['text', 'option'], true)) {
                throw ValidationException::withMessages(['allow_default' => ['Defaults are only for text or option results. Numeric results are never prefilled.']]);
            }
            if (blank($d['default_value'] ?? $p?->default_value)) {
                throw ValidationException::withMessages(['default_value' => ['Enter the default value that will be prefilled.']]);
            }
        } elseif (array_key_exists('allow_default', $d)) {
            $d['default_value'] = null;
        }

        if ($type !== 'numeric' && $type !== 'formula') {
            $d['decimals'] = null;
        }

        return $d;
    }
}
