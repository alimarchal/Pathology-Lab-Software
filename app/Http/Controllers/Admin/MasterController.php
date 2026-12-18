<?php

namespace App\Http\Controllers\Admin;

use App\Support\Admin\MasterDefinition;
use App\Support\Admin\Masters;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\QueryBuilder;

/** Generic CRUD for every resource in {@see Masters}: permission per route, Spatie allow-lists, soft delete with an "in use" guard. */
class MasterController extends AdminController
{
    public function index(Request $request): JsonResponse
    {
        $def = Masters::get((string) $request->route('master'));
        $tenant = app(CurrentTenant::class);
        $query = $def->branchScoped ? $def->model::allBranches()->whereIn('branch_id', $tenant->accessibleBranchIds()) : $def->model::query();

        $page = QueryBuilder::for($query->with($def->with))
            ->allowedFilters(...($def->filters)())
            ->allowedSorts(...$def->sorts)
            ->defaultSort($def->defaultSort)
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (Model $m) => $this->row($def, $m));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        $def = Masters::get((string) $request->route('master'));
        $data = $this->normalise($def, $request->validate(($def->rules)(null, $this->companyId())));
        $tenant = app(CurrentTenant::class);

        try {
            $model = DB::transaction(function () use ($def, $data, $tenant) {
                $make = function () use ($def, $data) {
                    $model = new ($def->model);
                    if ($def->saving) {
                        ($def->saving)($model, $data);
                    }
                    $model->fill($data)->save();

                    return $model;
                };

                return $def->branchScoped ? $tenant->runAs($this->companyId(), $data['branch_id'], $make) : $make();
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, $this->uniqueField($def));
        }

        $this->audit($model, 'created', null, $model->getAttributes());

        return $this->ok("{$def->label}: created.", $this->row($def, $model->refresh()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $def = Masters::get((string) $request->route('master'));
        $model = $this->find($def, $id);
        $data = $this->normalise($def, $request->validate(($def->rules)($model, $this->companyId())));
        $old = $model->only(array_keys($data));

        try {
            DB::transaction(function () use ($def, $model, $data) {
                if ($def->saving) {
                    ($def->saving)($model, $data);
                }
                $model->fill($data)->save();
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, $this->uniqueField($def));
        }

        $this->audit($model, 'updated', $old, $model->only(array_keys($data)));

        return $this->ok("{$def->label}: saved.", $this->row($def, $model->refresh()));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $def = Masters::get((string) $request->route('master'));
        $model = $this->find($def, $id);

        foreach ($def->usage as [$table, $column, $soft]) {
            $used = DB::table($table)->forCompany()->where($column, $model->getKey())->when($soft ?? false, fn ($q) => $q->whereNull('deleted_at'))->exists();

            if ($used) {
                return response()->json(['message' => "This {$def->label} entry is in use. Deactivate it instead of deleting.", 'reason' => 'in_use'], 409);
            }
        }

        if ($def->slug === 'qc-materials') {
            DB::table('qc_targets')->forCompany()->where('material_id', $model->getKey())->delete();
        }

        $old = $model->getAttributes();
        $model->delete();
        $this->audit($model, 'deleted', $old);

        return $this->ok("{$def->label}: deleted.");
    }

    private function find(MasterDefinition $def, string $id): Model
    {
        $query = $def->branchScoped ? $def->model::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds()) : $def->model::query();

        return $query->with($def->with)->whereKey($id)->firstOrFail();
    }

    /** @param  array<string, mixed>  $data */
    private function normalise(MasterDefinition $def, array $data): array
    {
        foreach ($def->upper as $col) {
            if (isset($data[$col])) {
                $data[$col] = strtoupper(trim((string) $data[$col]));
            }
        }

        return $data;
    }

    private function uniqueField(MasterDefinition $def): string
    {
        return in_array('code', $def->columns, true) ? 'code' : (in_array('sku', $def->columns, true) ? 'sku' : 'name');
    }

    /** @return array<string, mixed> */
    private function row(MasterDefinition $def, Model $m): array
    {
        $m->loadMissing($def->with);

        return $m->only($def->columns) + ($def->present ? ($def->present)($m) : []);
    }
}
