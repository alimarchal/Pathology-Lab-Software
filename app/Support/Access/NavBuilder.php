<?php

namespace App\Support\Access;

use App\Models\Order\SampleTransfer;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Ai\AiSettings;
use App\Support\Tenancy\CurrentTenant;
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
        'worklist' => ['label' => 'Worklist', 'permission' => 'results.enter|imaging.enter', 'routes' => ['results.worklist', 'results.index', 'results']],
        'approval_queue' => ['label' => 'Approval queue', 'permission' => 'results.approve|imaging.approve', 'routes' => ['results.approvals', 'results.approval', 'results.index', 'results']],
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
     * Sidebar groups in display order (addendum 23: at most seven, a small lab sees three or four). `portal` is the patient's own app.
     * Settings is ONE entry that opens the hub page (cards), so rarely used screens never crowd the sidebar.
     *
     * @var list<string>
     */
    public const GROUPS = ['front_desk', 'lab', 'finance', 'accounting', 'store', 'insights', 'settings', 'portal'];

    /**
     * Menu: key, label, route name (resolved to href when it exists), permission (`a|b` = any of), group. `unless` skips an entry when an
     * earlier key was listed, so alternatives for one place never show twice. Order inside a group is display order (at most seven each).
     *
     * @var list<array{key: string, label: string, route: string, permission: string, group: string, unless?: string}>
     */
    private const ITEMS = [
        ['key' => 'new_order', 'label' => 'New order', 'route' => 'orders.create', 'permission' => 'orders.create', 'group' => 'front_desk'],
        ['key' => 'patients', 'label' => 'Patients', 'route' => 'patients', 'permission' => 'patients.view', 'group' => 'front_desk'],
        ['key' => 'orders', 'label' => 'Orders', 'route' => 'orders', 'permission' => 'orders.view', 'group' => 'front_desk'],
        ['key' => 'appointments', 'label' => 'Appointments', 'route' => 'appointments', 'permission' => 'appointments.view', 'group' => 'front_desk'],

        ['key' => 'samples', 'label' => 'Samples', 'route' => 'samples', 'permission' => 'samples.view', 'group' => 'lab'],
        // Worklist and Results are ONE screen (the department worklist opens the result sheet), so one entry
        ['key' => 'results', 'label' => 'Worklist', 'route' => 'results.worklist', 'permission' => 'results.view', 'group' => 'lab'],
        ['key' => 'approvals', 'label' => 'Approvals', 'route' => 'results.approvals', 'permission' => 'results.verify|results.approve|imaging.verify|imaging.approve', 'group' => 'lab'],
        ['key' => 'analyzer', 'label' => 'Analyzer queue', 'route' => 'lab.analyzer.queue', 'permission' => 'analyzer.view', 'group' => 'lab'],
        ['key' => 'transfers', 'label' => 'Transfers', 'route' => 'samples.transfers', 'permission' => 'samples.transfer|samples.receive_transfer', 'group' => 'lab'],
        ['key' => 'reports', 'label' => 'Reports', 'route' => 'reports', 'permission' => 'reports.view', 'group' => 'lab'],

        ['key' => 'billing', 'label' => 'Billing', 'route' => 'billing', 'permission' => 'invoices.view', 'group' => 'finance'],
        ['key' => 'shifts', 'label' => 'Shifts and day close', 'route' => 'shifts.index', 'permission' => 'shifts.open', 'group' => 'finance'],
        ['key' => 'day_close', 'label' => 'Day close', 'route' => 'billing.day-close', 'permission' => 'shifts.view_all', 'group' => 'finance', 'unless' => 'shifts'],
        ['key' => 'commissions', 'label' => 'Commissions', 'route' => 'billing.commissions', 'permission' => 'commissions.view', 'group' => 'finance'],
        ['key' => 'coupons', 'label' => 'Coupons and discounts', 'route' => 'billing.coupons', 'permission' => 'coupons.view', 'group' => 'finance'],
        ['key' => 'money', 'label' => 'Money in / out', 'route' => 'finance.money', 'permission' => 'finance.view|finance.expense_create|finance.income_create|finance.supplier_pay|finance.client_receive|finance.cash_transfer|finance.expense_approve', 'group' => 'finance'],

        ['key' => 'accounting', 'label' => 'Overview', 'route' => 'books.overview', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.journal', 'label' => 'Journal', 'route' => 'books.journal', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.ledger', 'label' => 'Ledger', 'route' => 'books.ledger', 'permission' => 'accounting.reports', 'group' => 'accounting'],
        ['key' => 'books.reports', 'label' => 'Financial reports', 'route' => 'books.reports', 'permission' => 'accounting.reports', 'group' => 'accounting'],
        ['key' => 'books.accounts', 'label' => 'Chart of accounts', 'route' => 'books.accounts', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.periods', 'label' => 'Periods', 'route' => 'books.periods', 'permission' => 'accounting.view', 'group' => 'accounting'],
        ['key' => 'books.banks', 'label' => 'Banks and payments', 'route' => 'books.banks', 'permission' => 'accounting.view', 'group' => 'accounting'],

        ['key' => 'inventory', 'label' => 'Inventory', 'route' => 'inventory', 'permission' => 'items.view|stock.view', 'group' => 'store'],
        ['key' => 'purchase_orders', 'label' => 'Purchase orders', 'route' => 'inventory.purchase-orders', 'permission' => 'purchase_orders.view', 'group' => 'store'],
        ['key' => 'suppliers', 'label' => 'Suppliers', 'route' => 'inventory.suppliers', 'permission' => 'suppliers.view', 'group' => 'store'],
        ['key' => 'qc', 'label' => 'Quality control', 'route' => 'qc', 'permission' => 'qc.view', 'group' => 'store'],

        ['key' => 'dashboard', 'label' => 'Dashboard', 'route' => 'dashboard', 'permission' => 'dashboard.view', 'group' => 'insights'],
        ['key' => 'ai', 'label' => 'AI analysis', 'route' => 'ai.analyses.index', 'permission' => 'ai.view', 'group' => 'insights'],
        ['key' => 'notifications', 'label' => 'Notifications', 'route' => 'lab.notifications.index', 'permission' => 'dashboard.view', 'group' => 'insights'],

        ['key' => 'settings', 'label' => 'Settings', 'route' => 'settings', 'permission' => '', 'group' => 'settings'],

        ['key' => 'portal', 'label' => 'My reports', 'route' => 'portal.home', 'permission' => 'portal.view_own', 'group' => 'portal'],
    ];

    /** Dashboard cards the UI may render, each tied to the permission that feeds it (`a|b` = any of). */
    private const CARDS = [
        'orders_today' => 'orders.view', 'pending_samples' => 'samples.view', 'pending_results' => 'results.view',
        'awaiting_approval' => 'results.approve', 'revenue_today' => 'analytics.financial', 'outstanding_dues' => 'invoices.view',
        'low_stock' => 'stock.view', 'critical_calls' => 'results.notify_critical', 'qc_status' => 'qc.view',
        'appointments_today' => 'appointments.view', 'pending_transfers' => 'samples.transfer|samples.receive_transfer', 'repeat_tests' => 'orders.view',
    ];

    public function __construct(private readonly EffectivePermissions $effective) {}

    /** @return array{landing: array<string, mixed>, items: list<array<string, mixed>>, hub: list<array<string, mixed>>, modules: list<string>, cards: list<string>} */
    public function forUser(User $user): array
    {
        $allowed = array_flip($this->effective->names($user));

        $items = [];
        $seen = [];
        $badges = null;

        foreach (self::ITEMS as $item) {
            if ($item['key'] === 'ai' && ! app(AiSettings::class)->isActive()) {
                continue;   // AI analysis is listed only when the platform, the company and its consent are all on (addendum 23)
            }

            if ($item['group'] === 'portal' ? ! $user->isPortalUser() : $user->isPortalUser()) {
                continue;   // the patient's own app is only for patient logins; staff logins never get a dead "My reports" link (and patients no staff menu)
            }

            if (isset($item['unless'], $seen[$item['unless']]) || isset($seen[$item['key']])) {
                continue;
            }

            $ok = $item['key'] === 'settings' ? SettingsHub::visibleFor($allowed) : $this->holds($allowed, $item['permission']);

            if (! $ok || ! Route::has($item['route'])) {
                continue;
            }

            $seen[$item['key']] = true;
            $row = ['key' => $item['key'], 'label' => $item['label'], 'href' => route($item['route'], [], false), 'route' => $item['route'], 'group' => $item['group']];

            if ($item['key'] === 'transfers') {
                $badges ??= $this->transferBadge($user, $allowed);
                $row['badge'] = $badges;
            }

            $items[] = $row;
        }

        $modules = array_values(array_unique(array_filter(array_map(fn (string $p) => ModuleCatalog::moduleOf($p), array_keys($allowed)))));
        sort($modules);

        return [
            'landing' => $this->landing($user, $allowed),
            'items' => $items,
            'hub' => array_map(fn (array $g) => ['key' => $g['key'], 'items' => array_map(fn (array $i) => ['key' => $i['key'], 'href' => $i['href']], $g['items'])], SettingsHub::for($allowed)),
            'modules' => $modules,
            'cards' => array_values(array_keys(array_filter(self::CARDS, fn (string $p) => $this->holds($allowed, $p)))),
        ];
    }

    /** @param array<string, int> $allowed permission => index */
    private function holds(array $allowed, string $permission): bool
    {
        foreach (explode('|', $permission) as $p) {
            if ($p !== '' && isset($allowed[$p])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tubes waiting for this user at the current branch: on the road TO it (to receive) and requested BY it (still to hand over).
     * The sidebar shows the number as a small badge on Transfers; the same scope as the Transfers screen applies.
     *
     * @param  array<string, int>  $allowed
     */
    private function transferBadge(User $user, array $allowed): int
    {
        $tenant = app(CurrentTenant::class);
        $mine = $tenant->branchId() !== null ? [$tenant->branchId()] : $tenant->accessibleBranchIds($user);

        if ($mine === []) {
            return 0;
        }

        $q = SampleTransfer::query()->where(function ($w) use ($allowed, $mine) {
            if (isset($allowed['samples.receive_transfer'])) {
                $w->orWhere(fn ($x) => $x->whereIn('sample_transfers.to_branch_id', $mine)->where('sample_transfers.status', 'in_transit'));
            }

            if (isset($allowed['samples.transfer'])) {
                $w->orWhere(fn ($x) => $x->whereIn('sample_transfers.from_branch_id', $mine)->where('sample_transfers.status', 'requested'));
            }
        });

        return (int) $q->count();
    }

    /** Where this user goes after login. @param array<string, int> $allowed permission => index */
    public function landing(User $user, ?array $allowed = null): array
    {
        // a platform admin outside any company has no dashboard: the platform console is their home
        if ($user->isPlatformAdmin() && app(CurrentTenant::class)->actingCompanyId() === null && Route::has('platform.console')) {
            return ['key' => 'platform', 'label' => 'Platform console', 'route' => 'platform.console', 'href' => route('platform.console', [], false)];
        }

        $allowed ??= array_flip($this->effective->names($user));

        foreach ($this->landingKeysFor($user) as $key) {
            $def = self::LANDINGS[$key] ?? null;

            if ($def === null || array_filter(explode('|', $def['permission']), fn ($perm) => isset($allowed[$perm])) === []) {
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
