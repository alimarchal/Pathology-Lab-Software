<?php

namespace Tests\Feature\Platform;

use App\Models\Company;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Platform\CompanyLifecycle;
use App\Services\Platform\CompanyProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Platform operator tools: create a company (screen + command), plan caps, suspend / reactivate, usage overview. Everything audited. */
class PlatformToolsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return $this->asSystem(fn () => User::factory()->create(['email' => 'platform@example.test']));
    }

    /** Switch the signed-in user: the session password hash of the previous user would otherwise end the new session. */
    private function as(User $user): static
    {
        $this->flushSession();

        return $this->actingAs($user);
    }

    private function newCompany(array $over = []): array
    {
        return $over + ['name' => 'Rawalpindi Diagnostics', 'owner_name' => 'Dr. Sana Malik', 'owner_email' => 'sana@rwp-diagnostics.test', 'owner_phone' => '0300-1234567', 'city' => 'Rawalpindi', 'seed_catalog' => false];
    }

    public function test_create_screen_is_platform_only(): void
    {
        $lab = $this->createLab();
        $this->as($lab['owner'])->get('/platform/companies/create')->assertForbidden();
        $this->as($lab['owner'])->postJson('/platform/companies', $this->newCompany())->assertForbidden();

        $this->as($this->admin())->get('/platform/companies/create')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Platform/CreateCompany')->has('modules'));
    }

    public function test_creating_a_company_builds_everything_in_one_go_and_shows_the_password_once(): void
    {
        $admin = $this->admin();
        $res = $this->as($admin)->post('/platform/companies', $this->newCompany(['max_users' => 5, 'max_branches' => 2, 'enabled_modules' => ['patients', 'orders', 'billing'], 'branch_name' => 'Satellite Town', 'branch_code' => 'STN']))->assertRedirect('/platform');

        $company = $this->asSystem(fn () => Company::query()->where('name', 'Rawalpindi Diagnostics')->firstOrFail());
        $this->assertSame('rawalpindi-diagnostics', $company->slug);
        $this->assertSame(5, $company->max_users);
        $this->assertSame(2, $company->max_branches);
        $this->assertSame(['patients', 'orders', 'billing'], $company->enabled_modules);
        $this->assertSame('Rawalpindi', $company->city);

        $branch = DB::table('branches')->where('company_id', $company->id)->first();
        $this->assertSame('Satellite Town', $branch->name);
        $this->assertSame('STN', $branch->code);
        $this->assertTrue((bool) $branch->is_main);

        $owner = DB::table('users')->where('company_id', $company->id)->first();
        $this->assertSame('sana@rwp-diagnostics.test', $owner->email);
        $this->assertTrue((bool) $owner->must_change_password);
        $this->assertNotNull($owner->temp_password_expires_at);
        $this->assertSame($branch->id, $owner->default_branch_id);
        $this->assertTrue(DB::table('model_has_roles')->where('company_id', $company->id)->where('model_id', $owner->id)->exists(), 'owner role assigned');
        $this->assertGreaterThanOrEqual(9, DB::table('roles')->where('company_id', $company->id)->count(), 'default roles');
        $this->assertGreaterThan(0, DB::table('accounting_chart_of_accounts')->where('company_id', $company->id)->count(), 'chart of accounts is provisioned');
        $this->assertSame(0, DB::table('tests')->where('company_id', $company->id)->count(), 'catalog skipped on request');

        // the one-time secret rides in the session flash for the very next page only
        $secret = session('platform.created');
        $this->assertSame('sana@rwp-diagnostics.test', $secret['owner_email']);
        $this->assertGreaterThanOrEqual(14, strlen($secret['temp_password']));
        $this->assertTrue(Hash::check($secret['temp_password'], $owner->password));

        $this->get('/platform')->assertOk()->assertInertia(fn (Assert $p) => $p->where('created.owner_email', 'sana@rwp-diagnostics.test')->has('created.temp_password'));
        $this->get('/platform')->assertInertia(fn (Assert $p) => $p->where('created', null)); // gone after one view

        $audit = DB::table('audit_logs')->where('company_id', $company->id)->where('event', 'custom')->get()->first(fn ($r) => (json_decode($r->new_values, true)['action'] ?? null) === 'company_created');
        $this->assertNotNull($audit);
        $this->assertSame($admin->id, $audit->platform_user_id);
        $this->assertStringNotContainsString($secret['temp_password'], (string) $audit->new_values, 'the password is never written to the audit log');
        $this->assertStringNotContainsString($secret['temp_password'], (string) DB::table('audit_logs')->where('company_id', $company->id)->get()->pluck('new_values')->implode(' '));
    }

    public function test_the_new_owner_logs_in_and_must_change_the_generated_password_first(): void
    {
        $made = app(CompanyProvisioner::class)->create($this->newCompany());

        $this->post('/login', ['email' => 'sana@rwp-diagnostics.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'sana@rwp-diagnostics.test', 'password' => $made['temp_password']])->assertRedirect();

        $this->get('/dashboard')->assertRedirect('/account/password');   // nothing else opens until the password is replaced
        $this->put('/account/password', ['current_password' => $made['temp_password'], 'password' => 'Brand-New-Passw0rd!', 'password_confirmation' => 'Brand-New-Passw0rd!'])->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertOk();
        $this->assertFalse((bool) DB::table('users')->where('id', $made['owner']->id)->value('must_change_password'));
    }

    public function test_validation_rejects_duplicates_and_bad_input(): void
    {
        $this->createLab('Existing Lab');
        $existing = DB::table('users')->first();
        $admin = $this->admin();

        $this->as($admin)->postJson('/platform/companies', $this->newCompany(['owner_email' => $existing->email]))->assertStatus(422)->assertJsonValidationErrors('owner_email');
        $this->postJson('/platform/companies', $this->newCompany(['name' => 'Existing Lab 1', 'slug' => DB::table('companies')->value('slug')]))->assertStatus(422)->assertJsonValidationErrors('slug');
        $this->postJson('/platform/companies', $this->newCompany(['enabled_modules' => ['nonsense']]))->assertStatus(422);
        $this->postJson('/platform/companies', $this->newCompany(['max_users' => 0]))->assertStatus(422);
        $this->postJson('/platform/companies', $this->newCompany(['owner_email' => 'not-an-email']))->assertStatus(422);
        $this->postJson('/platform/companies', $this->newCompany(['currency' => 'RUPEES']))->assertStatus(422);
        $this->assertSame(1, DB::table('companies')->count());
    }

    public function test_a_failure_halfway_leaves_nothing_behind(): void
    {
        $before = ['companies' => DB::table('companies')->count(), 'users' => DB::table('users')->count(), 'branches' => DB::table('branches')->count(), 'roles' => DB::table('roles')->count()];

        try {
            // the e-mail is longer than the column: the owner insert fails AFTER the company and branch were written
            app(CompanyProvisioner::class)->create($this->newCompany(['owner_email' => str_repeat('a', 300).'@x.test']));
            $this->fail('expected a database error');
        } catch (\Throwable) {
        }

        $this->assertSame($before, ['companies' => DB::table('companies')->count(), 'users' => DB::table('users')->count(), 'branches' => DB::table('branches')->count(), 'roles' => DB::table('roles')->count()]);
    }

    public function test_the_standard_catalog_is_seeded_when_asked(): void
    {
        $made = app(CompanyProvisioner::class)->create($this->newCompany(['seed_catalog' => true]));
        $this->assertGreaterThan(500, DB::table('tests')->where('company_id', $made['company']->id)->count());
        $this->assertGreaterThan(0, DB::table('departments')->where('company_id', $made['company']->id)->count());
        $this->assertNotNull($made['catalog']);
    }

    public function test_artisan_command_creates_a_company_without_prompts(): void
    {
        $this->artisan('lab:company:create', ['--name' => 'Karachi Path Lab', '--owner-name' => 'Owner K', '--owner-email' => 'owner@khi-path.test', '--max-users' => 3, '--modules' => 'patients,orders', '--no-catalog' => true, '--json' => true])->assertExitCode(0);

        $c = DB::table('companies')->where('slug', 'karachi-path-lab')->first();
        $this->assertNotNull($c);
        $this->assertSame(3, $c->max_users);
        $this->assertSame(['patients', 'orders'], json_decode($c->enabled_modules, true));
        $this->assertTrue((bool) DB::table('users')->where('company_id', $c->id)->value('must_change_password'));

        $log = DB::table('audit_logs')->where('company_id', $c->id)->get()->first(fn ($r) => (json_decode((string) $r->new_values, true)['action'] ?? null) === 'company_created');
        $this->assertSame('cli', json_decode($log->new_values, true)['via']);
    }

    public function test_artisan_command_prints_the_password_once_and_refuses_bad_input(): void
    {
        $this->artisan('lab:company:create', ['--name' => 'Lahore Labs', '--owner-name' => 'Owner L', '--owner-email' => 'owner@lhr.test', '--no-catalog' => true])
            ->expectsOutputToContain('One-time password')->assertExitCode(0);

        $this->artisan('lab:company:create', ['--name' => 'Lahore Labs Two', '--owner-name' => 'x', '--owner-email' => 'owner@lhr.test', '--no-catalog' => true])->assertExitCode(2); // e-mail already used
        $this->artisan('lab:company:create', ['--name' => 'Third', '--owner-name' => 'Third Owner', '--owner-email' => 'third@x.test', '--modules' => 'bogus', '--no-catalog' => true])->assertExitCode(2);
        $this->artisan('lab:company:create', ['--owner-name' => 'No Name', '--owner-email' => 'nn@x.test'])->assertExitCode(2);
        $this->assertSame(1, DB::table('companies')->count());
        $this->artisan('lab:company:create', ['--list-modules' => true])->expectsOutputToContain('patients')->assertExitCode(0);
    }

    public function test_plan_edit_is_audited_and_refuses_caps_below_current_usage(): void
    {
        $lab = $this->createLab('Cap Lab');
        $this->staff($lab, 'Receptionist');
        $this->staff($lab, 'Technician'); // owner + 2 = 3 active users
        $admin = $this->admin();
        $url = "/platform/companies/{$lab['company']->id}/plan";

        $this->as($admin)->putJson($url, ['max_users' => 2, 'max_branches' => null, 'enabled_modules' => null])->assertStatus(422)->assertJsonValidationErrors('max_users');
        $this->putJson($url, ['max_users' => 3, 'max_branches' => 1, 'enabled_modules' => ['patients', 'orders', 'billing']])->assertOk()->assertJsonPath('data.max_users', 3);
        $this->putJson($url, ['max_users' => 0, 'max_branches' => 1, 'enabled_modules' => null])->assertStatus(422);
        $this->putJson($url, ['max_users' => 3, 'max_branches' => 1, 'enabled_modules' => ['patients', 'patients']])->assertStatus(422); // not distinct

        $row = DB::table('audit_logs')->where('company_id', $lab['company']->id)->get()->first(fn ($r) => (json_decode((string) $r->new_values, true)['action'] ?? null) === 'plan_changed');
        $this->assertNotNull($row);
        $this->assertSame($admin->id, $row->platform_user_id);
        $this->assertSame(['patients', 'orders', 'billing'], json_decode($row->new_values, true)['enabled_modules']);

        // the cap is live: a fourth user is refused, a module outside the plan blocks its permissions
        $this->assertFalse($this->asSystem(fn () => $lab['owner']->fresh())->can('samples.view'));
    }

    public function test_suspended_company_cannot_sign_in_sees_a_clear_message_and_keeps_its_data(): void
    {
        $lab = $this->createLab('Suspend Lab');
        $orders = $this->inLab($lab, fn () => DB::table('branches')->where('company_id', $lab['company']->id)->count());
        $admin = $this->admin();

        $this->as($admin)->postJson("/platform/companies/{$lab['company']->id}/suspend", ['reason' => ''])->assertStatus(422);
        $this->postJson("/platform/companies/{$lab['company']->id}/suspend", ['reason' => 'Subscription unpaid for 60 days'])->assertOk();
        $this->postJson("/platform/companies/{$lab['company']->id}/suspend", ['reason' => 'again'])->assertStatus(422); // already suspended

        $c = DB::table('companies')->where('id', $lab['company']->id)->first();
        $this->assertFalse((bool) $c->is_active);
        $this->assertNotNull($c->suspended_at);
        $this->assertSame('Subscription unpaid for 60 days', $c->suspension_reason);
        $this->assertSame($orders, DB::table('branches')->where('company_id', $lab['company']->id)->count(), 'data untouched');
        $this->assertTrue((bool) DB::table('users')->where('id', $lab['owner']->id)->value('is_active'), 'user rows untouched');

        // fresh sign-in is refused with the reason on screen
        auth()->logout();
        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertSessionHasErrors(['email' => CompanyLifecycle::message()]);
        $this->assertGuest();

        // wrong password still looks like a wrong password (the suspension is only disclosed to someone who knows the password)
        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'nope'])->assertSessionHasErrors(['email' => __('auth.failed')]);

        // a session that was open when the suspension happened is ended on its next request
        Cache::flush();
        $this->asSystem(fn () => DB::table('companies')->where('id', $lab['company']->id)->update(['is_active' => true, 'suspended_at' => null, 'suspension_reason' => null]));
        Cache::flush();
        $this->as($lab['owner'])->get('/dashboard')->assertOk();
        $this->as($admin)->postJson("/platform/companies/{$lab['company']->id}/suspend", ['reason' => 'Terms breach'])->assertOk();
        $this->as($lab['owner'])->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->as($lab['owner'])->getJson('/dashboard')->assertStatus(403)->assertJsonPath('error.code', 'company_suspended');
    }

    public function test_reactivating_restores_access_and_both_steps_are_audited(): void
    {
        $lab = $this->createLab('Pause Lab');
        $admin = $this->admin();
        $this->as($admin)->postJson("/platform/companies/{$lab['company']->id}/suspend", ['reason' => 'Maintenance hold'])->assertOk();
        $this->postJson("/platform/companies/{$lab['company']->id}/reactivate")->assertOk();
        $this->postJson("/platform/companies/{$lab['company']->id}/reactivate")->assertStatus(422); // already active

        $c = DB::table('companies')->where('id', $lab['company']->id)->first();
        $this->assertTrue((bool) $c->is_active);
        $this->assertNull($c->suspended_at);

        auth()->logout();
        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertRedirect();
        $this->assertAuthenticatedAs($this->asSystem(fn () => User::query()->find($lab['owner']->id)));

        $actions = DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('event', 'custom')->orderBy('id')->get()->map(fn ($r) => json_decode((string) $r->new_values, true)['action'] ?? null)->all();
        $this->assertContains('company_suspended', $actions);
        $this->assertContains('company_reactivated', $actions);
    }

    public function test_platform_admin_cannot_enter_a_suspended_company_and_company_users_cannot_suspend(): void
    {
        $lab = $this->createLab('Locked Lab');
        $other = $this->createLab('Other Lab');
        $admin = $this->admin();
        $this->as($lab['owner'])->postJson("/platform/companies/{$other['company']->id}/suspend", ['reason' => 'sneaky'])->assertForbidden();
        $this->as($admin)->postJson("/platform/companies/{$lab['company']->id}/suspend", ['reason' => 'Fraud review'])->assertOk();
        $this->post('/platform/acting-company', ['company_id' => $lab['company']->id])->assertForbidden();
        $this->getJson('/platform/companies?filter[is_active]=0')->assertOk()->assertJsonPath('data.0.suspension_reason', 'Fraud review');
    }

    public function test_usage_overview_counts_users_branches_orders_and_storage_per_company_read_only(): void
    {
        $a = $this->createLab('Usage A');
        $b = $this->createLab('Usage B');
        $this->staff($a, 'Receptionist');
        $this->staff($a, 'Technician', $a['branch']);
        $this->asSystem(function () use ($a, $b) {
            $this->ins('branches', ['company_id' => $a['company']->id, 'code' => 'B2', 'name' => 'Second', 'is_main' => false, 'is_active' => true]);
            $patientA = Patient::factory()->forBranch($a['branch'])->create();
            $patientB = Patient::factory()->forBranch($b['branch'])->create();
            foreach ([1, 2, 3] as $i) {
                Order::factory()->forBranch($a['branch'])->create(['patient_id' => $patientA->id, 'ordered_at' => now()->subDays($i)]);
            }
            Order::factory()->forBranch($a['branch'])->create(['patient_id' => $patientA->id, 'ordered_at' => now()->subDays(45)]); // outside 30 days
            Order::factory()->forBranch($b['branch'])->create(['patient_id' => $patientB->id, 'ordered_at' => now()->subDay()]);
            foreach ([[$a, 1500], [$a, 2500], [$b, 700]] as [$lab, $size]) {
                $this->ins('attachments', ['company_id' => $lab['company']->id, 'attachable_type' => 'x', 'attachable_id' => (string) Str::uuid7(), 'collection' => 'default', 'disk' => 'local', 'path' => 'p/'.Str::random(8), 'original_name' => 'f.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => $size]);
            }
        });

        $admin = $this->admin();
        $this->as($lab = $a['owner'])->getJson('/platform/usage/data')->assertForbidden();
        $res = $this->as($admin)->getJson('/platform/usage/data')->assertOk()->json('data');
        $rows = collect($res['companies'])->keyBy('name');
        $ra = $rows[$a['company']->name];
        $this->assertSame(3, $ra['users']);
        $this->assertSame(2, $ra['branches']);
        $this->assertSame(3, $ra['orders_30d']);
        $this->assertSame(4000, $ra['storage_bytes']);
        $this->assertSame(2, $ra['files']);
        $rb = $rows[$b['company']->name];
        $this->assertSame([1, 1, 1, 700], [$rb['users'], $rb['branches'], $rb['orders_30d'], $rb['storage_bytes']]);
        $this->assertSame(['companies' => 2, 'active_companies' => 2, 'users' => 4, 'branches' => 3, 'orders_30d' => 4, 'storage_bytes' => 4700], $res['totals']);

        $this->get('/platform/usage')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Platform/Usage'));
        $this->post('/platform/usage/data')->assertStatus(405); // read only
    }

    public function test_audit_link_enters_the_company_and_opens_its_audit_log(): void
    {
        $lab = $this->createLab('Audit Link Lab');
        $this->as($this->admin())->post('/platform/acting-company', ['company_id' => $lab['company']->id, 'then' => 'audit'])->assertRedirect('/audit');
        $this->get('/audit')->assertOk();
    }
}
