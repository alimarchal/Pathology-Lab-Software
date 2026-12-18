<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Platform admins land on a small console (companies, caps, user counts, audited enter) instead of a 403 dashboard; company users never see it. */
class PlatformConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return $this->asSystem(fn () => User::factory()->create(['email' => 'platform@example.test']));
    }

    public function test_platform_admin_login_lands_on_the_console_and_dashboard_redirects_there(): void
    {
        $this->admin();

        $this->post('/login', ['email' => 'platform@example.test', 'password' => 'password'])->assertRedirect('/platform');
        $this->get('/platform')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Platform/Console'));
        $this->get('/dashboard')->assertRedirect('/platform');
        $this->get('/')->assertRedirect('/platform');
    }

    public function test_company_users_get_403_on_the_console_and_keep_their_dashboard(): void
    {
        $lab = $this->createLab();

        $this->actingAs($lab['owner'])->get('/platform')->assertForbidden();
        $this->actingAs($lab['owner'])->getJson('/platform/companies')->assertForbidden();
        $this->actingAs($lab['owner'])->get('/dashboard')->assertOk();
    }

    public function test_companies_list_shows_caps_user_counts_and_created_date_and_filters(): void
    {
        $a = $this->createLab('Alpha Diagnostics');
        $this->createLab('Beta Labs');
        $this->asSystem(fn () => DB::table('companies')->where('id', $a['company']->id)->update(['max_users' => 5, 'max_branches' => 2]));
        $this->staff($a, 'Receptionist');

        $admin = $this->admin();
        $res = $this->actingAs($admin)->getJson('/platform/companies?filter[search]=alpha')->assertOk();
        $row = $res->json('data.0');
        $this->assertCount(1, $res->json('data'));
        $this->assertSame($a['company']->id, $row['id']);
        $this->assertSame(2, $row['users_count'], 'owner + receptionist');
        $this->assertSame(1, $row['branches_count']);
        $this->assertSame(5, $row['max_users']);
        $this->assertSame(2, $row['max_branches']);
        $this->assertNotEmpty($row['created_at']);

        $this->assertCount(2, $this->actingAs($admin)->getJson('/platform/companies')->json('data'));
        $this->getJson('/platform/companies?sort=-users_count')->assertOk()->assertJsonPath('data.0.id', $a['company']->id);
    }

    public function test_entering_a_company_is_audited_and_leaving_returns_to_the_console(): void
    {
        $lab = $this->createLab('Gamma Lab');
        $admin = $this->admin();

        $this->actingAs($admin)->post('/platform/acting-company', ['company_id' => $lab['company']->id])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p->where('auth.acting_company', true));

        $log = DB::table('audit_logs')->where('event', 'acting_company')->where('company_id', $lab['company']->id)->first();
        $this->assertNotNull($log);
        $this->assertSame($admin->id, $log->platform_user_id);
        $this->assertSame('enter', json_decode($log->new_values, true)['action']);

        $this->delete('/platform/acting-company')->assertRedirect('/platform');
        $this->assertSame(2, DB::table('audit_logs')->where('event', 'acting_company')->where('company_id', $lab['company']->id)->count());
    }

    public function test_a_company_user_cannot_enter_another_company(): void
    {
        $a = $this->createLab('Delta');
        $b = $this->createLab('Epsilon');

        $this->actingAs($a['owner'])->post('/platform/acting-company', ['company_id' => $b['company']->id])->assertForbidden();
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'acting_company')->count());
    }
}
