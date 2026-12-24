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
     * Sidebar groups in display order: at most seven top-level entries for any default role (a lab without Insurance sees at most seven even as owner).
     * Groups are collapsible and only the current one is open. `portal` is the patient's own app.
     * Settings lists the screens an owner opens most (users, roles, branches, approval, printing...); "All settings" opens the hub with every one.
     *
     * @var list<string>
     */
    public const GROUPS = ['overview', 'front_desk', 'lab', 'money', 'insurance', 'store', 'settings', 'portal'];

    /**
     * Menu: key, label, route name (resolved to href when it exists), permission (`a|b` = any of), group. `unless` skips an entry when an
     * earlier key was listed, so alternatives for one place never show twice. Order inside a group is display order (at most seven each).
     * Sections that are tabs inside another screen (Transfers in Samples; Journal, Ledger, Reports, Accounts, Periods and Banks in Books) are NOT entries.
     *
     * @var list<array{key: string, label: string, route: string, permission: string, group: string, unless?: string}>
     */
    private const ITEMS = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'route' => 'dashboard', 'permission' => 'dashboard.view', 'group' => 'overview'],
        ['key' => 'mis', 'label' => 'MIS reports', 'route' => 'mis.index', 'permission' => 'reports.view|analytics.view', 'group' => 'overview'],

        ['key' => 'new_order', 'label' => 'New order', 'route' => 'orders.create', 'permission' => 'orders.create', 'group' => 'front_desk'],
        ['key' => 'patients', 'label' => 'Patients', 'route' => 'patients', 'permission' => 'patients.view', 'group' => 'front_desk'],
        ['key' => 'orders', 'label' => 'Orders', 'route' => 'orders', 'permission' => 'orders.view', 'group' => 'front_desk'],
        ['key' => 'appointments', 'label' => 'Appointments', 'route' => 'appointments', 'permission' => 'appointments.view', 'group' => 'front_desk'],

        // Branch transfers are a tab inside Samples (not a sidebar entry of their own): the waiting-tubes badge sits on this entry. A user who may
        // handle transfers but not browse tubes still gets the entry, opening the Transfers tab.
        ['key' => 'samples', 'label' => 'Samples', 'route' => 'samples', 'permission' => 'samples.view|samples.transfer|samples.receive_transfer', 'group' => 'lab'],
        // The department worklist opens the result sheet: named for what the person does there
        ['key' => 'results', 'label' => 'Enter results', 'route' => 'results.worklist', 'permission' => 'results.view', 'group' => 'lab'],
        ['key' => 'approvals', 'label' => 'Approvals', 'route' => 'results.approvals', 'permission' => 'results.verify|results.approve|imaging.verify|imaging.approve', 'group' => 'lab'],
        ['key' => 'analyzer', 'label' => 'Analyzer queue', 'route' => 'lab.analyzer.queue', 'permission' => 'analyzer.view', 'group' => 'lab'],
        ['key' => 'reports', 'label' => 'Reports', 'route' => 'reports', 'permission' => 'reports.view', 'group' => 'lab'],
        ['key' => 'ai', 'label' => 'AI analysis', 'route' => 'ai.analyses.index', 'permission' => 'ai.view', 'group' => 'lab'],

        ['key' => 'billing', 'label' => 'Billing', 'route' => 'billing', 'permission' => 'invoices.view', 'group' => 'money'],
        ['key' => 'dues', 'label' => 'Dues', 'route' => 'billing.dues', 'permission' => 'invoices.view', 'group' => 'money'],
        // who approves waivers or discounts without seeing the invoices (a pathologist) still needs a way to the requests
        ['key' => 'money_approvals', 'label' => 'Discount approvals', 'route' => 'billing.approvals', 'permission' => 'discounts.approve|waivers.approve|payments.refund', 'group' => 'money', 'unless' => 'billing'],
        ['key' => 'shifts', 'label' => 'Shifts and day close', 'route' => 'shifts.index', 'permission' => 'shifts.open', 'group' => 'money'],
        ['key' => 'day_close', 'label' => 'Day close', 'route' => 'billing.day-close', 'permission' => 'shifts.view_all', 'group' => 'money', 'unless' => 'shifts'],
        ['key' => 'money', 'label' => 'Money in / out', 'route' => 'finance.money', 'permission' => 'finance.view|finance.expense_create|finance.income_create|finance.supplier_pay|finance.client_receive|finance.cash_transfer|finance.expense_approve', 'group' => 'money'],
        ['key' => 'commissions', 'label' => 'Commissions', 'route' => 'billing.commissions', 'permission' => 'commissions.view', 'group' => 'money'],
        ['key' => 'coupons', 'label' => 'Coupons and discounts', 'route' => 'billing.coupons', 'permission' => 'coupons.view', 'group' => 'money'],

        // ONE entry: Journal, Ledger, Financial reports, Chart of accounts, Periods and Banks are tabs inside Books
        ['key' => 'accounting', 'label' => 'Books', 'route' => 'books.overview', 'permission' => 'accounting.view', 'group' => 'money'],

        // Insurance & Claims: optional, its permissions exist only while the lab has switched the module on, so a lab without it never sees this group
        ['key' => 'insurance', 'label' => 'Insurance', 'route' => 'insurance.dashboard', 'permission' => 'claims.create|claims.submit|claims.post_remittance|insurance.reports', 'group' => 'insurance'],
        ['key' => 'insurers', 'label' => 'Insurers and panels', 'route' => 'insurance.insurers', 'permission' => 'insurance.view', 'group' => 'insurance'],
        ['key' => 'preauths', 'label' => 'Pre-authorisations', 'route' => 'insurance.preauths', 'permission' => 'insurance.preauth', 'group' => 'insurance'],
        ['key' => 'claims', 'label' => 'Claims', 'route' => 'insurance.claims', 'permission' => 'claims.create|claims.submit|claims.post_remittance|insurance.reports', 'group' => 'insurance'],
        ['key' => 'submissions', 'label' => 'Submissions', 'route' => 'insurance.submissions', 'permission' => 'claims.create|claims.submit|claims.post_remittance|insurance.reports', 'group' => 'insurance'],
        ['key' => 'remittances', 'label' => 'Remittances', 'route' => 'insurance.remittances', 'permission' => 'claims.create|claims.submit|claims.post_remittance|insurance.reports', 'group' => 'insurance'],
        ['key' => 'insurance_reports', 'label' => 'Insurance reports', 'route' => 'insurance.reports', 'permission' => 'insurance.reports', 'group' => 'insurance'],

        ['key' => 'inventory', 'label' => 'Inventory', 'route' => 'inventory', 'permission' => 'items.view|stock.view', 'group' => 'store'],
        ['key' => 'purchase_orders', 'label' => 'Purchase orders', 'route' => 'inventory.purchase-orders', 'permission' => 'purchase_orders.view', 'group' => 'store'],
        ['key' => 'suppliers', 'label' => 'Suppliers', 'route' => 'inventory.suppliers', 'permission' => 'suppliers.view', 'group' => 'store'],
        ['key' => 'qc', 'label' => 'Quality control', 'route' => 'qc', 'permission' => 'qc.view', 'group' => 'store'],

        ['key' => 'settings', 'label' => 'Settings', 'route' => 'settings', 'permission' => '', 'group' => 'settings'],
        ['key' => 's.general', 'label' => 'General settings', 'route' => 'settings.general.show', 'permission' => 'settings.update', 'group' => 'settings'],
        ['key' => 's.users', 'label' => 'Users', 'route' => 'access.users.index', 'permission' => 'users.view', 'group' => 'settings'],
        ['key' => 's.roles', 'label' => 'Roles & permissions', 'route' => 'access.roles.index', 'permission' => 'roles.view', 'group' => 'settings'],
        ['key' => 's.branches', 'label' => 'Branches', 'route' => 'access.branches.index', 'permission' => 'branches.view', 'group' => 'settings'],
        ['key' => 's.tests', 'label' => 'Tests & ranges', 'route' => 'catalog', 'permission' => 'tests.update', 'group' => 'settings'],
        ['key' => 's.price_lists', 'label' => 'Price lists', 'route' => 'catalog.price-lists', 'permission' => 'price_lists.manage', 'group' => 'settings'],
        ['key' => 's.results', 'label' => 'Approval & signatures', 'route' => 'settings.results.show', 'permission' => 'settings.update|workflow.manage|reports.sign', 'group' => 'settings'],
        ['key' => 's.printing', 'label' => 'Printing', 'route' => 'settings.printing.show', 'permission' => 'settings.update', 'group' => 'settings'],
        ['key' => 's.branding', 'label' => 'Report design', 'route' => 'branding', 'permission' => 'branding.view|signatures.manage|reports.sign', 'group' => 'settings'],
        ['key' => 's.audit', 'label' => 'Audit log', 'route' => 'audit.index', 'permission' => 'audit.view', 'group' => 'settings'],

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

            if ($item['key'] === 'samples' && ! isset($allowed['samples.view']) && Route::has('samples.transfers')) {
                $item['route'] = 'samples.transfers';   // transfer-only users land on the tab they may open
            }

            $ok = $item['key'] === 'settings' ? SettingsHub::visibleFor($allowed) : $this->holds($allowed, $item['permission']);

            if (! $ok || ! Route::has($item['route'])) {
                continue;
            }

            $seen[$item['key']] = true;
            $row = ['key' => $item['key'], 'label' => $item['label'], 'href' => route($item['route'], [], false), 'route' => $item['route'], 'group' => $item['group']];

            if ($item['key'] === 'samples' && $this->holds($allowed, 'samples.transfer|samples.receive_transfer')) {
                $row['badge'] = $this->transferBadge($user, $allowed);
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
     * The sidebar shows the number as a small badge on Samples; the same scope as the Transfers tab applies.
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
