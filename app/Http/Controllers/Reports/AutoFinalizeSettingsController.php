<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\UpdateAutoFinalizeRequest;
use App\Services\Reports\AutoFinalizeService;
use App\Services\Reports\ReportAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Issue a report as soon as its own lines are approved: company default (off), per-branch override, per-department override. */
class AutoFinalizeSettingsController extends Controller
{
    public function __construct(private readonly AutoFinalizeService $auto, private readonly CurrentTenant $tenant) {}

    public function show(Request $request): JsonResponse
    {
        $companyId = (string) $this->tenant->companyId();
        $branchId = $request->query('branch_id');
        abort_if($branchId !== null && ! in_array($branchId, $this->tenant->accessibleBranchIds(), true), 404);

        [$companyDefault, $companyDept] = $this->auto->settings($companyId, null);
        [$default, $dept] = $this->auto->settings($companyId, $branchId);
        $departments = DB::table('departments')->where('company_id', $companyId)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']);

        return response()->json(['data' => [
            'company_default' => $companyDefault, 'effective_default' => $default,
            'departments' => $departments->map(fn ($d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name, 'company_override' => $companyDept[$d->id] ?? null, 'effective_override' => $dept[$d->id] ?? null, 'effective' => $dept[$d->id] ?? $default])->values(),
        ]]);
    }

    public function update(UpdateAutoFinalizeRequest $request, ReportAudit $audit): JsonResponse
    {
        $d = $request->validated();
        $companyId = (string) $this->tenant->companyId();

        DB::transaction(function () use ($d, $companyId, $audit) {
            $this->auto->put($companyId, $d['branch_id'] ?? null, $d['department_id'] ?? null, $d['enabled']);
            $audit->custom($companyId, $d['branch_id'] ?? null, 'report_auto_finalize_changed', 'settings', $d['department_id'] ?? $companyId, null, ['enabled' => $d['enabled'], 'department_id' => $d['department_id'] ?? null]);
        });

        return $this->show($request);
    }
}
