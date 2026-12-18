<?php

namespace App\Support\Access;

/**
 * Sellable modules ("plan modules") and the permission groups they own. A company's `enabled_modules` (NULL = all) switches whole
 * modules off: their permissions are blocked for every user of that company, menus disappear and API abilities are not issued.
 * Core modules (dashboard, access control, settings, audit, portal) cannot be switched off.
 */
final class ModuleCatalog
{
    /** @var array<string, list<string>> module key => permission groups (the part before the dot) */
    public const MODULES = [
        'patients' => ['patients'],
        'orders' => ['orders', 'home_collections', 'referrers', 'collection_centres', 'corporate_clients'],
        'samples' => ['samples'],
        'results' => ['results', 'imaging', 'analyzer', 'narrative_templates', 'workflow', 'signatures'],
        'reports' => ['reports'],
        'billing' => ['invoices', 'payments', 'discounts', 'coupons', 'waivers', 'shifts', 'commissions'],
        'inventory' => ['items', 'suppliers', 'purchase_orders', 'stock', 'instruments'],
        'catalog' => ['tests', 'packages', 'masters', 'price_lists'],
        'qc' => ['qc'],
        'analytics' => ['analytics'],
        'branding' => ['branding'],
        'ai' => ['ai'],
        'accounting' => ['accounting', 'finance'],
        'appointments' => ['appointments'],
        // optional: also needs the company's own switch (Settings > Insurance), see App\Services\Insurance\InsuranceSettings
        'insurance' => ['insurance', 'claims'],
    ];

    /** Permission groups that are always on. */
    public const CORE = ['dashboard', 'users', 'roles', 'branches', 'settings', 'audit', 'portal'];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::MODULES);
    }

    /** Plan module that owns a permission name ("orders.view" -> "orders"); null for core permissions. */
    public static function moduleOf(string $permission): ?string
    {
        $group = strstr($permission, '.', true) ?: $permission;

        foreach (self::MODULES as $module => $groups) {
            if (in_array($group, $groups, true)) {
                return $module;
            }
        }

        return null;
    }

    /** @param  list<string>|null  $enabled  NULL = every module */
    public static function permissionEnabled(string $permission, ?array $enabled): bool
    {
        if ($enabled === null) {
            return true;
        }

        $module = self::moduleOf($permission);

        return $module === null || in_array($module, $enabled, true);
    }
}
