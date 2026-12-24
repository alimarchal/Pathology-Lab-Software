<?php

namespace App\Support\Access;

use App\Models\Company;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Route;

/**
 * The Settings hub (addendum 23): ONE page of cards that holds everything configured once and rarely changed. The hub page and the
 * navigation payload both read this list, so a setting can neither be missing from the hub nor listed twice.
 * Daily-use screens (Inventory, Purchase orders, Suppliers, Quality control, Billing...) live in the sidebar groups, never here.
 */
final class SettingsHub
{
    /**
     * group => items. `route` is a route NAME; `perm` is the permission that opens the page (any of `a|b`).
     * The hub is shown as soon as ONE item is allowed, so nothing here can be orphaned from the sidebar.
     *
     * `earn` (default: `perm`) is what a person must hold for the hub to appear in THEIR sidebar: read-only access to the catalog, for example,
     * is for pickers and lookups and must not add a Settings entry to a receptionist's menu (the cards stay reachable from the palette).
     *
     * @var list<array{key: string, items: list<array{key: string, route: string, perm: string, earn?: string}>}>
     */
    private const GROUPS = [
        ['key' => 'lab', 'items' => [
            ['key' => 'general', 'route' => 'settings.general.show', 'perm' => 'settings.update'],
            ['key' => 'results', 'route' => 'settings.results.show', 'perm' => 'settings.update|workflow.manage|reports.sign'],
            ['key' => 'printing', 'route' => 'settings.printing.show', 'perm' => 'settings.update'],
        ]],
        ['key' => 'catalog', 'items' => [
            ['key' => 'tests', 'route' => 'catalog', 'perm' => 'tests.view', 'earn' => 'tests.update'],
            ['key' => 'review', 'route' => 'catalog.review', 'perm' => 'tests.view', 'earn' => 'tests.update'],
            ['key' => 'packages', 'route' => 'catalog.packages', 'perm' => 'packages.view', 'earn' => 'packages.update'],
            ['key' => 'price_lists', 'route' => 'catalog.price-lists', 'perm' => 'price_lists.view', 'earn' => 'price_lists.manage'],
            ['key' => 'range_import', 'route' => 'catalog.ranges.import', 'perm' => 'catalog.ranges_import'],
            ['key' => 'signoff', 'route' => 'settings.signoff.show', 'perm' => 'catalog.clinical_signoff'],
            ['key' => 'narrative', 'route' => 'catalog.narrative', 'perm' => 'narrative_templates.view', 'earn' => 'narrative_templates.manage'],
            ['key' => 'workflow', 'route' => 'catalog.workflow', 'perm' => 'workflow.manage'],
        ]],
        ['key' => 'masters', 'items' => [
            ['key' => 'masters', 'route' => 'masters', 'perm' => 'masters.view'],
            ['key' => 'instruments', 'route' => 'instruments', 'perm' => 'instruments.view', 'earn' => 'instruments.manage'],
            ['key' => 'sample_numbering', 'route' => 'settings.sample-numbering.show', 'perm' => 'settings.update'],
            ['key' => 'appointments', 'route' => 'appointments.settings.index', 'perm' => 'appointments.manage'],
            ['key' => 'insurance', 'route' => 'insurance.settings', 'perm' => 'settings.update'],
        ]],
        ['key' => 'reports', 'items' => [
            ['key' => 'branding', 'route' => 'branding', 'perm' => 'branding.view|signatures.manage|reports.sign'],
            ['key' => 'report_extras', 'route' => 'settings.report-extras.show', 'perm' => 'settings.update'],
            ['key' => 'feedback', 'route' => 'feedback.index', 'perm' => 'feedback.view'],
        ]],
        ['key' => 'people', 'items' => [
            ['key' => 'users', 'route' => 'access.users.index', 'perm' => 'users.view'],
            ['key' => 'roles', 'route' => 'access.roles.index', 'perm' => 'roles.view'],
            ['key' => 'branches', 'route' => 'access.branches.index', 'perm' => 'branches.view'],
            ['key' => 'plan', 'route' => 'access.plan', 'perm' => 'users.view'],
            ['key' => 'audit', 'route' => 'audit.index', 'perm' => 'audit.view'],
        ]],
        ['key' => 'ai', 'items' => [
            ['key' => 'ai', 'route' => 'ai.settings.show', 'perm' => 'ai.configure'],
        ]],
        // Data: backups (Owner only) and the import wizard for data from an old system. Each card shows only to who may use it.
        ['key' => 'data', 'items' => [
            ['key' => 'backups', 'route' => 'settings.backups.show', 'perm' => 'backups.manage'],
            ['key' => 'import', 'route' => 'settings.import.show', 'perm' => 'patients.import|referrers.import|accounting.opening_balances'],
        ]],
        ['key' => 'integrations', 'items' => [
            ['key' => 'features', 'route' => 'settings.features.show', 'perm' => 'settings.update'],
            ['key' => 'integrations', 'route' => 'integrations.index', 'perm' => 'settings.update'],
            ['key' => 'sms', 'route' => 'integrations.sms.index', 'perm' => 'settings.update'],
        ]],
    ];

    /** Groups whose items alone do NOT earn a sidebar entry. Personal settings now live on /account/settings (user menu), so none today. */
    private const PERSONAL = [];

    /**
     * @param  array<string, mixed>|list<string>  $allowed  permission names (flipped map or plain list)
     * @return list<array{key: string, items: list<array{key: string, href: string, route: string}>}>
     */
    public static function for(array $allowed, bool $includePersonal = true): array
    {
        $has = array_is_list($allowed) ? array_flip($allowed) : $allowed;
        $out = [];

        foreach (self::GROUPS as $group) {
            if (! $includePersonal && in_array($group['key'], self::PERSONAL, true)) {
                continue;
            }

            $items = [];

            foreach ($group['items'] as $item) {
                if (self::holds($has, $item['perm']) && Route::has($item['route']) && self::shown($item['key'])) {
                    $items[] = ['key' => $item['key'], 'href' => route($item['route'], [], false), 'route' => $item['route']];
                }
            }

            if ($items !== []) {
                $out[] = ['key' => $group['key'], 'items' => $items];
            }
        }

        return $out;
    }

    /** Does this user earn the "Settings" sidebar entry? Yes when at least one non-personal card is theirs. */
    public static function visibleFor(array $allowed): bool
    {
        $has = array_is_list($allowed) ? array_flip($allowed) : $allowed;

        foreach (self::GROUPS as $group) {
            if (in_array($group['key'], self::PERSONAL, true)) {
                continue;
            }

            foreach ($group['items'] as $item) {
                if (self::holds($has, $item['perm']) && self::holds($has, $item['earn'] ?? $item['perm']) && Route::has($item['route']) && self::shown($item['key'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Backups hold every company's data: on a host with several companies the card is not offered to a lab Owner (the page refuses them too); the platform operator always sees it. */
    private static function shown(string $key): bool
    {
        $tenant = app(CurrentTenant::class);

        return $key !== 'backups' || $tenant->user()?->isPlatformAdmin() === true || $tenant->withoutTenancy(fn () => Company::query()->count()) === 1;
    }

    /** @param array<string, mixed> $has permission => anything */
    private static function holds(array $has, string $perm): bool
    {
        foreach (explode('|', $perm) as $p) {
            if (isset($has[$p])) {
                return true;
            }
        }

        return false;
    }
}
