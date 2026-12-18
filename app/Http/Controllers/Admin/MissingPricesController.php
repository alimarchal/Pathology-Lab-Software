<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\Test;
use App\Services\Catalog\MissingPrices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** "Missing prices": every active test nobody has priced yet, with inline price entry. Never invents a price; a human types each one. */
class MissingPricesController extends AdminController
{
    public function __construct(private readonly MissingPrices $missing) {}

    public function page(Request $request): Response
    {
        return Inertia::render('Admin/Catalog/MissingPrices', ['count' => $this->missing->count(), 'can' => ['price_lists.manage' => true, 'price_lists.view' => $request->user()->can('price_lists.view')]]);
    }

    public function index(Request $request): JsonResponse
    {
        $base = $this->missing->query()->leftJoin('departments as dp', 'dp.id', '=', 'tests.department_id')->select(['tests.id', 'tests.code', 'tests.name', 'tests.kind', 'tests.department_id', 'tests.base_price', 'dp.name as department']);

        $page = QueryBuilder::for($base)
            ->allowedFilters(
                AllowedFilter::exact('department_id', 'tests.department_id'), AllowedFilter::exact('kind', 'tests.kind'),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('tests.name', 'ilike', '%'.addcslashes((string) $v, '\\%_').'%')->orWhere('tests.code', 'ilike', '%'.addcslashes((string) $v, '\\%_').'%'))),
            )
            ->allowedSorts('name', 'code', 'kind')
            ->allowedIncludes()
            ->defaultSort('name')
            ->paginate($this->perPage($request, 50))->withQueryString();

        return response()->json($page);
    }

    public function update(Request $request, string $test): JsonResponse
    {
        $data = $request->validate(['price' => ['required', 'numeric', 'gt:0', 'max:99999999']]);
        $model = Test::query()->findOrFail($test);
        $this->missing->setPrice($model, $data['price'], $request->user());

        return $this->ok('Price saved.', ['id' => $model->id, 'remaining' => $this->missing->count()]);
    }
}
