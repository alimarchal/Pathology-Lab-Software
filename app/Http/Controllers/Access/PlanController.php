<?php

namespace App\Http\Controllers\Access;

use App\Models\Company;
use App\Services\Access\AccessAudit;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\PlanLimits;
use App\Support\Access\ModuleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends AccessController
{
    /** Company admin: current usage against the plan. */
    public function show(Request $request, PlanLimits $limits): JsonResponse|Response
    {
        $data = $limits->usage($this->companyId()) + ['modules' => ModuleCatalog::keys()];

        if ($request->expectsJson()) {
            return response()->json(['data' => $data]);
        }

        // browsers get the read-only "Company and plan" page (Settings hub card); the figures are the same
        $company = DB::table('companies')->where('id', $this->companyId())->first(['name', 'currency', 'timezone', 'locale']);

        return Inertia::render('Access/Plan', ['plan' => $data, 'company' => ['name' => $company->name ?? '', 'currency' => $company->currency ?? '', 'timezone' => $company->timezone ?? '', 'locale' => $company->locale ?? '']]);
    }

    /** Platform admin only: sell / change a company's plan (limits and enabled modules). NULL = unlimited / all modules. */
    public function update(Request $request, string $company, AccessAudit $audit, EffectivePermissions $effective, PlanLimits $limits): JsonResponse
    {
        abort_unless($request->user()?->isPlatformAdmin() === true, 403);

        $data = $request->validate([
            'max_users' => ['present', 'nullable', 'integer', 'min:1', 'max:100000'],
            'max_branches' => ['present', 'nullable', 'integer', 'min:1', 'max:10000'],
            'enabled_modules' => ['present', 'nullable', 'array'], 'enabled_modules.*' => ['string', Rule::in(ModuleCatalog::keys()), 'distinct'],
        ]);

        $model = Company::query()->whereKey($company)->firstOrFail();

        // a cap below what the company already uses would lock it out of its own data: refuse it with the current usage in the message
        $used = $limits->usage($model->id);
        $errors = [];

        if ($data['max_users'] !== null && $data['max_users'] < $used['users']['used']) {
            $errors['max_users'] = "This company already has {$used['users']['used']} active users. Deactivate some first or set a higher cap.";
        }

        if ($data['max_branches'] !== null && $data['max_branches'] < $used['branches']['used']) {
            $errors['max_branches'] = "This company already has {$used['branches']['used']} active branches. Deactivate some first or set a higher cap.";
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $old = $model->only(['max_users', 'max_branches', 'enabled_modules']);
        $model->forceFill($data)->save();
        $effective->flush();
        $audit->log('plan_changed', 'company', $model->id, $old, $data, $model->id);

        return response()->json(['data' => $model->only(['id', 'max_users', 'max_branches', 'enabled_modules'])]);
    }
}
