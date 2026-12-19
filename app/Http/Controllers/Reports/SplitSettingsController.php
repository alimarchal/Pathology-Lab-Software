<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\UpdateSplitSettingRequest;
use App\Services\Reports\ReportAudit;
use App\Services\Reports\Split\ReportGrouper;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** How a visit is printed: combined | by_department | per_test. Company default, per-branch override, per-department override. */
class SplitSettingsController extends Controller
{
    public function __construct(private readonly ReportGrouper $grouper, private readonly CurrentTenant $tenant) {}

    public function show(Request $request): JsonResponse
    {
        $companyId = (string) $this->tenant->companyId();
        $branchId = $request->query('branch_id');
        abort_if($branchId !== null && ! in_array($branchId, $this->tenant->accessibleBranchIds(), true), 404);

        [$companyGeneral, $companyDept] = $this->grouper->settings($companyId, null);
        [$general, $dept] = $this->grouper->settings($companyId, $branchId);
        $departments = DB::table('departments')->where('company_id', $companyId)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']);

        return response()->json(['data' => [
            'modes' => ReportGrouper::MODES, 'company_default' => $companyGeneral, 'effective_default' => $general, 'built_in_default' => ReportGrouper::DEFAULT_MODE,
            'separate_by_default' => ReportGrouper::SEPARATE_MODALITIES,
            'departments' => $departments->map(fn ($d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'company_override' => $companyDept[$d->id] ?? null, 'effective_override' => $dept[$d->id] ?? null])->values(),
        ]]);
    }

    public function update(UpdateSplitSettingRequest $request, ReportAudit $audit): JsonResponse
    {
        $d = $request->validated();
        $companyId = (string) $this->tenant->companyId();

        DB::transaction(function () use ($d, $companyId, $audit) {
            $this->grouper->put($companyId, $d['branch_id'] ?? null, $d['department_id'] ?? null, $d['mode'] ?? null);
            $audit->custom($companyId, $d['branch_id'] ?? null, 'report_split_changed', 'settings', $d['department_id'] ?? $companyId, null, ['mode' => $d['mode'] ?? null, 'department_id' => $d['department_id'] ?? null]);
        });

        return $this->show($request);
    }
}
