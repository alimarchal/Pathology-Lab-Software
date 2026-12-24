<?php

namespace App\Http\Controllers\Admin;

use App\Models\Branch;
use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\Test;
use App\Models\Inventory\Instrument;
use App\Support\Admin\Masters;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Small id/name lookups feeding dropdowns and async selects of the back-office forms; each gated by the view permission of its source. */
class LookupController extends AdminController
{
    private const MASTER = [
        'departments' => 'departments', 'categories' => 'categories', 'sample-types' => 'sample-types', 'containers' => 'containers', 'units' => 'units', 'methods' => 'methods',
        'price-lists' => 'price-lists', 'suppliers' => 'suppliers', 'items' => 'items', 'referrers' => 'referrers', 'collection-centres' => 'collection-centres',
        'corporate-clients' => 'corporate-clients', 'rejection-reasons' => 'rejection-reasons', 'qc-materials' => 'qc-materials',
    ];

    /** Lists another screen fills one dropdown from: whoever may use that screen reads the names, without the right to the master itself. */
    private const ALSO_READ_BY = ['departments' => ['accounting.journal_create', 'tests.view', 'instruments.view'], 'sample-types' => ['tests.view']];

    /** Plain id/name lists the catalog screens (range review, narrative templates, test editor) fill their dropdowns from; read by whoever works in those screens. */
    private const CATALOG_SUPPORT = ['departments', 'categories', 'sample-types', 'containers', 'units', 'methods'];

    public function __invoke(Request $request, string $name): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $limit = max(1, min((int) $request->integer('limit', 30), 100));
        $user = $request->user();

        if (isset(self::MASTER[$name])) {
            $def = Masters::get(self::MASTER[$name]);
            abort_unless($user->can($def->perms['view']) || (in_array($name, self::CATALOG_SUPPORT, true) && $user->canAny(['tests.update', 'narrative_templates.view', 'results.approve'])) || $user->canAny(self::ALSO_READ_BY[$name] ?? []), 403);
            $query = $def->branchScoped ? $def->model::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds()) : $def->model::query();
            $col = in_array('name', $def->columns, true) ? 'name' : $def->columns[0];
            $query->when($q !== '', fn ($w) => $w->where($col, 'ilike', "%{$q}%"))->orderBy($col)->limit($limit);
            if ($name === 'categories' && ($d = $request->query('department_id'))) {
                $query->where('department_id', $d);
            }
            $rows = $query->get()->map(fn ($m) => ['id' => $m->id, 'name' => (string) $m->{$col}, 'code' => $m->code ?? $m->sku ?? null])->all();

            return response()->json(['data' => $rows]);
        }

        $rows = match ($name) {
            'tests' => $this->gate($user, 'tests.view', fn () => Test::query()->where('is_active', true)->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', "%{$q}%")->orWhere('code', 'ilike', "%{$q}%")))->orderBy('name')->limit($limit)->get(['id', 'name', 'code'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'code' => $t->code])->all()),
            'instruments' => $this->gate($user, 'instruments.view', fn () => Instrument::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->orderBy('name')->limit($limit)->get(['id', 'name', 'code'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'code' => $t->code])->all()),
            'narrative-templates' => $this->gate($user, 'narrative_templates.view', fn () => NarrativeTemplate::query()->where('is_active', true)->orderBy('name')->limit($limit)->get(['id', 'name', 'code'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'code' => $t->code])->all()),
            'branches' => Branch::query()->whereIn('id', app(CurrentTenant::class)->accessibleBranchIds())->orderBy('name')->get(['id', 'name', 'code'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'code' => $b->code])->all(),
            default => abort(404),
        };

        return response()->json(['data' => $rows]);
    }

    private function gate($user, string $perm, \Closure $fn): array
    {
        abort_unless($user->can($perm), 403);

        return $fn();
    }
}
