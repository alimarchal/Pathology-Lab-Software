<?php

namespace App\Support\Access;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Ai\AiSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Server-computed navigation: only what the user may open is sent to the browser. A hidden screen is ALSO forbidden at route/policy
 * level (the menu is convenience, never the security boundary). Shared with Inertia as `nav`.
 *
 * Landing keys are the counter-first defaults (addendum section 14). Each key lists candidate route NAMES in priority order; the first
 * that exists and that the user may open wins, so modules can ship their real screens without touching this class.
 */
class NavBuilder
{
    /** @var array<string, array{routes: list<string>, permission: string, label: string}> */
    public const LANDINGS = [
        'new_order' => ['label' => 'New order', 'permission' => 'orders.create', 'routes' => ['orders.create', 'orders.index', 'orders']],
        'collection' => ['label' => 'Sample collection', 'permission' => 'samples.collect', 'routes' => ['samples.collect', 'samples.index', 'samples']],
        'worklist' => ['label' => 'Worklist', 'permission' => 'results.enter', 'routes' => ['results.worklist', 'results.index', 'results']],
        'approval_queue' => ['label' => 'Approval queue', 'permission' => 'results.approve', 'routes' => ['results.approvals', 'results.approval', 'results.index', 'results']],
        'day_close' => ['label' => 'Day close', 'permission' => 'shifts.view_all', 'routes' => ['billing.day-close', 'shifts.index', 'billing.index', 'billing']],
        'stock' => ['label' => 'Stock', 'permission' => 'stock.view', 'routes' => ['inventory.stock', 'inventory.index', 'inventory']],
        'portal' => ['label' => 'My reports', 'permission' => 'portal.view_own', 'routes' => ['portal.home']],
        'dashboard' => ['label' => 'Dashboard', 'permission' => 'dashboard.view', 'routes' => ['dashboard']],
    ];

    /** Default landing per default role name; custom roles carry their own `roles.landing`. */
    public const ROLE_LANDING = [
        'Receptionist' => 'new_order', 'Phlebotomist' => 'collection', 'Technician' => 'worklist', 'Pathologist' => 'approval_queue',
        'Radiologist' => 'approval_queue', 'Accountant' => 'day_close', 'Store Keeper' => 'stock', 'Patient' => 'portal',
    ];

    /**
     * Menu: key, label, route name (resolved to href when it exists), permission, group.
     *
     * @var list<array{key: string, label: string, route: string, permission: string, group: string}>
     */
    private const ITEMS = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'route' => 'dashboard', 'permission' => 'dashboard.view', 'group' => 'main'],
        ['key' => 'patients', 'label' => 'Patients', 'route' => 'patients', 'permission' => 'patients.view', 'group' => 'front_desk'],
        ['key' => 'orders', 'label' => 'Orders', 'route' => 'orders', 'permission' => 'orders.view', 'group' => 'front_desk'],
        ['key' => 'appointments', 'label' => 'Appointments', 'route' => 'appointments', 'permission' => 'appointments.view', 'group' => 'front_desk'],
        ['key' => 'samples', 'label' => 'Samples', 'route' => 'samples', 'permission' => 'samples.view', 'group' => 'lab'],
        ['key' => 'results', 'label' => 'Results', 'route' => 'results', 'permission' => 'results.view', 'group' => 'lab'],
        ['key' => 'ai', 'label' => 'AI analysis', 'route' => 'ai.analyses.index', 'permission' => 'ai.view', 'group' => 'insights'],
        ['key' => 'reports', 'label' => 'Reports', 'route' => 'reports', 'permission' => 'reports.view', 'group' => 'lab'],
        ['key' => 'billing', 'label' => 'Billing', 'route' => 'billing', 'permission' => 'invoices.view', 'group' => 'finance'],
        ['key' => 'accounting', 'label' => 'Overview', 'route' => 'books.overview', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.journal', 'label' => 'Journal', 'route' => 'books.journal', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.ledger', 'label' => 'Ledger', 'route' => 'books.ledger', 'permission' => 'accounting.reports', 'group' => 'accounting'],
        ['key' => 'books.reports', 'label' => 'Financial reports', 'route' => 'books.reports', 'permission' => 'accounting.reports', 'group' => 'accounting'],
        ['key' => 'books.accounts', 'label' => 'Chart of accounts', 'route' => 'books.accounts', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.periods', 'label' => 'Periods', 'route' => 'books.periods', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.banks', 'label' => 'Banks and payments', 'route' => 'books.banks', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'inventory', 'label' => 'Inventory', 'route' => 'inventory', 'permission' => 'items.view', 'group' => 'store'],
        ['key' => 'qc', 'label' => 'Quality control', 'route' => 'qc', 'permission' => 'qc.view', 'group' => 'store'],
        ['key' => 'catalog', 'label' => 'Catalog', 'route' => 'catalog', 'permission' => 'tests.view', 'group' => 'setup'],
        ['key' => 'masters', 'label' => 'Masters', 'route' => 'masters', 'permission' => 'masters.view', 'group' => 'setup'],
        ['key' => 'instruments', 'label' => 'Instruments', 'route' => 'instruments', 'permission' => 'instruments.view', 'group' => 'setup'],
        ['key' => 'branding', 'label' => 'Report design', 'route' => 'branding', 'permission' => 'branding.view', 'group' => 'setup'],
        ['key' => 'settings', 'label' => 'Settings', 'route' => 'settings', 'permission' => 'settings.view', 'group' => 'setup'],
        ['key' => 'access.users', 'label' => 'Users & Access', 'route' => 'access.users.index', 'permission' => 'users.view', 'group' => 'admin'],
        ['key' => 'access.roles', 'label' => 'Roles', 'route' => 'access.roles.index', 'permission' => 'roles.view', 'group' => 'admin'],
        ['key' => 'access.branches', 'label' => 'Branches', 'route' => 'access.branches.index', 'permission' => 'branches.view', 'group' => 'admin'],
        ['key' => 'portal', 'label' => 'My reports', 'route' => 'portal.home', 'permission' => 'portal.view_own', 'group' => 'portal'],
    ];

    /** Dashboard cards the UI may render, each tied to the permission that feeds it. */
    private const CARDS = [
        'orders_today' => 'orders.view', 'pending_samples' => 'samples.view', 'pending_results' => 'results.view',
        'awaiting_approval' => 'results.approve', 'revenue_today' => 'analytics.financial', 'outstanding_dues' => 'invoices.view',
        'low_stock' => 'stock.view', 'critical_calls' => 'results.notify_critical', 'qc_status' => 'qc.view',
    ];

    public function __construct(private readonly EffectivePermissions $effective) {}

    /** @return array{landing: array<string, mixed>, items: list<array<string, mixed>>, modules: list<string>, cards: list<string>} */
    public function forUser(User $user): array
    {
        $allowed = array_flip($this->effective->names($user));

        $items = [];

        foreach (self::ITEMS as $item) {
            if ($item['key'] === 'ai' && ! app(AiSettings::class)->isActive()) {
                continue;   // AI analysis is listed only when the platform, the company and its consent are all on (addendum 23)
            }

            if (isset($allowed[$item['permission']]) && Route::has($item['route'])) {
                $items[] = ['key' => $item['key'], 'label' => $item['label'], 'href' => route($item['route'], [], false), 'route' => $item['route'], 'group' => $item['group']];
            }
        }

        $modules = array_values(array_unique(array_filter(array_map(fn (string $p) => ModuleCatalog::moduleOf($p), array_keys($allowed)))));
        sort($modules);

        return [
            'landing' => $this->landing($user, $allowed),
            'items' => $items,
            'modules' => $modules,
            'cards' => array_values(array_keys(array_filter(self::CARDS, fn (string $p) => isset($allowed[$p])))),
        ];
    }

    /** Where this user goes after login. @param array<string, int> $allowed permission => index */
    public function landing(User $user, ?array $allowed = null): array
    {
        $allowed ??= array_flip($this->effective->names($user));

        foreach ($this->landingKeysFor($user) as $key) {
            $def = self::LANDINGS[$key] ?? null;

            if ($def === null || ! isset($allowed[$def['permission']])) {
                continue;
            }

            foreach ($def['routes'] as $name) {
                if (Route::has($name)) {
                    return ['key' => $key, 'label' => $def['label'], 'route' => $name, 'href' => route($name, [], false)];
                }
            }
        }

        return ['key' => 'dashboard', 'label' => 'Dashboard', 'route' => 'dashboard', 'href' => route('dashboard', [], false)];
    }

    /** @return list<string> landing keys by priority: the user's role landings, then dashboard */
    private function landingKeysFor(User $user): array
    {
        $rows = DB::table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('mhr.model_id', $user->getKey())->where('mhr.model_type', $user->getMorphClass())->where('mhr.company_id', $user->company_id)
            ->orderBy('r.name')->get(['r.name', 'r.landing']);

        $keys = [];

        foreach ($rows as $row) {
            $key = $row->landing ?: (self::ROLE_LANDING[$row->name] ?? null);

            if ($key !== null) {
                $keys[] = $key;
            }
        }

        $keys[] = 'dashboard';

        return array_values(array_unique($keys));
    }
}
