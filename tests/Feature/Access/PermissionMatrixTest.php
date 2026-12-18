<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\UserAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;

/** Role defaults, extra grants, per-user denies, plan limits, cross-company isolation, escalation guards, temp passwords. */
class PermissionMatrixTest extends AccessTestCase
{
    public function test_role_defaults_give_each_role_its_own_permissions(): void
    {
        $lab = $this->createLab();
        $receptionist = $this->staff($lab, 'Receptionist');
        $technician = $this->staff($lab, 'Technician');

        $this->assertTrue($this->allowed($receptionist, 'orders.create'));
        $this->assertFalse($this->allowed($receptionist, 'results.approve'));
        $this->assertFalse($this->allowed($receptionist, 'users.create'));
        $this->assertTrue($this->allowed($technician, 'results.enter'));
        $this->assertFalse($this->allowed($technician, 'orders.create'));
        $this->assertTrue($this->allowed($lab['owner'], 'users.create'));
    }

    public function test_an_extra_direct_grant_adds_one_permission_and_is_audited(): void
    {
        $lab = $this->createLab();
        $tech = $this->staff($lab, 'Technician');
        $this->assertFalse($this->allowed($tech, 'reports.view'));

        $this->actingAs($lab['owner'])->putJson("/access/users/{$tech->id}/overrides", ['grants' => ['reports.view'], 'denies' => []])->assertOk();

        $this->assertTrue($this->allowed($tech, 'reports.view'));
        $this->assertTrue($this->allowed($tech, 'results.enter'), 'role permissions are untouched');
        $this->assertTrue(DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('auditable_id', $tech->id)->where('event', 'custom')
            ->whereRaw("new_values->>'action' = 'permission_overrides_set'")->exists());
    }

    public function test_a_per_user_deny_beats_the_role_a_direct_grant_and_the_route_middleware(): void
    {
        $lab = $this->createLab();
        $receptionist = $this->staff($lab, 'Receptionist');
        $this->assertTrue($this->allowed($receptionist, 'orders.create'));

        $this->actingAs($lab['owner'])->putJson("/access/users/{$receptionist->id}/overrides", [
            'grants' => ['orders.create'], 'denies' => [['permission' => 'orders.create', 'reason' => 'training period']],
        ])->assertOk();

        $this->assertFalse($this->allowed($receptionist, 'orders.create'), 'deny wins over role and direct grant');
        $this->assertTrue($this->allowed($receptionist, 'orders.view'), 'other permissions stay');

        // the route-level `permission:` middleware honours it too (patients.view stays allowed, orders.view denied below)
        $this->actingAs($lab['owner'])->putJson("/access/users/{$receptionist->id}/overrides", ['grants' => [], 'denies' => [['permission' => 'orders.view']]])->assertOk();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn(User::query()->findOrFail($receptionist->id))->get('/orders')->assertForbidden();
        $this->get('/patients')->assertOk();

        $this->assertTrue(DB::table('audit_logs')->where('auditable_id', $receptionist->id)->whereRaw("new_values->>'action' = 'permission_overrides_set'")->exists());
        $this->assertSame(1, DB::table('user_permission_denies')->where('user_id', $receptionist->id)->count());
    }

    public function test_effective_permissions_explain_why(): void
    {
        $lab = $this->createLab();
        $user = $this->staff($lab, 'Receptionist');
        $this->actingAs($lab['owner'])->putJson("/access/users/{$user->id}/overrides", ['grants' => ['reports.sign'], 'denies' => [['permission' => 'orders.cancel', 'reason' => 'no cancellations']]])->assertOk();

        $why = $this->getJson("/access/users/{$user->id}/effective/orders.cancel")->assertOk()->json('data');
        $this->assertFalse($why['allowed']);
        $this->assertTrue($why['denied']);
        $this->assertSame(['Receptionist'], $why['via_roles']);
        $this->assertStringContainsString('no cancellations', $why['summary']);

        $grant = $this->getJson("/access/users/{$user->id}/effective/reports.sign")->json('data');
        $this->assertTrue($grant['allowed']);
        $this->assertTrue($grant['direct_grant']);

        $all = $this->getJson("/access/users/{$user->id}/effective")->assertOk()->json('data');
        $this->assertContains('orders.create', $all['allowed']);
        $this->assertNotContains('orders.cancel', $all['allowed']);
        $this->assertNotEmpty($all['groups']);

        $this->getJson("/access/users/{$user->id}/effective/not.real")->assertNotFound();
    }

    public function test_plan_limits_cap_active_users_and_branches(): void
    {
        $lab = $this->createLab();
        DB::table('companies')->where('id', $lab['company']->id)->update(['max_users' => 2, 'max_branches' => 1]);
        $this->actingAs($lab['owner']);

        $this->postJson('/access/users', $this->userPayload($lab))->assertCreated();   // owner + 1 = 2
        $this->postJson('/access/users', $this->userPayload($lab))->assertStatus(422)->assertJsonValidationErrors('plan');

        $this->postJson('/access/branches', ['code' => 'B2', 'name' => 'Second'])->assertStatus(422)->assertJsonValidationErrors('plan');

        // deactivating frees a seat
        $second = User::query()->where('company_id', $lab['company']->id)->where('id', '!=', $lab['owner']->id)->firstOrFail();
        $this->postJson("/access/users/{$second->id}/deactivate")->assertOk();
        $this->postJson('/access/users', $this->userPayload($lab))->assertCreated();
        // ...and reactivating the old one is now over the limit
        $this->postJson("/access/users/{$second->id}/activate")->assertStatus(422);

        DB::table('companies')->where('id', $lab['company']->id)->update(['max_branches' => 2]);
        $this->postJson('/access/branches', ['code' => 'B2', 'name' => 'Second'])->assertCreated();
    }

    public function test_modules_outside_the_plan_are_blocked_for_everyone_in_the_company(): void
    {
        $lab = $this->createLab();
        $this->assertTrue($this->allowed($lab['owner'], 'items.view'));

        DB::table('companies')->where('id', $lab['company']->id)->update(['enabled_modules' => json_encode(['patients', 'orders'])]);

        $this->assertFalse($this->allowed($lab['owner'], 'items.view'), 'inventory module is not in the plan');
        $this->assertFalse($this->allowed($lab['owner'], 'invoices.view'));
        $this->assertTrue($this->allowed($lab['owner'], 'orders.view'));
        $this->assertTrue($this->allowed($lab['owner'], 'users.view'), 'core modules are always on');

        $this->actingAs($lab['owner'])->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('nav.items', fn ($items) => collect($items)->pluck('key')->doesntContain('inventory')));
    }

    public function test_company_admin_cannot_read_or_change_another_company(): void
    {
        $a = $this->createLab('Lab A');
        $b = $this->createLab('Lab B');
        $bUser = $this->staff($b, 'Receptionist');
        $this->actingAs($a['owner']);

        $this->getJson("/access/users/{$bUser->id}")->assertNotFound();
        $this->patchJson("/access/users/{$bUser->id}", ['name' => 'x'])->assertNotFound();
        $this->postJson("/access/users/{$bUser->id}/reset-password")->assertNotFound();
        $this->putJson("/access/users/{$bUser->id}/overrides", ['grants' => [], 'denies' => []])->assertNotFound();
        $this->getJson('/access/roles/'.$this->roleId($b, 'Technician'))->assertNotFound();
        $this->getJson('/access/branches/'.$b['branch']->id)->assertNotFound();

        // B's role / branch ids are rejected when creating A's users
        $this->postJson('/access/users', ['name' => 'X', 'email' => 'x@a.test', 'role_ids' => [$this->roleId($b, 'Technician')], 'branch_ids' => [$a['branch']->id]])->assertStatus(422);
        $this->postJson('/access/users', ['name' => 'X', 'email' => 'x2@a.test', 'role_ids' => [$this->roleId($a, 'Technician')], 'branch_ids' => [$b['branch']->id]])->assertStatus(422);

        $list = $this->getJson('/access/users')->assertOk()->json('users.data');
        $this->assertNotContains($bUser->id, array_column($list, 'id'));
    }

    public function test_an_administrator_cannot_hand_out_permissions_they_do_not_hold(): void
    {
        $lab = $this->createLab();
        // a manager who may manage users but lacks reports.sign
        $roleId = DB::table('roles')->insertGetId(['id' => Str::uuid7()->toString(), 'company_id' => $lab['company']->id, 'name' => 'Lite Admin', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()], 'id');
        foreach (['users.view', 'users.create', 'users.update', 'users.assign_roles', 'roles.view', 'roles.manage', 'dashboard.view'] as $p) {
            DB::table('role_has_permissions')->insert(['permission_id' => DB::table('permissions')->where('name', $p)->value('id'), 'role_id' => $roleId]);
        }
        $admin = $this->staff($lab, 'Receptionist');
        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $admin->getMorphClass(), 'model_id' => $admin->id, 'company_id' => $lab['company']->id]);
        $target = $this->staff($lab, 'Technician');

        $this->actingAs($admin)->putJson("/access/users/{$target->id}/overrides", ['grants' => ['reports.sign'], 'denies' => []])->assertStatus(422)->assertJsonValidationErrors('grants');
        $this->postJson('/access/roles', ['name' => 'Bigger', 'permissions' => ['reports.sign']])->assertStatus(422);
        // assigning the Pathologist role (has reports.sign) is escalation too
        $this->putJson("/access/users/{$target->id}/roles", ['role_ids' => [$this->roleId($lab, 'Pathologist')]])->assertStatus(422);
        // and only an Owner may touch Owner accounts / the Owner role
        $this->putJson("/access/users/{$target->id}/roles", ['role_ids' => [$this->roleId($lab, 'Owner')]])->assertStatus(422);
        $this->postJson("/access/users/{$lab['owner']->id}/reset-password")->assertStatus(422);
        // nobody edits their own roles or overrides
        $this->putJson("/access/users/{$admin->id}/overrides", ['grants' => [], 'denies' => []])->assertStatus(422);
    }

    public function test_the_last_owner_cannot_be_removed_and_nobody_deactivates_themselves(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner'])->postJson("/access/users/{$lab['owner']->id}/deactivate")->assertStatus(422);

        $second = $this->staff($lab, 'Branch Manager');
        $this->putJson("/access/users/{$second->id}/roles", ['role_ids' => [$this->roleId($lab, 'Owner')]])->assertOk();

        // with a second Owner in place the first may be deactivated by that second Owner (not by themselves)
        $this->signIn(User::query()->findOrFail($second->id))->postJson("/access/users/{$lab['owner']->id}/deactivate")->assertOk();
        $this->assertFalse(User::query()->findOrFail($lab['owner']->id)->is_active);
        // ...but now the remaining Owner is the last one
        $this->postJson("/access/users/{$second->id}/deactivate")->assertStatus(422);
    }

    public function test_user_lifecycle_temp_password_forced_change_and_landing(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner']);

        $created = $this->postJson('/access/users', $this->userPayload($lab, 'Receptionist', ['email' => 'front@lab.test', 'discount_limit_percent' => 10, 'cash_shift_rule' => 'required']))->assertCreated();
        $temp = $created->json('data.temp_password');
        $user = User::query()->where('email', 'front@lab.test')->firstOrFail();
        $this->assertTrue(Hash::check($temp, $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertSame('10.00', $user->discount_limit_percent);
        $this->assertSame('required', $user->cash_shift_rule);
        $this->assertNotNull($user->temp_password_expires_at);
        $this->assertSame(0, DB::table('audit_logs')->where('company_id', $lab['company']->id)->whereRaw('new_values::text like ?', ["%{$temp}%"])->count(), 'the temporary password is never audited');

        // sign in as that user in a clean session: everything redirects to the change-password screen
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post('/login', ['email' => 'front@lab.test', 'password' => $temp])->assertRedirect();
        $this->get('/orders')->assertRedirect(route('password.change'));
        $this->get('/account/password')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Account/ChangePassword')->where('forced', true));

        $this->put('/account/password', ['current_password' => $temp, 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->put('/account/password', ['current_password' => $temp, 'password' => 'NewStrongPass9', 'password_confirmation' => 'NewStrongPass9'])->assertRedirect();

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->get('/patients')->assertOk();

        // receptionist lands on "new order"
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('nav.landing.key', 'new_order'));
    }

    public function test_reset_password_forces_change_and_signs_the_user_out_everywhere(): void
    {
        $lab = $this->createLab();
        $user = $this->staff($lab, 'Technician');
        $token = $user->createToken('t', ['results.view'])->plainTextToken;
        DB::table('sessions')->insert(['id' => 'sess-1', 'user_id' => $user->id, 'payload' => 'x', 'last_activity' => time()]);

        $temp = $this->actingAs($lab['owner'])->postJson("/access/users/{$user->id}/reset-password")->assertOk()->json('data.temp_password');

        $fresh = User::query()->findOrFail($user->id);
        $this->assertTrue(Hash::check($temp, $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertNotEmpty($token);
    }

    public function test_navigation_is_computed_per_role_with_the_counter_first_landing(): void
    {
        $lab = $this->createLab();
        $cases = ['Receptionist' => 'new_order', 'Technician' => 'worklist', 'Pathologist' => 'approval_queue', 'Accountant' => 'day_close', 'Store Keeper' => 'stock', 'Owner' => 'dashboard'];

        foreach ($cases as $role => $landing) {
            $user = $role === 'Owner' ? $lab['owner'] : $this->staff($lab, $role);
            $this->signIn($user)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
                ->where('nav.landing.key', $landing)
                ->has('nav.items')
                ->has('nav.modules')
                ->where('auth.permissions', fn ($perms) => collect($perms)->diff(app(EffectivePermissions::class)->names($user))->isEmpty()));
        }

        // a Technician sees no Billing menu and no Users card; the Owner's Settings hub holds Users and access (not the sidebar: addendum 23)
        $nav = fn ($user) => $this->signIn($user)->get('/dashboard')->viewData('page')['props']['nav'];
        $hubKeys = fn ($user) => collect($nav($user)['hub'])->flatMap(fn ($g) => collect($g['items'])->pluck('key'));
        $tech = collect($nav($this->staff($lab, 'Technician'))['items'])->pluck('key');
        $this->assertTrue($tech->doesntContain('billing') && $hubKeys($this->staff($lab, 'Technician'))->doesntContain('users'));
        $this->assertTrue($hubKeys($lab['owner'])->contains('users'));
        $this->assertTrue(collect($nav($lab['owner'])['items'])->pluck('key')->doesntContain('access.users'), 'users and roles are Settings cards, not sidebar entries');
    }

    public function test_a_custom_role_landing_and_clone_and_rename_work(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner']);

        $clone = $this->postJson('/access/roles', ['name' => 'Night Receptionist', 'clone_from' => $this->roleId($lab, 'Receptionist')])->assertCreated()->json('data.id');
        $role = collect($this->getJson('/access/roles')->json('roles'))->firstWhere('id', $clone);
        $this->assertSame('new_order', $role['landing']);
        $this->assertContains('orders.create', $role['permissions']);

        $this->patchJson("/access/roles/{$clone}", ['name' => 'Evening Desk', 'permissions' => ['orders.view', 'patients.view'], 'landing' => 'dashboard'])->assertOk();
        $role = collect($this->getJson('/access/roles')->json('roles'))->firstWhere('id', $clone);
        $this->assertSame(['orders.view', 'patients.view'], $role['permissions']);
        $this->assertSame('Evening Desk', $role['name']);

        // renaming a default role keeps its landing
        $tech = $this->roleId($lab, 'Technician');
        $this->patchJson("/access/roles/{$tech}", ['name' => 'Bench Tech'])->assertOk();
        $this->assertSame('worklist', collect($this->getJson('/access/roles')->json('roles'))->firstWhere('id', $tech)['landing']);

        // built-in roles are locked; a role in use cannot be deleted; unused custom roles can
        $this->patchJson('/access/roles/'.$this->roleId($lab, 'Owner'), ['name' => 'Boss'])->assertStatus(422);
        $this->deleteJson('/access/roles/'.$this->roleId($lab, 'Owner'))->assertStatus(422);
        $user = $this->staff($lab, 'Receptionist');
        $this->deleteJson('/access/roles/'.$this->roleId($lab, 'Receptionist'))->assertStatus(422);
        $this->deleteJson("/access/roles/{$clone}")->assertOk();
        $this->assertNotNull($user);
        $this->getJson('/access/permissions')->assertOk()->assertJsonPath('data.0.group', 'dashboard');
    }

    public function test_users_index_filters_sorts_and_exposes_the_contract(): void
    {
        $lab = $this->createLab();
        $this->staff($lab, 'Technician');
        $this->staff($lab, 'Receptionist');

        $this->actingAs($lab['owner'])->get('/access/users?filter[role]=Technician&sort=-name')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Access/Users/Index')
            ->has('users.data', 1)
            ->has('users.data.0', fn (Assert $u) => $u->where('roles', ['Technician'])->hasAll(['id', 'name', 'email', 'is_active', 'branches', 'cash_shift_rule', 'discount_limit_percent', 'must_change_password', 'two_factor_enabled'])->etc())
            ->has('roles')->has('branches')->has('plan.users.used')->has('plan.branches.max'));

        $this->get("/access/users/{$lab['owner']->id}")->assertInertia(fn (Assert $p) => $p->component('Access/Users/Show')->has('user')->has('overrides.grants')->has('effective')->has('catalogue'));
    }

    public function test_people_without_the_permission_cannot_use_the_module(): void
    {
        $lab = $this->createLab();
        $tech = $this->staff($lab, 'Technician');

        $this->actingAs($tech)->getJson('/access/users')->assertForbidden();
        $this->postJson('/access/users', $this->userPayload($lab))->assertForbidden();
        $this->getJson('/access/roles')->assertForbidden();
        $this->getJson('/access/branches')->assertForbidden();
    }

    public function test_only_a_platform_admin_can_change_the_plan(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner'])->putJson("/platform/companies/{$lab['company']->id}/plan", ['max_users' => 3, 'max_branches' => null, 'enabled_modules' => null])->assertForbidden();

        $platform = User::factory()->create();
        $this->signIn($platform)->putJson("/platform/companies/{$lab['company']->id}/plan", ['max_users' => 3, 'max_branches' => 2, 'enabled_modules' => ['patients', 'orders']])->assertOk();
        $this->assertSame(3, $lab['company']->fresh()->max_users);
        $this->putJson("/platform/companies/{$lab['company']->id}/plan", ['max_users' => 3, 'max_branches' => 2, 'enabled_modules' => ['nonsense']])->assertStatus(422);
    }

    public function test_service_level_overrides_flush_the_cache(): void
    {
        $lab = $this->createLab();
        $user = User::query()->findOrFail($this->staff($lab, 'Receptionist')->id);
        $svc = app(UserAccessService::class);
        $this->actingAs($lab['owner']);

        $this->assertTrue($this->allowed($user, 'orders.create'));
        $svc->setOverrides($lab['owner'], $user, [], [['permission' => 'orders.create']]);
        $this->assertFalse($this->allowed($user, 'orders.create'));
        $svc->setOverrides($lab['owner'], $user, [], []);
        $this->assertTrue($this->allowed($user, 'orders.create'));
    }
}
