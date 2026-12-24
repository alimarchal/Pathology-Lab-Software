<?php

namespace Tests\Feature\Rbac;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Support\Platform\SuperAdminProvisioner;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Access\AccessTestCase;

/** A revoked permission is gone on the very next request: web (same open session), API token, direct URL, menus and the shared Inertia prop. */
class RevokeSemanticsTest extends AccessTestCase
{
    public function test_removing_a_permission_from_a_role_takes_effect_on_the_next_request_in_an_open_session(): void
    {
        $lab = $this->createLab();
        $tech = $this->staff($lab, 'Technician');
        $roleId = $this->roleId($lab, 'Technician');
        $this->actingAs($lab['owner']);
        $clone = $this->postJson('/access/roles', ['name' => 'Bench tech', 'clone_from' => $roleId])->assertCreated();
        $cloneId = (string) DB::table('roles')->where('company_id', $lab['company']->id)->where('name', 'Bench tech')->value('id');
        $this->putJson("/access/users/{$tech->id}/roles", ['role_ids' => [$cloneId]])->assertOk();

        // the user's own session stays open across the change
        $this->signIn($tech->fresh());
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->where('auth.permissions', fn ($perms) => collect($perms)->contains('results.enter')));

        // owner revokes results.enter + results.view from the role
        $keep = array_values(array_diff(DB::table('role_has_permissions as r')->join('permissions as p', 'p.id', '=', 'r.permission_id')->where('r.role_id', $cloneId)->pluck('p.name')->all(), ['results.enter']));
        $this->signIn($lab['owner'])->patchJson("/access/roles/{$cloneId}", ['permissions' => $keep])->assertOk();

        $this->signIn($tech->fresh())->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->where('auth.permissions', fn ($perms) => ! collect($perms)->contains('results.enter')));
        $this->assertFalse($tech->fresh()->can('results.enter'));
        $this->assertNotNull($clone);
    }

    private function perms(User $u): array
    {
        return app(EffectivePermissions::class)->names($u->fresh());
    }

    public function test_a_per_user_deny_gives_403_on_the_direct_url_and_removes_the_menu(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');

        $this->signIn($rec)->get('/patients')->assertOk();
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('nav.items', fn ($i) => collect($i)->isNotEmpty()));

        $this->signIn($lab['owner'])->putJson("/access/users/{$rec->id}/overrides", ['grants' => [], 'denies' => [['permission' => 'patients.view']]])->assertOk();

        $this->signIn($rec->fresh())->get('/patients')->assertForbidden();
        $this->getJson('/patients')->assertForbidden();
        $this->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.permissions', fn ($perms) => ! collect($perms)->contains('patients.view')));

        // lifting the deny restores it immediately
        $this->signIn($lab['owner'])->putJson("/access/users/{$rec->id}/overrides", ['grants' => [], 'denies' => []])->assertOk();
        $this->signIn($rec->fresh())->get('/patients')->assertOk();
    }

    public function test_api_token_loses_a_permission_on_the_next_call(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');
        $token = $rec->createToken('t', ['*'])->plainTextToken;

        $this->flushHeaders()->withToken($token)->getJson('/api/v1/access')->assertOk()->assertJsonPath('data.permissions', fn ($p) => in_array('orders.create', $p, true));

        $this->signIn($lab['owner'])->putJson("/access/users/{$rec->id}/overrides", ['grants' => [], 'denies' => [['permission' => 'orders.create']]])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson('/api/v1/access')->assertOk()->assertJsonPath('data.permissions', fn ($p) => ! in_array('orders.create', $p, true));
    }

    public function test_deactivating_a_user_removes_all_access_and_kills_tokens(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');
        $token = $rec->createToken('t', ['*'])->plainTextToken;

        $this->signIn($lab['owner'])->postJson("/access/users/{$rec->id}/deactivate")->assertOk();

        $this->assertSame(0, $rec->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson('/api/v1/access')->assertUnauthorized();
        $this->assertNotContains($this->signIn($rec->fresh())->get('/patients')->getStatusCode(), [200]);
    }

    public function test_a_user_with_no_role_has_no_permissions(): void
    {
        $lab = $this->createLab();
        $rec = $this->staff($lab, 'Receptionist');
        DB::table('model_has_roles')->where('model_id', $rec->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame([], $this->perms($rec));
        $this->signIn($rec->fresh())->get('/patients')->assertForbidden();
    }

    public function test_default_role_boundaries_hold(): void
    {
        $lab = $this->createLab();
        $names = fn (string $role) => $this->perms($this->staff($lab, $role));

        $rec = $names('Receptionist');
        foreach (['results.approve', 'results.verify', 'accounting.view', 'accounting.post', 'users.create', 'roles.manage'] as $p) {
            $this->assertNotContains($p, $rec, "Receptionist must not hold {$p}");
        }
        $this->assertNotContains('results.approve', $names('Technician'));
        $this->assertContains('results.approve', $names('Pathologist'));
        $this->assertNotContains('items.manage', $names('Pathologist'));
        $this->assertNotContains('results.approve', $names('Store Keeper'));
        $this->assertNotContains('results.approve', $names('Accountant'));
        $this->assertNotContains('roles.manage', $names('Branch Manager'));
    }

    public function test_platform_super_admin_has_no_company_access_until_entering_a_company(): void
    {
        $lab = $this->createLab();
        $admin = app(SuperAdminProvisioner::class)->provision('Root', 'root@platform.test', 'a-long-password-1')['user'];

        $this->signIn($admin)->get('/patients')->assertForbidden();
        $this->get('/access/users')->assertForbidden();
        $this->get('/platform')->assertOk();
        $this->assertNotNull($lab);
    }

    public function test_role_removal_through_the_service_is_blocked_while_assigned(): void
    {
        $lab = $this->createLab();
        $this->staff($lab, 'Technician');
        $this->actingAs($lab['owner'])->deleteJson('/access/roles/'.$this->roleId($lab, 'Technician'))->assertStatus(422);
    }

    public function test_a_user_without_any_role_gets_no_data_from_any_get_route(): void
    {
        $lab = $this->createLab();
        $nobody = $this->staff($lab, 'Receptionist');
        DB::table('model_has_roles')->where('model_id', $nobody->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->signIn($nobody->fresh());

        $open = ['dashboard', 'account', 'login', 'logout', 'up', 'install', 'portal', 'api/v1', 'password', 'forgot', 'reset', 'verify', 'v/', 'r/', 'book', 'public', 'csp', 'branch', 'two-factor', 'sanctum', 'storage', 'files', 'doctor', 'feedback/', 'offline', 'manifest', 'sw.js', 'lookup', 'notifications', 'lab/notifications', 'attachments', 'ui', 'help', 'settings/urdu-font'];
        $leaks = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || ! in_array('auth', $route->gatherMiddleware(), true)) {
                continue;
            }
            $uri = $route->uri();
            if (collect($open)->contains(fn ($o) => str_starts_with($uri, $o)) || $uri === '/') {
                continue;
            }
            $url = '/'.preg_replace('/\{[^}]+\}/', '00000000-0000-7000-8000-000000000000', $uri);
            $status = $this->getJson($url)->getStatusCode();
            if ($status === 200) {
                $leaks[] = $uri;
            }
        }
        $this->assertSame([], $leaks, "routes that answer 200 to a user with no role:\n".implode("\n", $leaks));
    }
}
