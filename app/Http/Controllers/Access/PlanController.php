<?php

namespace App\Http\Controllers\Access;

use App\Models\Company;
use App\Services\Access\AccessAudit;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\PlanLimits;
use App\Support\Access\ModuleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends AccessController
{
    /** Company admin: current usage against the plan. */
    public function show(PlanLimits $limits): JsonResponse
    {
        return response()->json(['data' => $limits->usage($this->companyId()) + ['modules' => ModuleCatalog::keys()]]);
    }

    /** Platform admin only: sell / change a company's plan (limits and enabled modules). NULL = unlimited / all modules. */
    public function update(Request $request, string $company, AccessAudit $audit, EffectivePermissions $effective): JsonResponse
    {
        abort_unless($request->user()?->isPlatformAdmin() === true, 403);

        $data = $request->validate([
            'max_users' => ['present', 'nullable', 'integer', 'min:1', 'max:100000'],
            'max_branches' => ['present', 'nullable', 'integer', 'min:1', 'max:10000'],
            'enabled_modules' => ['present', 'nullable', 'array'], 'enabled_modules.*' => ['string', Rule::in(ModuleCatalog::keys()), 'distinct'],
        ]);

        $model = Company::query()->whereKey($company)->firstOrFail();
        $old = $model->only(['max_users', 'max_branches', 'enabled_modules']);
        $model->forceFill($data)->save();
        $effective->flush();
        $audit->log('plan_changed', 'company', $model->id, $old, $data, $model->id);

        return response()->json(['data' => $model->only(['id', 'max_users', 'max_branches', 'enabled_modules'])]);
    }
}
