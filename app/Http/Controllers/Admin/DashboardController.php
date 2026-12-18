<?php

namespace App\Http\Controllers\Admin;

use App\Models\Branch;
use App\Services\Access\EffectivePermissions;
use App\Services\Admin\DashboardService;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\Catalog\MissingPrices;
use App\Services\Catalog\RangeCoverage;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Role-aware dashboard: Inertia page for browsers, the same figures as JSON for filter changes. */
class DashboardController extends AdminController
{
    public function __construct(private readonly DashboardService $service) {}

    public function page(Request $request): Response|JsonResponse
    {
        $data = $this->data($request);

        return $request->expectsJson() ? response()->json($data) : Inertia::render('Dashboard', ['stats' => $data, 'branches' => $this->branches($request), 'missing_prices' => $request->user()->can('price_lists.manage') ? app(MissingPrices::class)->count() : null,
            'clinical_signoff' => $request->user()->can('catalog.clinical_signoff') ? app(ClinicalSignoffService::class)->hint((string) app(CurrentTenant::class)->companyId()) : null,
            'range_coverage' => $request->user()->can('catalog.ranges_import') ? app(RangeCoverage::class)->summary((string) app(CurrentTenant::class)->companyId()) : null]);
    }

    public function data(Request $request): array
    {
        $v = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'branch_id' => ['nullable', 'uuid']]);
        $user = $request->user();
        $perms = app(EffectivePermissions::class)->names($user);

        return $this->service->build($user, $v['from'] ?? null, $v['to'] ?? null, $v['branch_id'] ?? null, $perms);
    }

    public function json(Request $request): JsonResponse
    {
        return response()->json($this->data($request));
    }

    /** @return list<array{id: string, name: string}> */
    private function branches(Request $request): array
    {
        $ids = app(CurrentTenant::class)->accessibleBranchIds();

        return Branch::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all();
    }
}
