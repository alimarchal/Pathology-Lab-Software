<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\MapRoleRequest;
use App\Http\Requests\Accounting\StoreAccountRequest;
use App\Http\Requests\Accounting\UpdateAccountRequest;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountRole;
use App\Services\Accounting\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class AccountController extends Controller
{
    public function __construct(private readonly AccountService $accounts) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Account::class);

        $list = QueryBuilder::for(Account::query())
            ->allowedFilters(
                AllowedFilter::exact('is_group'), AllowedFilter::exact('is_active'), AllowedFilter::exact('section'), AllowedFilter::exact('parent_id'), AllowedFilter::exact('branch_id'),
                AllowedFilter::exact('department_id'), AllowedFilter::partial('name'), AllowedFilter::partial('code'),
                AllowedFilter::callback('type', fn ($q, $v) => $q->whereHas('type', fn ($t) => $t->whereIn('code', (array) $v))),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('code', 'ilike', "%{$v}%")->orWhere('name', 'ilike', "%{$v}%"))),
            )
            ->allowedSorts('code', 'name', 'created_at')->defaultSort('code')
            ->allowedIncludes('parent', 'type')
            ->paginate(max(1, min((int) $request->integer('per_page', 100), 500)))->withQueryString();

        return response()->json($list->through(fn (Account $a) => $this->present($a)));
    }

    public function show(string $account): JsonResponse
    {
        $a = Account::query()->with(['type', 'parent'])->findOrFail($account);
        Gate::authorize('view', $a);

        return response()->json(['data' => $this->present($a)]);
    }

    public function store(StoreAccountRequest $request): JsonResponse
    {
        Gate::authorize('create', Account::class);

        return response()->json(['message' => 'Account created.', 'data' => $this->present($this->accounts->create($request->validated()))], 201);
    }

    public function update(UpdateAccountRequest $request, string $account): JsonResponse
    {
        $a = Account::query()->findOrFail($account);
        Gate::authorize('update', $a);

        return response()->json(['message' => 'Account updated.', 'data' => $this->present($this->accounts->update($a, $request->validated())->load('type'))]);
    }

    public function roles(): JsonResponse
    {
        Gate::authorize('viewAny', Account::class);

        return response()->json(['data' => AccountRole::query()->with('account:id,code,name')->orderBy('role')->get()->map(fn (AccountRole $r) => [
            'id' => $r->id, 'role' => $r->role, 'branch_id' => $r->branch_id, 'department_id' => $r->department_id, 'account' => $r->account ? $r->account->only(['id', 'code', 'name']) : null,
        ])]);
    }

    public function mapRole(MapRoleRequest $request): JsonResponse
    {
        Gate::authorize('mapRoles', Account::class);
        $d = $request->validated();
        $role = $this->accounts->mapRole($d['role'], $d['account_id'], $d['branch_id'] ?? null, $d['department_id'] ?? null);

        return response()->json(['message' => 'Role mapped.', 'data' => ['id' => $role->id, 'role' => $role->role, 'account_id' => $role->account_id]]);
    }

    /** @return array<string, mixed> */
    private function present(Account $a): array
    {
        return [
            'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'name_ur' => $a->name_ur, 'parent_id' => $a->parent_id, 'type' => $a->relationLoaded('type') ? $a->type->code : null,
            'normal_balance' => $a->normal_balance, 'is_group' => $a->is_group, 'is_contra' => $a->is_contra, 'is_active' => $a->is_active, 'is_system' => $a->is_system,
            'section' => $a->section, 'cash_flow' => $a->cash_flow, 'branch_id' => $a->branch_id, 'department_id' => $a->department_id,
        ];
    }
}
