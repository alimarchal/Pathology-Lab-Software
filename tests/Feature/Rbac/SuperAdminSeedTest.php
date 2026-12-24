<?php

namespace Tests\Feature\Rbac;

use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Access\AccessTestCase;

class SuperAdminSeedTest extends AccessTestCase
{
    private function platformAdmins(): int
    {
        return DB::table('users')->whereNull('company_id')->count();
    }

    public function test_local_fallback_creates_a_demo_super_admin_with_forced_password_change(): void
    {
        $this->seed(SuperAdminSeeder::class);
        $this->seed(SuperAdminSeeder::class); // idempotent

        $u = User::query()->withoutGlobalScopes()->where('email', SuperAdminSeeder::DEMO_EMAIL)->firstOrFail();
        $this->assertNull($u->company_id);
        $this->assertTrue($u->isPlatformAdmin());
        $this->assertTrue($u->must_change_password);
        $this->assertTrue(Hash::check(SuperAdminSeeder::DEMO_PASSWORD, $u->password));
        $this->assertSame(1, $this->platformAdmins());
        $this->signIn($u)->get('/platform')->assertOk();
    }

    public function test_production_without_env_values_creates_nobody(): void
    {
        $this->app['env'] = 'production';
        $this->seed(SuperAdminSeeder::class);
        $this->assertSame(0, $this->platformAdmins());
    }

    public function test_command_creates_updates_and_validates_without_echoing_the_password(): void
    {
        $this->artisan('lab:superadmin', ['--email' => 'root@example.test', '--password' => 'short'])->assertFailed();
        $this->assertSame(0, $this->platformAdmins());

        $this->artisan('lab:superadmin', ['--email' => 'root@example.test', '--password' => 'a-very-long-pass-1'])->doesntExpectOutputToContain('a-very-long-pass-1')->assertSuccessful();
        $this->artisan('lab:superadmin', ['--email' => 'root@example.test', '--password' => 'another-long-pass-2'])->assertSuccessful();

        $this->assertSame(1, $this->platformAdmins());
        $u = User::query()->withoutGlobalScopes()->where('email', 'root@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('another-long-pass-2', $u->password));
        $this->assertFalse($u->must_change_password);
    }

    public function test_command_refuses_an_email_that_belongs_to_a_company_user(): void
    {
        $lab = $this->createLab();
        $this->artisan('lab:superadmin', ['--email' => $lab['owner']->email, '--password' => 'a-very-long-pass-1'])->assertFailed();
        $this->assertNotNull($lab['owner']->fresh()->company_id);
    }
}
