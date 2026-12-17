<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BranchSwitchController extends Controller
{
    public function __invoke(Request $request, CurrentTenant $tenant, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['branch_id' => ['present', 'nullable', 'integer']]);
        $user = $request->user();
        $branchId = $data['branch_id'];

        if ($branchId === null) {
            // "All branches" view is only for users who may see every branch of the company.
            if (! $user->can('branches.view_all')) {
                throw ValidationException::withMessages(['branch_id' => 'You cannot view all branches.']);
            }
        } elseif (! in_array($branchId, $tenant->accessibleBranchIds($user), true)) {
            throw ValidationException::withMessages(['branch_id' => 'You do not have access to this branch.']);
        }

        $previous = $request->session()->get('current_branch_id');
        $request->session()->put('current_branch_id', $branchId);

        $companyId = $tenant->companyId();

        if ($companyId !== null) {
            $audit->custom(
                $companyId, $branchId, 'branch_switch',
                $branchId === null ? $user->getMorphClass() : 'branch', $branchId ?? $user->getKey(),
                ['branch_id' => $previous], ['branch_id' => $branchId],
            );
        }

        return back();
    }
}
