<?php

namespace App\Http\Controllers\Admin;

use App\Models\Branch;
use App\Services\Access\EffectivePermissions;
use App\Services\Admin\DashboardInsights;
use App\Services\Admin\DashboardService;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\Catalog\MissingPrices;
use App\Services\Catalog\RangeCoverage;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Role-aware dashboard: Inertia page for browsers, the same figures as JSON (all accessible branches unless branch_id is given). */
class DashboardController extends AdminController
{
    public function __construct(private readonly DashboardService $service) {}

    /** The page follows the branch chosen in the sidebar, like every list its numbers open; `branch_id=all` = all branches this user may use. */
    public function page(Request $request): Response|JsonResponse
    {
        $tenant = app(CurrentTenant::class);
        $data = $this->data($request, $tenant->branchId());

        if ($request->expectsJson()) {
            return response()->json($data);
        }

        $company = (string) $tenant->companyId();
        $user = $request->user();

        return Inertia::render('Dashboard', [
            'stats' => $data,
            'branches' => $this->branches($request),
            // set-up work, only for whoever can do it
            'missing_prices' => $user->can('price_lists.manage') ? app(MissingPrices::class)->count() : null,
            'clinical_signoff' => $user->can('catalog.clinical_signoff') ? app(ClinicalSignoffService::class)->hint($company) : null,
            'range_coverage' => $user->can('catalog.ranges_import') ? app(RangeCoverage::class)->summary($company) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function data(Request $request, ?string $defaultBranch = null): array
    {
        $v = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'branch_id' => ['nullable', $request->query('branch_id') === 'all' ? 'string' : 'uuid']]);
        $user = $request->user();
        $branch = $v['branch_id'] ?? $defaultBranch;

        return $this->service->build($user, $v['from'] ?? null, $v['to'] ?? null, $branch === 'all' ? null : $branch, app(EffectivePermissions::class)->names($user));
    }

    /** The same figures as JSON; `insights=1` adds the extra charts to `sections` (the page asks for them only when they are opened). */
    public function json(Request $request, DashboardInsights $insights): JsonResponse
    {
        $data = $this->data($request);
        if ($request->boolean('insights')) {
            $user = $request->user();
            $all = app(CurrentTenant::class)->accessibleBranchIds($user);
            $data['sections'] += $insights->build($data['branch_id'] === null ? $all : [$data['branch_id']], $all, app(EffectivePermissions::class)->names($user), $data['range']);
        }

        return response()->json($data);
    }

    /** @return list<array{id: string, name: string}> */
    private function branches(Request $request): array
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds();

        return Branch::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all();
    }
}
