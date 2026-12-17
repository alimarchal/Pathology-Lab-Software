<?php

namespace Tests\Feature\Audit;

use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Platform\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_update_delete_restore_are_written_with_old_and_new_values(): void
    {
        $lab = $this->createLab();
        $this->actingAs($lab['owner']);

        $patient = Patient::factory()->forBranch($lab['branch'])->create(['name' => 'Ahmed']);
        $patient->update(['name' => 'Ahmed Khan']);
        $patient->delete();
        $patient->restore();

        $events = AuditLog::where('auditable_type', Patient::class)->where('auditable_id', $patient->id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted', 'restored'], $events->pluck('event')->all());
        $this->assertSame('Ahmed', $events[1]->old_values['name']);
        $this->assertSame('Ahmed Khan', $events[1]->new_values['name']);
        $this->assertSame($lab['owner']->id, $events[0]->user_id);
        $this->assertSame($lab['company']->id, $events[0]->company_id);
        $this->assertArrayNotHasKey('updated_at', $events[1]->new_values);
    }

    public function test_branch_and_request_metadata_are_recorded(): void
    {
        $lab = $this->createLab();
        $order = $this->inLab($lab, fn () => Order::factory()->forBranch($lab['branch'])->create());

        $log = $this->inLab($lab, fn () => AuditLog::where('auditable_type', Order::class)->where('auditable_id', $order->id)->first());

        $this->assertSame($lab['branch']->id, $log->branch_id);
        $this->assertSame('created', $log->event);
    }

    public function test_audit_row_rolls_back_with_the_business_transaction(): void
    {
        $lab = $this->createLab();
        $before = DB::table('audit_logs')->count();

        try {
            DB::transaction(function () use ($lab) {
                $this->inLab($lab, fn () => Patient::factory()->forBranch($lab['branch'])->create());
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, DB::table('audit_logs')->count());
    }

    public function test_audit_log_is_append_only_and_tenant_scoped(): void
    {
        $a = $this->createLab('A');
        $b = $this->createLab('B');
        $this->inLab($a, fn () => Patient::factory()->forBranch($a['branch'])->create());
        $this->inLab($b, fn () => Patient::factory()->forBranch($b['branch'])->create());

        $this->actingAs($a['owner']);
        $this->assertSame([$a['company']->id], AuditLog::pluck('company_id')->unique()->values()->all());

        $this->expectException(LogicException::class);
        AuditLog::first()->update(['event' => 'custom']);
    }
}
