<?php

namespace Tests\Feature\Security;

use App\Actions\ActAsCompany;
use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Fixtures\CountPatientsJob;
use Tests\TestCase;

class TenancyHardeningTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
        $this->asSystem(function () {
            Patient::factory()->forBranch($this->a['branch'])->count(2)->create();
            Patient::factory()->forBranch($this->b['branch'])->count(3)->create();
        });
    }

    public function test_with_no_tenant_patient_count_is_zero(): void
    {
        $this->assertSame(0, Patient::count());
        $this->assertSame(0, Patient::withTrashed()->count());
        $this->assertSame(5, $this->asSystem(fn () => Patient::count()));
    }

    public function test_job_without_company_is_rejected_and_with_company_is_scoped(): void
    {
        $job = new CountPatientsJob;
        $middleware = $job->middleware()[0];

        try {
            $middleware->handle($job, fn ($j) => $j->handle());
            $this->fail('A job without a company must not run.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('company id', $e->getMessage());
        }

        $job->forTenant($this->b['company']->id);
        $middleware->handle($job, fn ($j) => $j->handle());
        $this->assertSame(3, CountPatientsJob::$seen);
        $this->assertSame(0, Patient::count(), 'tenant context must not leak after the job');
    }

    public function test_platform_admin_sees_nothing_until_entering_a_company_and_entry_is_audited(): void
    {
        $admin = User::factory()->create(); // company_id NULL
        $this->assertTrue($admin->isPlatformAdmin());

        $this->actingAs($admin);
        $this->assertSame(0, Patient::count());
        $this->assertSame(0, Branch::count());

        // a tenant user may not use the action
        try {
            app(ActAsCompany::class)->enter($this->a['owner'], $this->b['company'], $this->app['session.store']);
            $this->fail('tenant users must not act as another company');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->post('/platform/acting-company', ['company_id' => $this->b['company']->id])->assertRedirect('/dashboard');

        $this->get('/dashboard')->assertOk(); // Gate::before: full rights inside the acting company only
        $tenant = app(CurrentTenant::class);
        $this->assertSame($this->b['company']->id, $tenant->companyId());
        $this->assertSame(3, Patient::count());

        $log = DB::table('audit_logs')->where('event', 'acting_company')->first();
        $this->assertSame($this->b['company']->id, $log->company_id);
        $this->assertSame($admin->id, $log->platform_user_id);
        $this->assertNull($log->user_id);

        $this->delete('/platform/acting-company')->assertRedirect('/dashboard');
        $this->assertSame(0, Patient::count());
        $this->assertSame(2, DB::table('audit_logs')->where('event', 'acting_company')->count());
    }

    public function test_tenant_user_cannot_use_the_acting_company_endpoint(): void
    {
        $this->actingAs($this->a['owner'])->post('/platform/acting-company', ['company_id' => $this->b['company']->id])->assertForbidden();
        $this->assertSame($this->a['company']->id, app(CurrentTenant::class)->companyId());
    }

    public function test_writes_need_a_concrete_accessible_branch(): void
    {
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());
        $tenant = app(CurrentTenant::class);

        // "all branches" view (branch null): reading is fine, creating a branch-owned document is not
        $this->actingAs($this->a['owner']);
        $tenant->setBranchId(null);
        $this->expectException(TenantViolationException::class);
        Order::create(['order_no' => 'ORD-NOBRANCH', 'patient_id' => $patient->id]);
    }

    public function test_user_cannot_write_into_a_branch_they_cannot_access(): void
    {
        $north = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->a['company']->id, 'code' => 'NORTH']));
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());
        $receptionist = $this->staff($this->a, 'Receptionist'); // only the main branch

        $this->actingAs($receptionist);
        app(CurrentTenant::class)->setBranchId(null);

        $this->expectException(TenantViolationException::class);
        $this->expectExceptionMessage('access');
        Order::create(['order_no' => 'ORD-NORTH', 'patient_id' => $patient->id, 'branch_id' => $north->id]);
    }
}
