<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\Package;
use App\Models\Catalog\PackageItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Packages / profiles: header, price, and the ordered list of tests inside. */
class PackageController extends AdminController
{
    public function index(Request $request): JsonResponse
    {
        $page = QueryBuilder::for(Package::query()->withCount('packageItems'))
            ->allowedFilters(AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::exact('is_active'),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('name', 'ilike', "%{$v}%")->orWhere('code', 'ilike', "%{$v}%"))),
                AllowedFilter::callback('price_min', fn ($q, $v) => $q->where('price', '>=', (float) $v)), AllowedFilter::callback('price_max', fn ($q, $v) => $q->where('price', '<=', (float) $v)))
            ->allowedSorts('name', 'code', 'price', 'created_at')->defaultSort('name')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (Package $p) => $this->row($p) + ['items_count' => $p->package_items_count]);

        return response()->json($page);
    }

    public function show(string $package): JsonResponse
    {
        $p = Package::query()->findOrFail($package);
        $items = PackageItem::query()->where('package_id', $p->id)->join('tests', 'tests.id', '=', 'package_items.test_id')->orderBy('package_items.sort_order')
            ->get(['package_items.test_id', 'tests.code', 'tests.name', 'tests.base_price']);

        return response()->json(['data' => $this->row($p) + ['tests' => $items->map(fn ($i) => ['test_id' => $i->test_id, 'code' => $i->code, 'name' => $i->name, 'base_price' => (string) $i->base_price])->values(), 'tests_total' => (string) $items->sum('base_price')]]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules(null));

        try {
            $p = DB::transaction(function () use ($d) {
                $p = Package::query()->create(collect($d)->except('test_ids')->all() + []);
                $this->syncTests($p, $d['test_ids'] ?? []);

                return $p;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Package created.', $this->row($p->refresh()), 201);
    }

    public function update(Request $request, string $package): JsonResponse
    {
        $p = Package::query()->findOrFail($package);
        $d = $request->validate($this->rules($p));

        try {
            DB::transaction(function () use ($p, $d) {
                $p->fill(collect($d)->except('test_ids')->all())->save();
                if (array_key_exists('test_ids', $d)) {
                    $this->syncTests($p, $d['test_ids']);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Package saved.', $this->row($p->refresh()));
    }

    public function destroy(string $package): JsonResponse
    {
        $p = Package::query()->findOrFail($package);

        if (DB::table('order_items')->forCompany()->where('package_id', $p->id)->exists()) {
            return response()->json(['message' => 'This package has been ordered. Deactivate it instead of deleting.', 'reason' => 'in_use'], 409);
        }

        DB::transaction(function () use ($p) {
            PackageItem::query()->where('package_id', $p->id)->delete();
            DB::table('price_list_items')->forCompany()->where('package_id', $p->id)->delete();
            $p->delete();
        });

        return $this->ok('Package deleted.');
    }

    /** @param  list<string>  $ids */
    private function syncTests(Package $p, array $ids): void
    {
        PackageItem::query()->where('package_id', $p->id)->delete();
        foreach (array_values($ids) as $i => $id) {
            PackageItem::query()->create(['package_id' => $p->id, 'test_id' => $id, 'sort_order' => $i + 1]);
        }
    }

    /** @return array<string, mixed> */
    private function rules(?Package $p): array
    {
        $req = $p ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9_.\/-]+$/'], 'name' => [$req, 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:99999999'], 'is_active' => ['sometimes', 'boolean'],
            'test_ids' => [$p ? 'sometimes' : 'required', 'array', 'min:1', 'max:200'], 'test_ids.*' => ['uuid', 'distinct', Rule::exists('tests', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
        ];
    }

    /** @return array<string, mixed> */
    private function row(Package $p): array
    {
        return ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'description' => $p->description, 'price' => (string) $p->price, 'is_active' => $p->is_active];
    }
}
