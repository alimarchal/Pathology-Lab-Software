<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Support\Access\NavBuilder;
use App\Support\Access\SettingsHub;

/**
 * Information architecture (addendum 23): at most seven groups, short groups, every entry visible only with its permission,
 * nothing listed twice in the sidebar, and every visible link actually opens for that role (no 403 / 404).
 */
class NavigationIaTest extends AccessTestCase
{
    /** role => groups the sidebar must show (exactly), in order. */
    private const GROUPS = [
        'Owner' => ['overview', 'front_desk', 'lab', 'money', 'store', 'settings'],
        'Branch Manager' => ['overview', 'front_desk', 'lab', 'money', 'store', 'settings'],
        'Receptionist' => ['overview', 'front_desk', 'lab', 'money'],
        'Phlebotomist' => ['overview', 'front_desk', 'lab'],
        'Technician' => ['overview', 'front_desk', 'lab', 'store'],
        'Radiologist' => ['overview', 'front_desk', 'lab', 'settings'],
        'Pathologist' => ['overview', 'front_desk', 'lab', 'money', 'store', 'settings'], // money: only the waivers this role approves
        'Accountant' => ['overview', 'front_desk', 'money', 'store'],
        'Store Keeper' => ['overview', 'store'],
    ];

    /** @return array<string, mixed> */
    private function nav(User $user): array
    {
        return $this->signIn($user)->get('/dashboard')->viewData('page')['props']['nav'];
    }

    public function test_each_default_role_sees_only_its_groups_and_every_link_opens(): void
    {
        $lab = $this->createLab();

        foreach (self::GROUPS as $role => $groups) {
            $user = $role === 'Owner' ? $lab['owner'] : $this->staff($lab, $role);
            $nav = $this->nav($user);
            $items = collect($nav['items']);

            $this->assertSame($groups, $items->pluck('group')->unique()->values()->all(), "{$role}: sidebar groups");
            $this->assertLessThanOrEqual(7, $items->pluck('group')->unique()->count(), "{$role}: at most seven groups");

            foreach ($items->groupBy('group') as $group => $rows) {
                $this->assertLessThanOrEqual($group === 'settings' ? 11 : 7, $rows->count(), "{$role}: {$group} is short");
            }

            $this->assertSame($items->count(), $items->pluck('key')->unique()->count(), "{$role}: no duplicate key");
            $this->assertSame($items->count(), $items->pluck('href')->unique()->count(), "{$role}: no two entries open the same page");
            $this->assertSame($items->count(), $items->pluck('label')->unique()->count(), "{$role}: no two entries share a label");

            foreach ($items as $item) {
                $this->signIn($user)->get($item['href'])->assertOk("{$role}: {$item['key']} ({$item['href']}) must open");
            }

            // the Settings hub: same rules; the sidebar's Settings group is a shortlist of it
            $hub = collect($nav['hub'])->flatMap(fn ($g) => $g['items']);
            $this->assertSame($hub->count(), $hub->pluck('href')->unique()->count(), "{$role}: hub has no duplicate card");

            foreach ($hub as $card) {
                $this->signIn($user)->get($card['href'])->assertOk("{$role}: hub card {$card['key']} ({$card['href']}) must open");
            }

            $earns = SettingsHub::visibleFor(app(EffectivePermissions::class)->names($user));
            $this->assertSame($earns, $items->contains('key', 'settings'), "{$role}: Settings entry iff a managing card is allowed");
        }
    }

    public function test_the_receptionist_has_no_accounting_store_or_settings_and_the_technician_no_money(): void
    {
        $lab = $this->createLab();
        $keys = fn (string $role) => collect($this->nav($this->staff($lab, $role))['items'])->pluck('key');
        $this->assertSame(['money_approvals'], collect($this->nav($this->staff($lab, 'Pathologist'))['items'])->where('group', 'money')->pluck('key')->all());

        $rec = $keys('Receptionist');
        $this->assertTrue($rec->contains('new_order') && $rec->contains('patients') && $rec->contains('orders') && $rec->contains('appointments'));
        $this->assertTrue($rec->doesntContain('accounting') && $rec->doesntContain('inventory') && $rec->doesntContain('settings') && $rec->doesntContain('approvals'));

        $tech = $keys('Technician');
        $this->assertTrue($tech->contains('samples') && $tech->contains('results'));
        $this->assertTrue($tech->doesntContain('billing') && $tech->doesntContain('patients') && $tech->doesntContain('commissions') && $tech->doesntContain('coupons'));

        $this->assertTrue($keys('Pathologist')->contains('approvals'));
        $this->assertTrue($keys('Store Keeper')->contains('purchase_orders') || $keys('Store Keeper')->contains('inventory'));
        $this->assertTrue($keys('Accountant')->contains('accounting') && $keys('Accountant')->doesntContain('results'));
    }

    public function test_worklist_and_results_are_one_entry_and_shifts_never_show_twice(): void
    {
        $lab = $this->createLab();
        $items = collect($this->nav($lab['owner'])['items']);

        $this->assertSame(1, $items->where('href', '/worklist')->count());
        $this->assertSame(1, $items->whereIn('key', ['shifts', 'day_close'])->count(), 'Shifts and day close is listed once, whichever permission opens it');
    }

    public function test_every_hub_card_is_listed_once_and_grouped(): void
    {
        $owner = $this->createLab()['owner'];
        $groups = SettingsHub::for($this->nav($owner) !== [] ? app(EffectivePermissions::class)->names($owner) : []);

        $keys = collect($groups)->flatMap(fn ($g) => collect($g['items'])->pluck('key'));
        $this->assertSame($keys->count(), $keys->unique()->count());
        $this->assertSame(['lab', 'people', 'catalog', 'reports', 'counter', 'messages', 'data'], collect($groups)->pluck('key')->all());
        $this->assertEqualsCanonicalizing(['general', 'results', 'printing', 'tests', 'review', 'packages', 'price_lists', 'range_import', 'narrative', 'workflow', 'masters', 'instruments', 'appointments', 'branding', 'users', 'roles', 'branches', 'plan', 'ai', 'integrations', 'features', 'insurance', 'audit', 'sms', 'feedback', 'report_extras', 'import', 'signoff', 'sample_numbering', 'discounts', 'urdu_font'], $keys->reject(fn ($k) => $k === 'backups')->values()->all()); // backups only shows on a single-company install (tested in Ops/BackupScreenTest)
    }

    public function test_the_hub_lists_only_what_a_role_may_open(): void
    {
        $lab = $this->createLab();
        $keys = fn (User $u) => collect(SettingsHub::for(app(EffectivePermissions::class)->names($u)))->flatMap(fn ($g) => collect($g['items'])->pluck('key'));

        $pathologist = $keys($this->staff($lab, 'Pathologist'));
        $this->assertContains('results', $pathologist, 'a pathologist sets up the own signature there');
        $this->assertEmpty($pathologist->intersect(['general', 'printing', 'report_extras', 'urdu_font', 'discounts', 'ai', 'features', 'integrations', 'sms', 'backups', 'users', 'roles'])->all());

        $receptionist = $this->staff($lab, 'Receptionist');
        $this->assertEmpty($keys($receptionist)->intersect(['general', 'results', 'printing', 'report_extras', 'urdu_font', 'discounts', 'ai', 'features', 'integrations', 'sms', 'backups', 'users', 'roles', 'audit'])->all());
        $this->assertFalse(SettingsHub::visibleFor(app(EffectivePermissions::class)->names($receptionist)));

        foreach (['/settings/discounts', '/settings/general', '/settings/report-extras', '/settings/features'] as $url) {
            $this->signIn($receptionist)->get($url)->assertForbidden();
        }
    }

    public function test_dashboard_cards_follow_permissions_and_the_transfer_badge_counts_what_waits(): void
    {
        $lab = $this->createLab();
        $this->assertContains('appointments_today', $this->nav($this->staff($lab, 'Receptionist'))['cards']);
        $this->assertNotContains('appointments_today', $this->nav($this->staff($lab, 'Technician'))['cards']);
        $this->assertContains('pending_transfers', $this->nav($this->staff($lab, 'Technician'))['cards']);

        $items = collect($this->nav($lab['owner'])['items']);
        $this->assertNull($items->firstWhere('key', 'transfers'), 'Sample transfers is a tab under Samples, not a sidebar entry');
        $this->assertNull($items->firstWhere('route', 'samples.transfers'), 'nothing in the sidebar links to the removed entry');
        $row = $items->firstWhere('key', 'samples');
        $this->assertSame('/samples', $row['href']);
        $this->assertSame(0, $row['badge'], 'the waiting-tubes badge sits on Samples');
        $this->assertLessThanOrEqual(8, count(NavBuilder::GROUPS), 'six staff groups, the optional Insurance group (shown only while the module is on) and the patient portal');
    }

    public function test_the_plan_page_opens_for_browsers_and_stays_json_for_scripts(): void
    {
        $owner = $this->createLab()['owner'];
        $this->signIn($owner)->get('/access/plan')->assertOk()->assertInertia(fn ($p) => $p->component('Access/Plan')->has('plan.users')->has('company.name'));
        $this->signIn($owner)->getJson('/access/plan')->assertOk()->assertJsonStructure(['data' => ['users', 'branches', 'modules']]);
    }
}
