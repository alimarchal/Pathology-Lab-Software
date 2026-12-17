<?php

namespace App\Http\Controllers\Access;

use App\Services\Access\RoleService;
use App\Support\Access\NavBuilder;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends AccessController
{
    public function __construct(private readonly RoleService $roles) {}

    public function index(Request $request): Response|JsonResponse
    {
        $props = ['roles' => $this->roles->list(), 'catalogue' => $this->catalogue(), 'landings' => $this->landings()];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Access/Roles/Index', $props);
    }

    public function show(Request $request, string $role): Response|JsonResponse
    {
        $model = $this->roles->find($role);
        $props = ['role' => collect($this->roles->list())->firstWhere('id', $model->id), 'catalogue' => $this->catalogue(), 'landings' => $this->landings()];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Access/Roles/Show', $props);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('roles', 'name')->where('company_id', $this->companyId())->where('guard_name', 'web')],
            'description' => ['nullable', 'string', 'max:255'],
            'landing' => ['nullable', Rule::in($this->landingKeys())],
            'permissions' => ['sometimes', 'array', 'max:300'], 'permissions.*' => ['string', Rule::in(PermissionCatalog::all())],
            'clone_from' => ['nullable', 'uuid'],
        ]);
        $role = $this->roles->create($request->user(), $data);

        return $this->done($request, 'Role created.', ['id' => $role->id, 'name' => $role->name], [], 201);
    }

    public function update(Request $request, string $role): JsonResponse|RedirectResponse
    {
        $model = $this->roles->find($role);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('roles', 'name')->where('company_id', $this->companyId())->where('guard_name', 'web')->ignore($model->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'landing' => ['sometimes', 'nullable', Rule::in($this->landingKeys())],
            'permissions' => ['sometimes', 'array', 'max:300'], 'permissions.*' => ['string', Rule::in(PermissionCatalog::all())],
        ]);
        $this->roles->update($request->user(), $model, $data);

        return $this->done($request, 'Role updated.');
    }

    public function destroy(Request $request, string $role): JsonResponse|RedirectResponse
    {
        $this->roles->delete($this->roles->find($role));

        return $this->done($request, 'Role deleted.');
    }

    /** JSON: the grouped permission checklist for the role editor. */
    public function catalogueJson(): JsonResponse
    {
        return response()->json(['data' => $this->catalogue()]);
    }

    /** @return list<string> */
    private function landingKeys(): array
    {
        return array_values(array_diff(array_keys(NavBuilder::LANDINGS), ['portal']));
    }

    /** @return list<array{key: string, label: string}> */
    private function landings(): array
    {
        return collect($this->landingKeys())->map(fn ($k) => ['key' => $k, 'label' => NavBuilder::LANDINGS[$k]['label']])->all();
    }
}
