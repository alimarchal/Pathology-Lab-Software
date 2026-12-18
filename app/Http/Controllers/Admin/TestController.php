<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\ParameterOption;
use App\Models\Catalog\ReferenceRange;
use App\Models\Catalog\Test;
use App\Models\Catalog\TestAlias;
use App\Models\Catalog\TestCategory;
use App\Models\Catalog\TestConsumable;
use App\Models\Catalog\TestParameter;
use App\Models\Lab\PriceListItem;
use App\Services\Catalog\RangeCoverage;
use App\Support\Lab\RangeProvenance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Test catalog: list with maximal filters, full editor payload, header CRUD, prices per price list, aliases, reagent consumption. */
class TestController extends AdminController
{
    private const REVIEW_SQL = "(select count(*) from reference_ranges rr join test_parameters tp on tp.id = rr.parameter_id where tp.test_id = tests.id and rr.condition = 'needs_review' and rr.deleted_at is null and tp.deleted_at is null)";

    public function index(Request $request): JsonResponse
    {
        $query = Test::query()->select('tests.*')->selectRaw(self::REVIEW_SQL.' as review_count')->selectRaw(RangeCoverage::TEST_NEEDED_SQL.' as range_needed_count')
            ->with(['department:id,name', 'category:id,name', 'sampleType:id,name', 'container:id,name'])->withCount('parameters');

        $page = QueryBuilder::for($query)
            ->allowedFilters(
                AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::exact('department_id'), AllowedFilter::exact('category_id'), AllowedFilter::exact('kind'),
                AllowedFilter::exact('sample_type_id'), AllowedFilter::exact('container_id'), AllowedFilter::exact('method_id'), AllowedFilter::exact('is_active'),
                AllowedFilter::exact('is_outsourced'), AllowedFilter::exact('fasting_required'),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('tests.name', 'ilike', "%{$v}%")->orWhere('tests.code', 'ilike', "%{$v}%")->orWhere('tests.short_name', 'ilike', "%{$v}%")
                    ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('test_aliases as ta')->whereColumn('ta.test_id', 'tests.id')->where('ta.alias', 'ilike', "%{$v}%")))),
                AllowedFilter::callback('needs_review', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereRaw(self::REVIEW_SQL.' > 0') : $q),
                AllowedFilter::callback('range_needed', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereRaw(RangeCoverage::TEST_NEEDED_SQL.' > 0') : $q),
                AllowedFilter::callback('price_min', fn ($q, $v) => $q->where('tests.base_price', '>=', (float) $v)),
                AllowedFilter::callback('price_max', fn ($q, $v) => $q->where('tests.base_price', '<=', (float) $v)),
                AllowedFilter::callback('tat_max', fn ($q, $v) => $q->where('tests.tat_hours', '<=', (int) $v)),
                AllowedFilter::callback('unpriced', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('tests.base_price', 0) : $q),
            )
            ->allowedSorts('name', 'code', 'base_price', 'tat_hours', 'sort_order', 'created_at')
            ->defaultSort('name')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (Test $t) => $this->summary($t));

        return response()->json($page);
    }

    public function show(string $test): JsonResponse
    {
        $t = Test::query()->with(['department:id,name', 'category:id,name', 'sampleType:id,name', 'container:id,name', 'method:id,name'])->findOrFail($test);

        $params = TestParameter::query()->where('test_id', $t->id)->with('unit:id,code')->orderBy('sort_order')->orderBy('name')->get();
        $ids = $params->pluck('id');
        $options = ParameterOption::query()->whereIn('parameter_id', $ids)->orderBy('sort_order')->get()->groupBy('parameter_id');
        $ranges = ReferenceRange::query()->whereIn('parameter_id', $ids)->orderBy('sex')->orderBy('age_min_days')->get()->groupBy('parameter_id');

        return response()->json(['data' => $this->summary($t) + [
            'short_name' => $t->short_name, 'applicable_sex' => $t->applicable_sex, 'sample_volume_ml' => $t->sample_volume_ml, 'fasting_required' => $t->fasting_required,
            'is_confidential' => (bool) $t->is_confidential, 'repeat_warning_days' => $t->repeat_warning_days, 'preparation' => $t->preparation, 'method_id' => $t->method_id, 'narrative_template_id' => $t->narrative_template_id,
            'aliases' => TestAlias::query()->where('test_id', $t->id)->orderBy('alias')->pluck('alias')->values(),
            'prices' => PriceListItem::query()->where('test_id', $t->id)->get(['price_list_id', 'price'])->map(fn ($p) => ['price_list_id' => $p->price_list_id, 'price' => (string) $p->price])->values(),
            'consumables' => TestConsumable::query()->where('test_id', $t->id)->get(['item_id', 'quantity_per_test'])->map(fn ($c) => ['item_id' => $c->item_id, 'quantity_per_test' => (string) $c->quantity_per_test])->values(),
            'parameters' => $params->map(fn (TestParameter $p) => $this->parameter($p, $options[$p->id] ?? collect(), $ranges[$p->id] ?? collect()))->values(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->prepare($request->validate($this->rules(null)));

        try {
            $test = DB::transaction(fn () => Test::query()->create($data));
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Test created.', $this->summary($test->load(['department:id,name', 'category:id,name', 'sampleType:id,name', 'container:id,name'])), 201);
    }

    public function update(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $data = $this->prepare($request->validate($this->rules($t)), $t);

        try {
            DB::transaction(fn () => $t->fill($data)->save());
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Test saved.', ['id' => $t->id]);
    }

    public function destroy(string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);

        $ordered = DB::table('order_items')->forCompany()->where('test_id', $t->id)->exists();
        $inPackage = DB::table('package_items')->forCompany()->where('test_id', $t->id)->exists();

        if ($ordered || $inPackage) {
            return response()->json(['message' => $inPackage ? 'This test is part of a package. Remove it from the package or deactivate the test.' : 'This test has been ordered. Deactivate it instead of deleting.', 'reason' => 'in_use'], 409);
        }

        DB::transaction(function () use ($t) {
            TestParameter::query()->where('test_id', $t->id)->get()->each->delete();
            $t->delete();
        });

        return $this->ok('Test deleted.');
    }

    /** PUT prices: [{price_list_id, price|null}] (null removes the row) and optional base_price (walk-in fallback). */
    public function prices(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $data = $request->validate([
            'base_price' => ['sometimes', 'numeric', 'min:0', 'max:99999999'],
            'prices' => ['present', 'array', 'max:200'],
            'prices.*.price_list_id' => ['required', 'uuid', 'distinct', Rule::exists('price_lists', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'prices.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        DB::transaction(function () use ($t, $data) {
            if (isset($data['base_price'])) {
                $t->forceFill(['base_price' => $data['base_price']])->save();
            }
            foreach ($data['prices'] as $row) {
                $existing = PriceListItem::query()->where('price_list_id', $row['price_list_id'])->where('test_id', $t->id)->first();
                if ($row['price'] === null || $row['price'] === '') {
                    $existing?->delete();
                } elseif ($existing) {
                    $existing->forceFill(['price' => $row['price']])->save();
                } else {
                    PriceListItem::query()->create(['price_list_id' => $row['price_list_id'], 'test_id' => $t->id, 'price' => $row['price']]);
                }
            }
        });
        $this->auditAction('test_prices_changed', 'test', $t->id, null, ['prices' => count($data['prices'])]);

        return $this->ok('Prices saved.');
    }

    public function aliases(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $data = $request->validate(['aliases' => ['present', 'array', 'max:50'], 'aliases.*' => ['string', 'min:1', 'max:150', 'distinct:ignore_case']]);

        DB::transaction(function () use ($t, $data) {
            TestAlias::query()->where('test_id', $t->id)->delete();
            foreach ($data['aliases'] as $alias) {
                TestAlias::query()->create(['test_id' => $t->id, 'alias' => trim($alias)]);
            }
        });

        return $this->ok('Aliases saved.', ['aliases' => collect($data['aliases'])->map(fn ($a) => trim($a))->values()]);
    }

    /** Reagent / consumable use per test performed (drives automatic stock consumption). */
    public function consumables(Request $request, string $test): JsonResponse
    {
        $t = Test::query()->findOrFail($test);
        $data = $request->validate([
            'items' => ['present', 'array', 'max:50'],
            'items.*.item_id' => ['required', 'uuid', 'distinct', Rule::exists('items', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'items.*.quantity_per_test' => ['required', 'numeric', 'gt:0', 'max:99999'],
        ]);

        DB::transaction(function () use ($t, $data) {
            TestConsumable::query()->where('test_id', $t->id)->delete();
            foreach ($data['items'] as $row) {
                TestConsumable::query()->create(['test_id' => $t->id] + $row);
            }
        });
        $this->auditAction('test_consumables_changed', 'test', $t->id, null, ['items' => count($data['items'])]);

        return $this->ok('Reagent consumption saved.');
    }

    /** @return array<string, mixed> */
    private function rules(?Test $t): array
    {
        $c = $this->companyId();
        $req = $t ? 'sometimes' : 'required';
        $ref = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $c)->whereNull('deleted_at');

        return [
            'code' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9_.\/-]+$/'], 'name' => [$req, 'string', 'max:200'], 'short_name' => ['nullable', 'string', 'max:60'],
            'department_id' => [$req, 'uuid', $ref('departments')], 'category_id' => ['nullable', 'uuid', $ref('test_categories')],
            'kind' => ['sometimes', 'in:lab,imaging,narrative'], 'sample_type_id' => ['nullable', 'uuid', $ref('sample_types')], 'container_id' => ['nullable', 'uuid', $ref('containers')],
            'method_id' => ['nullable', 'uuid', $ref('methods')], 'narrative_template_id' => ['nullable', 'uuid', $ref('narrative_templates')],
            'applicable_sex' => ['sometimes', 'in:any,male,female'], 'sample_volume_ml' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'tat_hours' => ['sometimes', 'integer', 'between:1,2000'], 'fasting_required' => ['sometimes', 'boolean'], 'preparation' => ['nullable', 'string', 'max:2000'],
            'repeat_warning_days' => ['nullable', 'integer', 'between:0,3650'], 'base_price' => ['sometimes', 'numeric', 'min:0', 'max:99999999'], 'is_outsourced' => ['sometimes', 'boolean'], 'is_confidential' => ['sometimes', 'boolean'], 'is_active' => ['sometimes', 'boolean'], 'sort_order' => ['sometimes', 'integer', 'between:0,100000'],
        ];
    }

    /** @param  array<string, mixed>  $d */
    private function prepare(array $d, ?Test $t = null): array
    {
        if (isset($d['code'])) {
            $d['code'] = strtoupper(trim($d['code']));
        }

        $dept = $d['department_id'] ?? $t?->department_id;
        $cat = array_key_exists('category_id', $d) ? $d['category_id'] : $t?->category_id;

        if ($cat !== null && $dept !== null && ! TestCategory::query()->whereKey($cat)->where('department_id', $dept)->exists()) {
            throw ValidationException::withMessages(['category_id' => ['That category belongs to another department.']]);
        }

        $kind = $d['kind'] ?? $t?->kind ?? 'lab';
        if ($kind === 'lab' && ! empty($d['narrative_template_id'])) {
            throw ValidationException::withMessages(['narrative_template_id' => ['Only imaging or narrative tests use a report template.']]);
        }
        if ($kind === 'lab') {
            $d['narrative_template_id'] = null;
        }

        return $d;
    }

    /** @return array<string, mixed> */
    private function summary(Test $t): array
    {
        return [
            'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'kind' => $t->kind, 'department_id' => $t->department_id, 'category_id' => $t->category_id,
            'department' => $t->department?->name, 'category' => $t->category?->name, 'sample_type_id' => $t->sample_type_id, 'sample_type' => $t->sampleType?->name,
            'container_id' => $t->container_id, 'container' => $t->container?->name, 'tat_hours' => $t->tat_hours, 'base_price' => (string) $t->base_price,
            'is_outsourced' => $t->is_outsourced, 'is_active' => $t->is_active,
            'parameters_count' => $t->parameters_count ?? null, 'review_count' => isset($t->review_count) ? (int) $t->review_count : null,
            'range_needed_count' => isset($t->range_needed_count) ? (int) $t->range_needed_count : null,
        ];
    }

    /** @return array<string, mixed> */
    private function parameter(TestParameter $p, $options, $ranges): array
    {
        return [
            'id' => $p->id, 'kind' => $p->kind, 'parent_id' => $p->parent_id, 'code' => $p->code, 'name' => $p->name, 'unit_id' => $p->unit_id, 'unit' => $p->unit?->code,
            'result_type' => $p->result_type, 'decimals' => $p->decimals, 'formula' => $p->formula, 'sort_order' => $p->sort_order, 'is_reportable' => $p->is_reportable,
            'is_active' => $p->is_active, 'allow_default' => $p->allow_default, 'default_value' => $p->default_value,
            'options' => $options->map(fn ($o) => ['label' => $o->label, 'is_abnormal' => $o->is_abnormal])->values(),
            'ranges' => $ranges->map(fn (ReferenceRange $r) => self::range($r))->values(),
        ];
    }

    /** @return array<string, mixed> */
    public static function range(ReferenceRange $r): array
    {
        $n = fn ($v) => $v === null ? null : rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');

        return [
            'id' => $r->id, 'sex' => $r->sex, 'age_min_days' => $r->age_min_days, 'age_max_days' => $r->age_max_days,
            'low' => $n($r->low), 'high' => $n($r->high), 'critical_low' => $n($r->critical_low), 'critical_high' => $n($r->critical_high),
            'text_range' => $r->text_range, 'method_id' => $r->method_id, 'effective_from' => $r->effective_from?->toDateString(), 'effective_to' => $r->effective_to?->toDateString(),
            'needs_review' => $r->condition === 'needs_review', 'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'source_type' => $r->source_type, 'citation' => $r->citation, 'source_year' => $r->source_year, 'verified_from_primary_source' => (bool) $r->verified_from_primary_source,
            'source_badge' => RangeProvenance::badge($r->source_type, $r->source_year === null ? null : (int) $r->source_year, (bool) $r->verified_from_primary_source),
        ];
    }
}
