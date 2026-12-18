<?php

namespace App\Http\Middleware;

use App\Services\Platform\CompanyLifecycle;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * API counterpart of ResolveTenant (no session): binds the Spatie team (= company) and the working branch. The branch is the optional
 * `X-Branch-Id` header (must be one the user may use) or else the user's default branch. Inactive users are rejected even with a valid token.
 */
class ResolveApiTenant
{
    public function __construct(private CurrentTenant $tenant, private PermissionRegistrar $registrar) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->tenant->user();

        if ($user === null || ! $user->is_active || $user->deleted_at !== null) {
            $user?->currentAccessToken()?->delete();

            return response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Unauthenticated.', 'status' => 401]], 401);
        }

        if ($user->company_id !== null && ! CompanyLifecycle::isActive($user->company_id)) {
            return response()->json(['error' => ['code' => 'company_suspended', 'message' => CompanyLifecycle::message(), 'status' => 403]], 403);
        }

        $companyId = $this->tenant->companyId();
        $this->registrar->setPermissionsTeamId($companyId);

        if ($companyId !== null) {
            $allowed = $this->tenant->accessibleBranchIds($user);
            $requested = $request->header('X-Branch-Id');

            if ($requested !== null && ! in_array($requested, $allowed, true)) {
                return response()->json(['error' => ['code' => 'forbidden', 'message' => 'You do not have access to that branch.', 'status' => 403]], 403);
            }

            $current = $requested ?? (in_array($user->default_branch_id, $allowed, true) ? $user->default_branch_id : ($allowed[0] ?? null));
            $this->tenant->setBranchId($current);

            // API calls have no "all branches" switch: no usable branch means nothing branch-level is visible
            if ($current === null) {
                $this->tenant->lockOutOfBranches();
            }
        }

        return $next($request);
    }
}
