<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment\Appointment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use BuildsAppointments, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootApt();
    }

    public function test_receptionist_books_a_visit_with_tests_estimate_history_and_number(): void
    {
        $res = $this->book($this->lab, $this->lab['reception'], ['items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'package', 'id' => $this->lab['pkg']->id]]])->assertCreated();

        $this->assertMatchesRegularExpression('/^APT-\d{2}-\d{6}$/', $res->json('data.appointment_no'));
        $this->assertSame('requested', $res->json('data.status'));
        $id = $res->json('data.id');
        $this->assertSame('750.00', (string) DB::table('appointments')->where('id', $id)->value('estimated_total')); // 300 + 450
        $this->assertSame(2, DB::table('appointment_items')->where('appointment_id', $id)->count());
        $this->assertSame(['created'], DB::table('appointment_status_history')->where('appointment_id', $id)->pluck('event')->all());
        $this->assertSame(1, DB::table('audit_logs')->where('auditable_id', $id)->where('event', 'created')->count());
        // PHI never lands in the audit log
        $this->assertSame(0, DB::table('audit_logs')->where('auditable_id', $id)->where('new_values', 'like', '%'.$this->lab['hb']->name.'%')->count());
    }

    public function test_quick_create_a_new_patient_and_household_phone_is_offered_not_assumed_unique(): void
    {
        $this->lab['reception']; // phone 0300 1234567 already used by an existing patient
        $this->patient($this->lab, ['name' => 'Parent One', 'phone' => '0300-1234567']);
        $new = ['name' => 'Child One', 'sex' => 'female', 'age_years' => 6, 'phone' => '0300-1234567'];

        $r = $this->as($this->lab['reception'])->postJson('/appointments', $this->payload($this->lab, ['patient_id' => null, 'new_patient' => $new]))->assertStatus(409);
        $this->assertSame('household_exists', $r->json('reason'));
        $this->assertCount(1, $r->json('context.candidates'));

        $ok = $this->as($this->lab['reception'])->postJson('/appointments', $this->payload($this->lab, ['patient_id' => null, 'new_patient' => $new, 'confirm_household' => true]))->assertCreated();
        $this->assertNotNull($ok->json('data.patient_id'));
        $this->assertSame(2, DB::table('patients')->where('company_id', $this->lab['company']->id)->where('name', 'like', '%One')->count());
    }

    public function test_slot_must_be_on_the_grid_inside_working_hours_and_not_on_a_closed_day(): void
    {
        $this->book($this->lab, $this->lab['reception'], ['slot_start' => '03:00'])->assertStatus(422)->assertJsonPath('reason', 'invalid_slot');
        $this->book($this->lab, $this->lab['reception'], ['slot_start' => '10:07'])->assertStatus(422)->assertJsonPath('reason', 'invalid_slot');
        $sunday = now()->next('Sunday')->toDateString();
        $this->book($this->lab, $this->lab['reception'], ['date' => $sunday])->assertStatus(422)->assertJsonPath('reason', 'invalid_slot');

        $this->as($this->lab['manager'])->postJson('/settings/appointments/blackouts', ['date_from' => $this->day(), 'date_to' => $this->day(), 'reason' => 'Public holiday'])->assertCreated();
        $this->book($this->lab, $this->lab['reception'])->assertStatus(409)->assertJsonPath('reason', 'closed_day');
    }

    public function test_capacity_is_enforced_per_resource_and_override_needs_permission_and_reason(): void
    {
        $room = $this->resource($this->lab, ['capacity_per_slot' => 1]);
        $over = ['type' => 'imaging', 'resource_id' => $room->id, 'slot_start' => '09:00'];

        $this->book($this->lab, $this->lab['reception'], $over)->assertCreated();
        $full = $this->book($this->lab, $this->lab['reception'], $over)->assertStatus(409);
        $this->assertSame('slot_full', $full->json('reason'));
        $this->assertFalse($full->json('context.can_override'));

        // a receptionist cannot override even with a reason
        $this->book($this->lab, $this->lab['reception'], $over + ['override_reason' => 'Doctor asked'])->assertStatus(409);
        // a manager needs a reason ...
        $this->book($this->lab, $this->lab['manager'], $over)->assertStatus(409)->assertJsonPath('context.needs_reason', true);
        // ... and then it goes through, audited
        $ok = $this->book($this->lab, $this->lab['manager'], $over + ['override_reason' => 'Doctor asked'])->assertCreated();
        $this->assertSame('Doctor asked', DB::table('appointments')->where('id', $ok->json('data.id'))->value('capacity_override_reason'));
        $this->assertSame(1, DB::table('audit_logs')->where('auditable_id', $ok->json('data.id'))->whereRaw("new_values->>'action' = 'appointment_capacity_override'")->count());
        $this->assertSame(1, DB::table('appointment_status_history')->where('appointment_id', $ok->json('data.id'))->where('event', 'override')->count());
    }

    public function test_route_sheet_lists_the_days_home_visits_in_order_and_is_audited(): void
    {
        DB::table('tests')->where('id', $this->lab['hb']->id)->update(['fasting_required' => true]);
        $route = $this->resource($this->lab, ['kind' => 'route', 'modality' => null, 'name' => 'North route', 'capacity_per_slot' => 5, 'zone_charge' => 150]);
        $home = ['type' => 'home_collection', 'resource_id' => $route->id, 'address' => '12 Garden Road', 'city' => 'Lahore'];
        $this->book($this->lab, $this->lab['reception'], $home + ['slot_start' => '09:00'])->assertCreated();
        $this->book($this->lab, $this->lab['reception'], $home + ['slot_start' => '07:00', 'patient_id' => $this->patient($this->lab)->id])->assertCreated();
        $this->book($this->lab, $this->lab['reception'], ['slot_start' => '09:00', 'patient_id' => $this->patient($this->lab)->id])->assertCreated(); // a lab visit never shows on a route sheet

        $r = $this->as($this->lab['reception'])->getJson('/appointments/route-sheet?date='.$this->day())->assertOk();
        $rows = $r->json('rows') ?? $r->json('props.rows');
        $this->assertSame(['07:00', '09:00'], array_column($rows, 'start'));
        $this->assertSame([1, 2], array_column($rows, 'seq'));
        $this->assertTrue($rows[0]['fasting']);
        $this->assertStringContainsString('12 Garden Road', $rows[0]['address']);
        $this->assertSame(1, DB::table('audit_logs')->whereRaw("new_values->>'action' = 'appointment_route_sheet_viewed'")->count());

        $this->as($this->lab['tech'])->getJson('/appointments/route-sheet')->assertForbidden();
    }

    public function test_daily_route_capacity_and_zone_charge(): void
    {
        $route = $this->resource($this->lab, ['kind' => 'route', 'modality' => null, 'name' => 'North route', 'capacity_per_slot' => 5, 'daily_capacity' => 2, 'zone_charge' => 150]);
        $home = ['type' => 'home_collection', 'resource_id' => $route->id, 'address' => '12 Garden Road'];

        $a = $this->book($this->lab, $this->lab['reception'], $home + ['slot_start' => '07:00'])->assertCreated()->json('data.id');
        $this->assertSame('150.00', (string) DB::table('appointments')->where('id', $a)->value('visit_charge'));
        $this->assertSame('450.00', (string) DB::table('appointments')->where('id', $a)->value('estimated_total')); // 300 + 150 zone charge
        $this->book($this->lab, $this->lab['reception'], $home + ['slot_start' => '08:00'])->assertCreated();
        $this->book($this->lab, $this->lab['reception'], $home + ['slot_start' => '09:00'])->assertStatus(409)->assertJsonPath('reason', 'day_full');
        $this->book($this->lab, $this->lab['reception'], ['type' => 'home_collection', 'resource_id' => $route->id, 'slot_start' => '10:00'])->assertStatus(422)->assertJsonPath('reason', 'address_required');
    }

    public function test_same_patient_cannot_hold_two_live_bookings_in_one_slot(): void
    {
        $p = $this->patient($this->lab);
        $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id])->assertCreated();
        $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id])->assertStatus(409)->assertJsonPath('reason', 'patient_double_booked');
        $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id, 'slot_start' => '10:15'])->assertCreated(); // another time is fine
    }

    public function test_status_flow_reschedule_cancel_and_history(): void
    {
        $id = $this->book($this->lab, $this->lab['reception'])->assertCreated()->json('data.id');
        $r = $this->lab['reception'];

        $this->as($r)->postJson("/appointments/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->as($r)->postJson("/appointments/{$id}/dispatch")->assertStatus(409)->assertJsonPath('reason', 'invalid_transition'); // lab visit
        $this->as($r)->postJson("/appointments/{$id}/reschedule", ['date' => $this->day(), 'slot_start' => '11:00', 'reason' => 'Caller asked'])->assertOk()
            ->assertJsonPath('data.status', 'rescheduled')->assertJsonPath('data.slot_start', '11:00')->assertJsonPath('data.reschedule_count', 1);
        $this->as($r)->postJson("/appointments/{$id}/arrive")->assertOk()->assertJsonPath('data.status', 'arrived');
        $this->as($r)->postJson("/appointments/{$id}/cancel", ['reason' => 'x'])->assertStatus(422); // reason too short
        $this->as($r)->postJson("/appointments/{$id}/cancel", ['reason' => 'Changed mind'])->assertStatus(409)->assertJsonPath('reason', 'not_cancellable');
        $this->as($r)->postJson("/appointments/{$id}/complete")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->as($r)->postJson("/appointments/{$id}/reschedule", ['date' => $this->day(), 'slot_start' => '12:00'])->assertStatus(409)->assertJsonPath('reason', 'not_editable');

        $events = DB::table('appointment_status_history')->where('appointment_id', $id)->orderBy('created_at')->orderBy('id')->pluck('event')->all();
        $this->assertSame(['created', 'status', 'rescheduled', 'status', 'status'], $events);
        $this->assertSame($r->id, DB::table('appointment_status_history')->where('appointment_id', $id)->value('actor_id'));
    }

    public function test_cancel_frees_the_place_and_history_is_append_only(): void
    {
        $room = $this->resource($this->lab);
        $o = ['type' => 'imaging', 'resource_id' => $room->id, 'slot_start' => '09:20'];
        $id = $this->book($this->lab, $this->lab['reception'], $o)->assertCreated()->json('data.id');
        $this->book($this->lab, $this->lab['reception'], $o)->assertStatus(409);
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/cancel", ['reason' => 'Patient is unwell'])->assertOk();
        $this->book($this->lab, $this->lab['reception'], $o)->assertCreated();

        $this->expectException(QueryException::class);
        DB::table('appointment_status_history')->where('appointment_id', $id)->update(['reason' => 'tamper']);
    }

    public function test_availability_lists_slots_with_remaining_places_and_next_free(): void
    {
        $room = $this->resource($this->lab);
        $this->book($this->lab, $this->lab['reception'], ['type' => 'imaging', 'resource_id' => $room->id, 'slot_start' => '09:00'])->assertCreated();

        $d = $this->as($this->lab['reception'])->getJson('/appointments/availability?type=imaging&date='.$this->day().'&resource_id='.$room->id)->assertOk()->json('data');
        $first = collect($d['slots'])->firstWhere('start', '09:00');
        $this->assertSame(['capacity' => 1, 'booked' => 1, 'open' => 0], ['capacity' => $first['capacity'], 'booked' => $first['booked'], 'open' => $first['open']]);
        $this->assertSame(1, collect($d['slots'])->firstWhere('start', '09:20')['open']);

        $next = $this->as($this->lab['reception'])->getJson('/appointments/next-free?type=imaging&resource_id='.$room->id)->assertOk()->json('data');
        $this->assertNotEmpty($next);
    }

    public function test_permissions_follow_the_roles(): void
    {
        $this->as($this->lab['tech'])->getJson('/appointments')->assertForbidden();
        $this->as($this->lab['phleb'])->getJson('/appointments')->assertOk();
        $this->book($this->lab, $this->lab['phleb'])->assertForbidden();
        $this->as($this->lab['reception'])->getJson('/settings/appointments')->assertForbidden(); // settings need appointments.manage
        $this->as($this->lab['manager'])->getJson('/settings/appointments')->assertOk()->assertJsonStructure(['settings', 'resources', 'schedules', 'blackouts']);
        $this->assertNotNull(Appointment::query()->getModel());
    }
}
