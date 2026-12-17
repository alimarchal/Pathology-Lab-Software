<?php

namespace App\Http\Controllers\Access;

use App\Models\Branch;
use App\Models\Platform\BrandingProfile;
use App\Services\Access\BranchService;
use App\Services\Access\PlanLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BranchController extends AccessController
{
    public function __construct(private readonly BranchService $branches, private readonly PlanLimits $limits) {}

    public function index(Request $request): Response|JsonResponse
    {
        $company = $this->companyId();
        $staff = DB::table('branch_user')->where('company_id', $company)->selectRaw('branch_id, count(*) as n')->groupBy('branch_id')->pluck('n', 'branch_id');
        $overrides = BrandingProfile::allBranches()->whereNotNull('branch_id')->pluck('id', 'branch_id');

        $props = [
            'branches' => Branch::query()->orderByDesc('is_main')->orderBy('name')->get()->map(fn (Branch $b) => $this->row($b) + [
                'staff_count' => (int) ($staff[$b->id] ?? 0), 'branding_profile_id' => $overrides[$b->id] ?? null,
            ])->values(),
            'price_lists' => $this->priceLists(),
            'plan' => $this->limits->usage($company),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Access/Branches/Index', $props);
    }

    public function show(Request $request, string $branch): Response|JsonResponse
    {
        $model = $this->branches->find($branch);
        $override = BrandingProfile::allBranches()->where('branch_id', $model->id)->first(['id', 'name']);

        $props = [
            'branch' => $this->row($model),
            'staff' => DB::table('branch_user as bu')->join('users as u', 'u.id', '=', 'bu.user_id')->where('bu.branch_id', $model->id)->whereNull('u.deleted_at')
                ->orderBy('u.name')->get(['u.id', 'u.name', 'u.email', 'u.is_active']),
            'users' => DB::table('users')->where('company_id', $this->companyId())->where('account_type', 'staff')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'email']),
            'branding_override' => $override?->only(['id', 'name']),
            'price_lists' => $this->priceLists(),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Access/Branches/Show', $props);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $branch = $this->branches->create($this->validated($request));

        return $this->done($request, 'Branch created.', $this->row($branch), [], 201);
    }

    public function update(Request $request, string $branch): JsonResponse|RedirectResponse
    {
        $model = $this->branches->find($branch);
        $this->branches->update($model, $this->validated($request, $model));

        return $this->done($request, 'Branch updated.');
    }

    public function close(Request $request, string $branch): JsonResponse|RedirectResponse
    {
        $this->branches->close($this->branches->find($branch));

        return $this->done($request, 'Branch closed.');
    }

    public function reopen(Request $request, string $branch): JsonResponse|RedirectResponse
    {
        $this->branches->reopen($this->branches->find($branch));

        return $this->done($request, 'Branch reopened.');
    }

    public function syncStaff(Request $request, string $branch): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['user_ids' => ['present', 'array', 'max:500'], 'user_ids.*' => ['uuid', 'distinct']]);
        $this->branches->syncStaff($this->branches->find($branch), $data['user_ids']);

        return $this->done($request, 'Branch staff updated.');
    }

    public function createBranding(Request $request, string $branch): JsonResponse|RedirectResponse
    {
        $profile = $this->branches->createBrandingOverride($this->branches->find($branch), $request->user());

        return $this->done($request, 'Branch branding override ready. Edit it in Branding.', ['branding_profile_id' => $profile->id]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Branch $branch = null): array
    {
        $company = $this->companyId();
        $sometimes = $branch === null ? ['required'] : ['sometimes', 'required'];

        return $request->validate([
            'code' => [...$sometimes, 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('branches', 'code')->where('company_id', $company)->whereNull('deleted_at')->ignore($branch?->id)],
            'name' => [...$sometimes, 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:100'],
            'numbering_prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9]+$/'],
            'price_list_id' => ['nullable', 'uuid', Rule::exists('price_lists', 'id')->where('company_id', $company)->whereNull('deleted_at')],
        ]);
    }

    /** @return array<string, mixed> */
    private function row(Branch $b): array
    {
        return $b->only(['id', 'code', 'name', 'phone', 'email', 'address', 'city', 'numbering_prefix', 'price_list_id', 'is_main', 'is_active']) + ['closed_at' => $b->closed_at?->toIso8601String()];
    }

    /** @return list<array{id: string, name: string}> */
    private function priceLists(): array
    {
        return DB::table('price_lists')->where('company_id', $this->companyId())->whereNull('deleted_at')->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->all();
    }
}
