<?php

namespace App\Http\Middleware;

use App\Models\Branch;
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
            ],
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
        $available = $user->company_id === null ? collect() : $tenant->withoutTenancy(
            fn () => Branch::query()->whereIn('id', $tenant->accessibleBranchIds($user))->orderByDesc('is_main')->orderBy('name')->get(['id', 'code', 'name', 'is_main'])
        );
        $currentId = $tenant->branchId();

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'company' => $user->company?->only(['id', 'name', 'currency', 'timezone', 'locale']),
            'roles' => $user->getRoleNames()->values(),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values(),
            'branch' => [
                'current' => $available->firstWhere('id', $currentId)?->only(['id', 'code', 'name']),
                'available' => $available->map->only(['id', 'code', 'name', 'is_main'])->values(),
            ],
        ];
    }
}
