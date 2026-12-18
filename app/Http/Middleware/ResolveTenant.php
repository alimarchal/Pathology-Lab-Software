<?php

namespace App\Http\Middleware;

use App\Actions\ActAsCompany;
use App\Models\Company;
use App\Services\Platform\CompanyLifecycle;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every web request after the session starts: binds the Spatie permission team (= company)
 * and the current branch (kept in session, validated against the user's allowed branches).
 */
class ResolveTenant
{
    public function __construct(private CurrentTenant $tenant, private PermissionRegistrar $registrar) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->tenant->user();

        if ($user === null) {
            $this->registrar->setPermissionsTeamId(null);

            return $next($request);
        }

        if (! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        // A suspended company is signed out at once (sessions open before the suspension included); its data is untouched.
        if ($user->company_id !== null && ! CompanyLifecycle::isActive($user->company_id)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['error' => ['code' => 'company_suspended', 'message' => CompanyLifecycle::message()]], 403)
                : redirect()->route('login')->with('error', CompanyLifecycle::message());
        }

        // Platform admins have no company of their own: they only get one through the audited ActAsCompany action.
        if ($user->company_id === null) {
            $acting = $request->session()->get(ActAsCompany::SESSION_KEY);

            if (is_string($acting) && Company::query()->whereKey($acting)->where('is_active', true)->exists()) {
                $this->tenant->setActingCompanyId($acting);
            } else {
                $request->session()->forget(ActAsCompany::SESSION_KEY);
            }
        }

        $companyId = $this->tenant->companyId();
        $this->registrar->setPermissionsTeamId($companyId);

        if ($companyId !== null) {
            $allowed = $this->tenant->accessibleBranchIds($user);
            $stored = $request->session()->get('current_branch_id', 'unset');

            $current = match (true) {
                $stored === null && $user->can('branches.view_all') => null,   // explicit "all branches"
                is_string($stored) && in_array($stored, $allowed, true) => $stored,
                in_array($user->default_branch_id, $allowed, true) => $user->default_branch_id,
                default => $allowed[0] ?? null,
            };

            $request->session()->put('current_branch_id', $current);
            $this->tenant->setBranchId($current);

            if ($current === null && ! $user->can('branches.view_all')) {
                $this->tenant->lockOutOfBranches();   // no branch to work in and not allowed to view all: see nothing branch-level
            }
        }

        return $next($request);
    }
}
