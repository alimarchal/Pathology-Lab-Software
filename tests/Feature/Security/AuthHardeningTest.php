<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_login_and_lockout_are_audited_with_server_side_request_id_and_untrusted_forwarded_ip(): void
    {
        $lab = $this->createLab();

        $this->withHeaders(['X-Request-Id' => 'attacker-chosen', 'X-Forwarded-For' => '6.6.6.6'])
            ->post('/login', ['email' => $lab['owner']->email, 'password' => 'nope'])
            ->assertSessionHasErrors('email');

        $failed = DB::table('audit_logs')->where('event', 'login_failed')->where('auditable_id', $lab['owner']->id)->first();
        $this->assertNotNull($failed);
        $this->assertNotSame('attacker-chosen', $failed->request_id);
        $this->assertSame(26, strlen($failed->request_id));
        $this->assertNotSame('6.6.6.6', $failed->ip_address, 'X-Forwarded-For must be ignored unless the proxy is trusted');

        foreach (range(1, 5) as $_) {
            $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'nope']);
        }
        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertSessionHasErrors('email');
        $this->assertGreaterThanOrEqual(1, DB::table('audit_logs')->where('event', 'lockout')->count());
    }

    public function test_email_only_limiter_blocks_attempts_spread_over_many_ips_and_email_is_normalised(): void
    {
        $lab = $this->createLab();
        $email = $lab['owner']->email;

        foreach (range(1, 10) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->post('/login', ['email' => strtoupper($email), 'password' => 'bad']);
        }

        // 11th attempt from a brand-new IP with the right password is still refused
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])->post('/login', ['email' => $email, 'password' => 'secret-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        RateLimiter::clear('login-email:'.sha1($email));
    }

    public function test_overlong_email_is_rejected(): void
    {
        $this->post('/login', ['email' => str_repeat('a', 250).'@x.test', 'password' => 'x'])->assertSessionHasErrors('email');
    }

    public function test_branch_switch_is_audited(): void
    {
        $lab = $this->createLab();
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $lab['company']->id, 'code' => 'NORTH']));

        $this->actingAs($lab['owner'])->post('/branch/switch', ['branch_id' => $north->id])->assertSessionHasNoErrors();

        $row = DB::table('audit_logs')->where('event', 'branch_switch')->first();
        $this->assertSame($north->id, $row->auditable_id);
        $this->assertSame($lab['owner']->id, $row->user_id);
    }

    public function test_sessions_are_invalidated_when_the_password_changes(): void
    {
        $lab = $this->createLab();

        $this->post('/login', ['email' => $lab['owner']->email, 'password' => 'secret-password'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();

        $lab['owner']->forceFill(['password' => 'changed-elsewhere-123'])->save();

        $this->app['auth']->forgetGuards(); // the test app keeps the guard's cached user between requests; a real request reloads it
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_demo_seeder_creates_a_loginable_demo_lab_and_refuses_outside_local_testing(): void
    {
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class); // idempotent

        $this->assertSame(1, DB::table('companies')->where('slug', 'demo-lab')->count());
        $this->post('/login', ['email' => DemoSeeder::OWNER_EMAIL, 'password' => DemoSeeder::OWNER_PASSWORD])->assertRedirect('/dashboard');
        $this->assertGreaterThan(100, DB::table('tests')->count());

        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);
        (new DemoSeeder)->run();
    }
}
