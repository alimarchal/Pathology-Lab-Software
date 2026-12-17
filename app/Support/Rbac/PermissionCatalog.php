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
        'samples' => ['view', 'collect', 'receive', 'reject', 'print_label'],
        'results' => ['view', 'enter', 'verify', 'approve', 'amend', 'notify_critical'],
        'reports' => ['view', 'print', 'deliver', 'sign'],
        'invoices' => ['view', 'create', 'update', 'void', 'print'],
        'payments' => ['view', 'create', 'refund'],
        'discounts' => ['apply', 'approve'],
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
    ];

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

    /** @return array<string, list<string>> role name => permission names */
    public static function defaultRoles(): array
    {
        $all = self::all();
        $view = fn (string ...$m) => array_map(fn ($x) => "{$x}.view", $m);

        return [
            'Owner' => $all,
            'Branch Manager' => array_values(array_diff($all, ['roles.manage', 'branches.manage'])),
            'Receptionist' => [
                'dashboard.view', 'patients.view', 'patients.create', 'patients.update',
                ...$view('referrers', 'collection_centres', 'corporate_clients', 'tests', 'packages', 'price_lists', 'samples', 'payments'),
                'orders.view', 'orders.create', 'orders.update', 'orders.cancel', 'orders.print',
                'home_collections.view', 'home_collections.create',
                'reports.view', 'reports.print', 'reports.deliver',
                'invoices.view', 'invoices.create', 'invoices.print', 'payments.create',
                'discounts.apply', 'shifts.open', 'shifts.close',
            ],
            'Phlebotomist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view',
                'samples.view', 'samples.collect', 'samples.print_label',
                'home_collections.view', 'home_collections.complete',
            ],
            'Technician' => [
                'dashboard.view', 'orders.view', 'tests.view', 'samples.view', 'samples.receive', 'samples.reject',
                'results.view', 'results.enter', 'instruments.view', 'instruments.maintain',
                'qc.view', 'qc.run', 'items.view', 'stock.view', 'stock.issue',
            ],
            'Pathologist' => [
                'dashboard.view', 'patients.view', 'orders.view', 'tests.view', 'samples.view',
                'results.view', 'results.verify', 'results.approve', 'results.amend', 'results.notify_critical',
                'reports.view', 'reports.print', 'reports.deliver', 'reports.sign', 'qc.view', 'qc.approve',
            ],
            'Accountant' => [
                'dashboard.view', 'analytics.view', 'analytics.financial', 'patients.view', 'orders.view',
                'invoices.view', 'invoices.print', 'payments.view', 'payments.refund',
                'discounts.approve', 'shifts.view_all', 'commissions.view', 'commissions.manage', 'commissions.pay',
                'suppliers.view', 'purchase_orders.view', 'referrers.view', 'corporate_clients.view',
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
