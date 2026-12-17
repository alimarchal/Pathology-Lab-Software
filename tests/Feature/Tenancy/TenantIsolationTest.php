<?php

namespace Tests\Feature\Tenancy;

use App\Exceptions\TenantViolationException;
use App\Models\Branch;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
    }

    public function test_company_a_cannot_read_company_b_rows(): void
    {
        $mine = $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());
        $theirs = $this->asSystem(fn () => Patient::factory()->forBranch($this->b['branch'])->create());

        $this->actingAs($this->a['owner']);

        $this->assertSame([$mine->id], Patient::pluck('id')->all());
        $this->assertNull(Patient::find($theirs->id));
        $this->assertSame(0, Patient::whereKey($theirs->id)->count());
        $this->assertSame(1, Branch::count());
    }

    public function test_company_a_cannot_update_or_delete_company_b_rows(): void
    {
        $theirs = $this->asSystem(fn () => Patient::factory()->forBranch($this->b['branch'])->create(['name' => 'Original']));

        $this->actingAs($this->a['owner']);

        $this->assertSame(0, Patient::whereKey($theirs->id)->update(['name' => 'Hacked']));
        $this->assertSame(0, Patient::whereKey($theirs->id)->delete());

        // Even with a hydrated model instance the model-level guard refuses.
        $stale = Patient::withoutGlobalScopes()->find($theirs->id);
        $this->expectException(TenantViolationException::class);
        $stale->update(['name' => 'Hacked']);
    }

    public function test_company_a_cannot_create_rows_for_company_b(): void
    {
        $this->actingAs($this->a['owner']);

        $this->expectException(TenantViolationException::class);
        Patient::factory()->forBranch($this->b['branch'])->create();
    }

    public function test_company_id_is_filled_from_the_authenticated_user(): void
    {
        $this->actingAs($this->a['owner']);

        $patient = Patient::create(['registered_branch_id' => $this->a['branch']->id, 'mrn' => 'MRN-1', 'name' => 'Ayesha', 'sex' => 'female', 'dob' => '1990-01-01']);

        $this->assertSame($this->a['company']->id, $patient->company_id);
    }

    public function test_composite_foreign_key_blocks_cross_company_parent(): void
    {
        $patientOfB = $this->asSystem(fn () => Patient::factory()->forBranch($this->b['branch'])->create());

        // Bypass the Eloquent guards: the database itself must still refuse.
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/foreign key/i');

        app(CurrentTenant::class)->withoutTenancy(fn () => Order::unguarded(fn () => Order::create([
            'company_id' => $this->a['company']->id,
            'branch_id' => $this->a['branch']->id,
            'order_no' => 'ORD-X',
            'patient_id' => $patientOfB->id,
        ])));
    }

    public function test_branch_scope_follows_current_branch_and_all_branches_view(): void
    {
        $second = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->a['company']->id, 'code' => 'NORTH']));
        $o1 = $this->asSystem(fn () => Order::factory()->forBranch($this->a['branch'])->create());
        $o2 = $this->asSystem(fn () => Order::factory()->forBranch($second)->create());

        $this->actingAs($this->a['owner']);
        $tenant = app(CurrentTenant::class);

        $tenant->setBranchId($this->a['branch']->id);
        $this->assertSame([$o1->id], Order::pluck('id')->all());

        $tenant->setBranchId($second->id);
        $this->assertSame([$o2->id], Order::pluck('id')->all());

        $tenant->setBranchId(null);
        $this->assertEqualsCanonicalizing([$o1->id, $o2->id], Order::pluck('id')->all());
    }

    public function test_branch_id_is_filled_from_current_branch_and_other_branch_is_refused(): void
    {
        $second = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->a['company']->id, 'code' => 'NORTH']));
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());

        $this->actingAs($this->a['owner']);
        app(CurrentTenant::class)->setBranchId($this->a['branch']->id);

        $order = Order::create(['order_no' => 'ORD-1', 'patient_id' => $patient->id]);
        $this->assertSame($this->a['branch']->id, $order->branch_id);

        $this->expectException(TenantViolationException::class);
        Order::create(['order_no' => 'ORD-2', 'patient_id' => $patient->id, 'branch_id' => $second->id]);
    }

    public function test_run_as_scopes_background_work_to_one_company(): void
    {
        $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());
        $this->asSystem(fn () => Patient::factory()->forBranch($this->b['branch'])->create());

        $count = app(CurrentTenant::class)->runAs($this->b['company']->id, null, fn () => Patient::count());

        $this->assertSame(1, $count);
    }
}
