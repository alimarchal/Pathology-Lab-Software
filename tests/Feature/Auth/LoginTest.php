<?php

namespace Tests\Feature\Auth;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login_and_login_page_renders(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));
    }

    /** The second sign-in step once had a controller but no page: everybody with two-factor on was locked out. */
    public function test_the_two_factor_step_has_a_page(): void
    {
        $lab = $this->createLab();
        $this->get('/two-factor-challenge')->assertRedirect('/login');
        $this->withSession(['two_factor' => ['user_id' => $lab['owner']->id, 'remember' => false, 'expires' => now()->addMinutes(5)->timestamp]])
            ->get('/two-factor-challenge')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/TwoFactorChallenge', true));
    }

    public function test_user_can_log_in_and_receives_shared_auth_props(): void
    {
        $lab = $this->createLab();

        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($lab['owner']);
        $this->assertNotNull($lab['owner']->fresh()->last_login_at);

        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('auth.user.email', $lab['owner']->email)
            ->where('auth.company.id', $lab['company']->id)
            ->where('auth.branch.current.id', $lab['branch']->id)
            ->where('auth.roles', ['Owner'])
            ->has('auth.permissions', fn (Assert $p) => $p->etc())
            ->has('auth.branch.available', 1));

        $this->assertSame(1, DB::table('audit_logs')->where('event', 'login')->where('auditable_id', $lab['owner']->id)->count());
    }

    public function test_wrong_password_and_inactive_user_are_rejected(): void
    {
        $lab = $this->createLab();

        $this->from('/login')->post('/login', ['email' => $lab['owner']->email, 'password' => 'nope'])
            ->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();

        $lab['owner']->forceFill(['is_active' => false])->save();
        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_is_throttled_after_repeated_failures(): void
    {
        $lab = $this->createLab();

        foreach (range(1, 5) as $_) {
            $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'bad']);
        }

        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_logout_ends_the_session_and_is_audited(): void
    {
        $lab = $this->createLab();

        $this->actingAs($lab['owner'])->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'logout')->count());
    }

    public function test_user_can_switch_only_to_an_allowed_branch(): void
    {
        $lab = $this->createLab();
        $other = $this->createLab('Other');
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $lab['company']->id, 'code' => 'NORTH']));

        // Receptionist is limited to the branches in branch_user.
        $user = $this->staff($lab, 'Receptionist');

        $this->actingAs($user)->post('/branch/switch', ['branch_id' => $north->id])->assertSessionHasErrors('branch_id');
        $this->post('/branch/switch', ['branch_id' => $other['branch']->id])->assertSessionHasErrors('branch_id');
        $this->post('/branch/switch', ['branch_id' => null])->assertSessionHasErrors('branch_id');

        $user->grantBranches([$north->id]);
        $this->post('/branch/switch', ['branch_id' => $north->id])->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('auth.branch.current.id', $north->id));

        // The owner (branches.view_all) may pick "all branches".
        $this->flushSession(); // different user, different password hash: AuthenticateSession would otherwise end the session
        $this->actingAs($lab['owner'])->post('/branch/switch', ['branch_id' => null])->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('auth.branch.current', null)->has('auth.branch.available', 2));
    }

    public function test_user_factory_without_company_has_no_tenant(): void
    {
        $this->assertTrue(User::factory()->create()->isPlatformAdmin());
    }
}
