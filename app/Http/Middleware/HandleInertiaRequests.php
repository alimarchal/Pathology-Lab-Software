<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\Company;
use App\Services\Access\EffectivePermissions;
use App\Services\Ai\AiSettings;
use App\Support\Access\Features;
use App\Support\Access\NavBuilder;
use App\Support\Fonts\UrduFonts;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props shared with every page.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'app' => ['name' => config('app.name')],
            'auth' => fn () => $this->authProps($request),
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // one-time secrets shown once after the action that created them (never stored in the database)
                'temp_password' => $request->session()->get('temp_password'),
                'two_factor' => $request->session()->get('two_factor'),
                'recovery_codes' => $request->session()->get('recovery_codes'),
            ],
            // Server-computed navigation: only what this user may open, plus the counter-first landing screen. See docs/api/access-contracts.md.
            'nav' => fn () => $this->navProps($request),
            // Urdu screen font for this person (company choice or their own override); the client loads it only while the Urdu language is on
            'urdu_font' => fn () => $this->urduFont($request),
            // owner-switchable features and runtime integrations (WhatsApp, AI) that are really on for this company: a UI element of an off feature is never rendered
            'features' => fn () => $this->features($request),
        ];
    }

    /**
     * Shape: { user, company, roles[], permissions[], branch: { current, available[] } } or null when guest.
     *
     * @return array<string, mixed>|null
     */
    private function authProps(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $tenant = app(CurrentTenant::class);
        $effective = app(EffectivePermissions::class);
        $companyId = $tenant->companyId();
        $available = $companyId === null ? collect() : $tenant->withoutTenancy(
            fn () => Branch::query()->whereIn('id', $tenant->accessibleBranchIds($user))->orderByDesc('is_main')->orderBy('name')->get(['id', 'code', 'name', 'is_main'])
        );
        $currentId = $tenant->branchId();

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'company' => ($companyId === null ? null : Company::query()->find($companyId))?->only(['id', 'name', 'currency', 'timezone', 'locale']),
            'acting_company' => $user->company_id === null && $companyId !== null,
            'roles' => $user->getRoleNames()->values(),
            // roles + direct grants - per-user denies - modules outside the company plan
            'permissions' => $effective->names($user),
            'must_change_password' => $user->must_change_password,
            'limits' => ['discount_limit_percent' => $user->discount_limit_percent, 'cash_shift_rule' => $user->cash_shift_rule],
            'branch' => [
                'current' => $available->firstWhere('id', $currentId)?->only(['id', 'code', 'name']),
                'available' => $available->map->only(['id', 'code', 'name', 'is_main'])->values(),
            ],
        ];
    }

    private function urduFont(Request $request): string
    {
        try {
            return $request->user() === null ? UrduFonts::DEFAULT : UrduFonts::forUser($request->user());
        } catch (\Throwable) {
            return UrduFonts::DEFAULT; // no tenant yet (platform user, 403 page): the default font
        }
    }

    /** @return array<string, bool> */
    private function features(Request $request): array
    {
        if ($request->user() === null || app(CurrentTenant::class)->companyId() === null) {
            return [];
        }

        try {
            return Features::flags() + ['ai' => app(AiSettings::class)->isActive()];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    private function navProps(Request $request): ?array
    {
        $user = $request->user();

        return $user === null ? null : app(NavBuilder::class)->forUser($user);
    }
}
