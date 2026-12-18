<?php

namespace App\Http\Controllers\Access;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Access\Features;
use App\Support\Access\ModuleCatalog;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Base for the Users & Access module. Every screen is reachable as an Inertia page (browser) and every mutation answers JSON when the
 * caller asks for it (Accept: application/json), so the same endpoints serve the React UI and scripted/mobile clients.
 * Lookups are by uuid string inside the current company: another company's id is a plain 404, never a leak.
 */
abstract class AccessController extends Controller
{
    protected function companyId(): string
    {
        return (string) app(CurrentTenant::class)->companyId();
    }

    protected function staffUser(string $id): User
    {
        return User::query()->forCompany($this->companyId())->where('account_type', 'staff')->whereKey($id)->firstOrFail();
    }

    /** @param  array<string, mixed>  $data  JSON body for API callers; $flash keys are flashed for the Inertia redirect */
    protected function done(Request $request, string $message, array $data = [], array $flash = [], int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $data], $status);
        }

        return back()->with(['success' => $message] + $flash);
    }

    /** @return list<array{group: string, label: string, module: ?string, permissions: list<array{name: string, action: string}>}> */
    protected function catalogue(): array
    {
        $out = [];
        $state = InsuranceSettings::stateFor($this->companyId());

        foreach (PermissionCatalog::MODULES as $group => $actions) {
            $moduleOn = ModuleCatalog::permissionEnabled("{$group}.x", $state['modules']);
            $out[] = [
                'group' => $group,
                'label' => ucwords(str_replace('_', ' ', $group)),
                'module' => ModuleCatalog::moduleOf("{$group}.x"),
                // the company's plan (or the Insurance switch) leaves this module out: the group is shown, disabled, with a hint
                'module_enabled' => $moduleOn,
                'permissions' => array_map(fn (string $a) => [
                    'name' => "{$group}.{$a}", 'action' => $a,
                    // false while the module is off OR the owner switched the feature off (Settings > Features)
                    'enabled' => $moduleOn && ! Features::permissionOff("{$group}.{$a}", $state['features_off']),
                ], $actions),
            ];
        }

        return $out;
    }

    /** @return list<array{id: string, code: string, name: string, is_active: bool}> */
    protected function branchOptions(): array
    {
        return DB::table('branches')->where('company_id', $this->companyId())->whereNull('deleted_at')->orderByDesc('is_main')->orderBy('name')
            ->get(['id', 'code', 'name', 'is_active'])->map(fn ($b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name, 'is_active' => (bool) $b->is_active])->all();
    }
}
