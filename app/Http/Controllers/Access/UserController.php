<?php

namespace App\Http\Controllers\Access;

use App\Http\Requests\Access\StoreUserRequest;
use App\Http\Requests\Access\UpdateUserRequest;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\PlanLimits;
use App\Services\Access\UserAccessService;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class UserController extends AccessController
{
    public function __construct(private readonly UserAccessService $service, private readonly EffectivePermissions $effective, private readonly PlanLimits $limits) {}

    public function index(Request $request): Response|JsonResponse
    {
        $company = $this->companyId();

        $users = QueryBuilder::for(User::query()->forCompany($company)->where('account_type', 'staff'))
            ->allowedFilters(
                AllowedFilter::partial('name'), AllowedFilter::partial('email'),
                AllowedFilter::exact('is_active'),
                AllowedFilter::callback('role', fn ($q, $v) => $q->whereIn('users.id', DB::table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')->where('r.company_id', $this->companyId())->where('r.name', $v)->select('mhr.model_id'))),
                AllowedFilter::callback('branch', fn ($q, $v) => $q->whereIn('users.id', DB::table('branch_user')->where('company_id', $this->companyId())->where('branch_id', $v)->select('user_id'))),
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where('users.name', 'ilike', "%{$v}%")->orWhere('users.email', 'ilike', "%{$v}%"))),
            )
            ->allowedSorts('name', 'email', 'last_login_at', 'created_at')
            ->defaultSort('name')
            ->paginate(min((int) $request->integer('per_page', 25), 100))->withQueryString();

        $ids = $users->pluck('id');
        $roles = DB::table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')->whereIn('mhr.model_id', $ids)->where('r.company_id', $company)->get(['mhr.model_id', 'r.name'])->groupBy('model_id');
        $branches = DB::table('branch_user as bu')->join('branches as b', 'b.id', '=', 'bu.branch_id')->whereIn('bu.user_id', $ids)->get(['bu.user_id', 'b.id', 'b.name', 'b.code'])->groupBy('user_id');

        $users->through(fn (User $u) => $this->row($u, ($roles[$u->id] ?? collect())->pluck('name')->sort()->values()->all(), ($branches[$u->id] ?? collect())->map(fn ($b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name])->values()->all()));

        $props = [
            'users' => $users,
            'filters' => $request->query('filter', []),
            'roles' => DB::table('roles')->where('company_id', $company)->whereNotIn('name', ['Patient', 'Referring Doctor'])->orderBy('name')->get(['id', 'name']),
            'branches' => $this->branchOptions(),
            'plan' => $this->limits->usage($company),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Access/Users/Index', $props);
    }

    public function show(Request $request, string $user): Response|JsonResponse
    {
        $model = $this->staffUser($user);
        $roles = DB::table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')->where('mhr.model_id', $model->id)->where('r.company_id', $this->companyId())->orderBy('r.name')->get(['r.id', 'r.name']);
        $branches = $model->branches()->orderBy('name')->get(['branches.id', 'branches.code', 'branches.name'])->map->only(['id', 'code', 'name'])->values()->all();

        $props = [
            'user' => $this->row($model, $roles->pluck('name')->all(), $branches) + ['role_ids' => $roles->pluck('id')->all()],
            'overrides' => $this->service->overrides($model),
            'effective' => $this->effective->matrix($model),
            'catalogue' => $this->catalogue(),
            'branches' => $this->branchOptions(),
            'plan' => $this->limits->usage($this->companyId()),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Access/Users/Show', $props);
    }

    public function store(StoreUserRequest $request): JsonResponse|RedirectResponse
    {
        $result = $this->service->create($request->user(), $request->validated());

        // The temporary password is shown exactly once (flash / JSON body); only its hash is stored.
        return $this->done($request, 'User created. Give them the temporary password; they must change it at first sign-in.', [
            'user' => $this->row($result['user'], [], []), 'temp_password' => $result['temp_password'],
        ], ['temp_password' => $result['temp_password'], 'created_user_id' => $result['user']->id], 201);
    }

    public function update(UpdateUserRequest $request, string $user): JsonResponse|RedirectResponse
    {
        $model = $this->service->update($request->user(), $this->staffUser($user), $request->validated());

        return $this->done($request, 'User updated.', ['user' => $this->row($model->refresh(), [], [])]);
    }

    public function deactivate(Request $request, string $user): JsonResponse|RedirectResponse
    {
        $this->service->setActive($request->user(), $this->staffUser($user), false);

        return $this->done($request, 'User deactivated and signed out everywhere.');
    }

    public function activate(Request $request, string $user): JsonResponse|RedirectResponse
    {
        $this->service->setActive($request->user(), $this->staffUser($user), true);

        return $this->done($request, 'User activated.');
    }

    public function resetPassword(Request $request, string $user): JsonResponse|RedirectResponse
    {
        $temp = $this->service->resetPassword($request->user(), $this->staffUser($user));

        return $this->done($request, 'Password reset. The user must change it at next sign-in.', ['temp_password' => $temp], ['temp_password' => $temp]);
    }

    public function syncRoles(Request $request, string $user): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['role_ids' => ['required', 'array', 'min:1', 'max:10'], 'role_ids.*' => ['uuid', 'distinct']]);
        $this->service->syncRoles($request->user(), $this->staffUser($user), $data['role_ids']);

        return $this->done($request, 'Roles updated.');
    }

    public function syncBranches(Request $request, string $user): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'branch_ids' => ['required', 'array', 'min:1', 'max:200'], 'branch_ids.*' => ['uuid', 'distinct'], 'default_branch_id' => ['nullable', 'uuid'],
        ]);
        $this->service->syncBranches($request->user(), $this->staffUser($user), $data['branch_ids'], $data['default_branch_id'] ?? null);

        return $this->done($request, 'Branch access updated.');
    }

    public function setOverrides(Request $request, string $user): JsonResponse|RedirectResponse
    {
        $names = Rule::in(PermissionCatalog::all());
        $data = $request->validate([
            'grants' => ['present', 'array', 'max:300'], 'grants.*' => ['string', $names],
            'denies' => ['present', 'array', 'max:300'], 'denies.*.permission' => ['required', 'string', $names], 'denies.*.reason' => ['nullable', 'string', 'max:255'],
        ]);
        $result = $this->service->setOverrides($request->user(), $this->staffUser($user), $data['grants'], $data['denies']);

        return $this->done($request, 'Permission overrides saved.', $result);
    }

    /** JSON: every permission with allowed / why, grouped (the "effective permissions" screen). */
    public function effective(string $user): JsonResponse
    {
        $model = $this->staffUser($user);

        return response()->json(['data' => ['user_id' => $model->id, 'allowed' => $this->effective->names($model), 'groups' => $this->effective->matrix($model)]]);
    }

    /** JSON: "why can / can't this user do X?" */
    public function why(string $user, string $permission): JsonResponse
    {
        abort_unless(in_array($permission, PermissionCatalog::all(), true), 404);

        return response()->json(['data' => $this->effective->explain($this->staffUser($user), $permission)]);
    }

    /** @return array<string, mixed> */
    private function row(User $u, array $roles, array $branches): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'is_active' => (bool) $u->is_active,
            'default_branch_id' => $u->default_branch_id, 'discount_limit_percent' => $u->discount_limit_percent, 'cash_shift_rule' => $u->cash_shift_rule,
            'must_change_password' => (bool) $u->must_change_password, 'two_factor_enabled' => $u->hasTwoFactorEnabled(),
            'last_login_at' => $u->last_login_at?->toIso8601String(), 'created_at' => $u->created_at?->toIso8601String(),
            'roles' => $roles, 'branches' => $branches,
        ];
    }
}
