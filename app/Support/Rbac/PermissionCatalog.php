<?php

namespace App\Support\Rbac;

/** Single source of truth for permission names (module.action) and the default role -> permission map. */
final class PermissionCatalog
{
    public const GUARD = 'web';

    /** @var array<string, list<string>> */
    public const MODULES = [
        'dashboard' => ['view'],
        'analytics' => ['view', 'financial'],
        'patients' => ['view', 'create', 'update', 'delete', 'merge', 'export'],
        'referrers' => ['view', 'create', 'update', 'delete'],
        'collection_centres' => ['view', 'create', 'update', 'delete'],
        'corporate_clients' => ['view', 'create', 'update', 'delete'],
        'orders' => ['view', 'create', 'update', 'cancel', 'print'],
        'home_collections' => ['view', 'create', 'assign', 'complete'],
        'appointments' => ['view', 'create', 'manage', 'override'],
        'samples' => ['view', 'collect', 'receive', 'reject', 'print_label', 'transfer', 'receive_transfer'],
        'results' => ['view', 'enter', 'verify', 'approve', 'amend', 'notify_critical'],
        'reports' => ['view', 'print', 'deliver', 'sign', 'release_unpaid'],
        'invoices' => ['view', 'create', 'update', 'void', 'print'],
        'payments' => ['view', 'create', 'refund'],
        'discounts' => ['apply', 'approve'],
        'coupons' => ['view', 'manage', 'redeem'],
        'waivers' => ['request', 'approve'],
        'branding' => ['view', 'manage'],
        'workflow' => ['manage'],
        'signatures' => ['manage'],
        'narrative_templates' => ['view', 'manage'],
        'analyzer' => ['view', 'review'],
        'portal' => ['manage_accounts', 'view_own'],
        'shifts' => ['open', 'close', 'view_all'],
        'commissions' => ['view', 'manage', 'pay'],
        'tests' => ['view', 'create', 'update', 'delete'],
        'packages' => ['view', 'create', 'update', 'delete'],
        'masters' => ['view', 'manage'],
        'price_lists' => ['view', 'manage'],
        'items' => ['view', 'create', 'update', 'delete'],
        'suppliers' => ['view', 'create', 'update', 'delete'],
        'purchase_orders' => ['view', 'create', 'approve', 'receive'],
        'stock' => ['view', 'issue', 'adjust'],
        'instruments' => ['view', 'manage', 'maintain'],
        'qc' => ['view', 'run', 'approve'],
        'users' => ['view', 'create', 'update', 'delete', 'assign_roles'],
        'roles' => ['view', 'manage'],
        'branches' => ['view', 'manage', 'view_all'],
        'settings' => ['view', 'update'],
        'audit' => ['view'],
        'ai' => ['view', 'request', 'review', 'configure'],
        'accounting' => ['view', 'reports', 'journal_create', 'journal_post', 'journal_reverse', 'chart_manage', 'periods_manage', 'banks_manage', 'payments_create', 'ledger_verify'],
    ];

    /**
     * Permissions that were part of a default role earlier and were taken out of it: role name => permissions.
     * DefaultRoles::provision removes them only from roles that still equal the previous stock set.
     *
     * @var array<string, list<string>>
     */
    public const RETIRED = ['Branch Manager' => ['branches.view_all']];

    /** Permissions added in the same release as RETIRED (branch-to-branch sample referral); ignored when judging "untouched". @var list<string> */
    public const INTRODUCED = ['samples.transfer', 'samples.receive_transfer'];

    /** @return list<string> */
    public static function all(): array
    {
        $names = [];

        foreach (self::MODULES as $module => $actions) {
            foreach ($actions as $action) {
                $names[] = "{$module}.{$action}";
            }
        }

        return $names;
    }

    /**
     * Permissions of the accounting module (section 22).
     *
     * @param  list<string>  $except  actions to leave out
     * @return list<string>
     */
    public static function accounting(array $except = []): array
    {
        return array_map(fn (string $a) => "accounting.{$a}", array_values(array_diff(self::MODULES['accounting'], $except)));
    }

    /** @return array<string, list<string>> role name => permission names */
    public static function defaultRoles(): array
    {
        $all = self::all();
        $view = fn (string ...$m) => array_map(fn ($x) => "{$x}.view", $m);

        return [
            'Owner' => $all,
            // managers read the books of their branch (accounting.view / .reports); keeping the books is the Accountant's job
            'Branch Manager' => array_values(array_diff($all, ['roles.manage', 'branches.manage', 'branches.view_all', 'ai.review', 'ai.configure', ...self::accounting(except: ['view', 'reports'])])),
            'Receptionist' => [
                'dashboard.view', 'patients.view', 'patients.create', 'patients.update',
                ...$view('referrers', 'collection_centres', 'corporate_clients', 'tests', 'packages', 'price_lists', 'samples', 'payments'),
                'orders.view', 'orders.create', 'orders.update', 'orders.cancel', 'orders.print',
                'home_collections.view', 'home_collections.create', 'appointments.view', 'appointments.create',
                'reports.view', 'reports.print', 'reports.deliver',
                'invoices.view', 'invoices.create', 'invoices.print', 'payments.create',
                'discounts.apply', 'coupons.view', 'coupons.redeem', 'waivers.request', 'portal.manage_accounts', 'shifts.open', 'shifts.close',
            ],
            'Phlebotomist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view',
                'samples.view', 'samples.collect', 'samples.print_label',
                'home_collections.view', 'home_collections.complete', 'appointments.view',
                'samples.transfer',
            ],
            'Technician' => [
                'dashboard.view', 'orders.view', 'tests.view', 'samples.view', 'samples.receive', 'samples.reject',
                'results.view', 'results.enter', 'analyzer.view', 'analyzer.review', 'instruments.view', 'instruments.maintain',
                'qc.view', 'qc.run', 'items.view', 'stock.view', 'stock.issue',
                'samples.transfer', 'samples.receive_transfer',
            ],
            'Pathologist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view', 'samples.view',
                'results.view', 'results.verify', 'results.approve', 'results.amend', 'results.notify_critical',
                'reports.view', 'reports.print', 'reports.deliver', 'reports.sign', 'qc.view', 'qc.approve',
                'waivers.approve', 'signatures.manage', 'narrative_templates.view', 'narrative_templates.manage', 'analyzer.view', 'analyzer.review',
                'ai.view', 'ai.request', 'ai.review',
            ],
            // Imaging reporter: signs ultrasound / X-ray / ECG / echo narrative reports (department "Radiology & Imaging").
            'Radiologist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view', 'samples.view',
                'results.view', 'results.enter', 'results.verify', 'results.approve', 'results.amend', 'results.notify_critical',
                'reports.view', 'reports.print', 'reports.deliver', 'reports.sign', 'signatures.manage',
                'narrative_templates.view', 'narrative_templates.manage',
                'ai.view', 'ai.request', 'ai.review',
            ],
            // Patient-portal login: sees only its own patient's records (PortalPatientScope enforces it in the data layer).
            'Patient' => ['portal.view_own'],
            'Accountant' => [
                'dashboard.view', 'analytics.view', 'analytics.financial', 'patients.view', 'orders.view',
                'invoices.view', 'invoices.print', 'payments.view', 'payments.refund',
                'discounts.approve', 'coupons.view', 'coupons.manage', 'waivers.approve', 'shifts.view_all', 'commissions.view', 'commissions.manage', 'commissions.pay',
                'suppliers.view', 'purchase_orders.view', 'referrers.view', 'corporate_clients.view',
                ...self::accounting(),
            ],
            'Store Keeper' => [
                'dashboard.view', 'items.view', 'items.create', 'items.update', 'items.delete',
                'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.delete',
                'purchase_orders.view', 'purchase_orders.create', 'purchase_orders.receive',
                'stock.view', 'stock.issue', 'stock.adjust', 'instruments.view',
            ],
        ];
    }
}
