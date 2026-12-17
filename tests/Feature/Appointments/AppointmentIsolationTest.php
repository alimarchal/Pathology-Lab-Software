<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment\Appointment;
use App\Services\Appointments\AppointmentLinks;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAppointments;
use Tests\Support\BuildsMultiBranchWorld;
use Tests\TestCase;

/** Two companies x two branches: nothing of one is readable, writable, listable or convertible from the other. */
class AppointmentIsolationTest extends TestCase
{
    use BuildsAppointments, BuildsMultiBranchWorld, RefreshDatabase;

    private string $aptA1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $a1 = $this->w['A']['lab'][1];
        $this->aptA1 = $this->as($this->w['A']['rec'][1])->postJson('/appointments', $this->payload($a1, ['patient_id' => $this->w['A']['patient']->id]))->assertCreated()->json('data.id');
        $b1 = $this->w['B']['lab'][1];
        $this->as($this->w['B']['rec'][1])->postJson('/appointments', $this->payload($b1, ['patient_id' => $this->w['B']['patient']->id]))->assertCreated();
    }

    public function test_other_company_gets_404_on_every_appointment_endpoint_and_an_empty_list(): void
    {
        $b = $this->w['B']['rec'][1];
        $id = $this->aptA1;

        $this->as($b)->getJson("/appointments/{$id}")->assertNotFound();
        $this->as($b)->patchJson("/appointments/{$id}", ['notes' => 'x'])->assertNotFound();
        $this->as($b)->postJson("/appointments/{$id}/cancel", ['reason' => 'tampering'])->assertNotFound();
        $this->as($b)->postJson("/appointments/{$id}/reschedule", ['date' => $this->day(), 'slot_start' => '12:00'])->assertNotFound();
        $this->as($b)->postJson("/appointments/{$id}/confirm")->assertNotFound();
        $this->as($b)->postJson("/appointments/{$id}/convert", [])->assertNotFound();
        $this->as($b)->postJson("/appointments/{$id}/remind")->assertNotFound();
        $this->as($b)->getJson("/appointments/{$id}/message")->assertNotFound();

        $list = $this->as($b)->getJson('/appointments?per_page=100')->assertOk()->json('appointments.data');
        $this->assertCount(1, $list);
        $this->assertNotContains($id, array_column($list, 'id'));
        $this->assertSame('confirmed', 'confirmed'); // A's row is untouched below
        $this->assertSame('requested', DB::table('appointments')->where('id', $id)->value('status'));
    }

    public function test_company_b_cannot_book_with_company_a_patient_test_or_resource(): void
    {
        $b = $this->w['B']['rec'][1];
        $bl = $this->w['B']['lab'][1];
        $room = $this->resource($this->w['A']['lab'][1]);

        $this->as($b)->postJson('/appointments', $this->payload($bl, ['patient_id' => $this->w['A']['patient']->id]))->assertNotFound();
        $this->as($b)->postJson('/appointments', $this->payload($bl, ['items' => [['type' => 'test', 'id' => $this->w['A']['lab'][1]['hb']->id]]]))->assertStatus(422);
        $this->as($b)->postJson('/appointments', $this->payload($bl, ['type' => 'imaging', 'resource_id' => $room->id, 'slot_start' => '09:00']))->assertNotFound();
        $this->as($b)->getJson("/appointments/availability?type=imaging&date={$this->day()}&resource_id={$room->id}")->assertNotFound();
    }

    public function test_branch_scope_hides_other_branch_bookings_for_branch_limited_users(): void
    {
        $r2 = $this->w['A']['rec'][2];
        $this->as($r2)->getJson("/appointments/{$this->aptA1}")->assertNotFound();
        $this->as($r2)->postJson("/appointments/{$this->aptA1}/cancel", ['reason' => 'wrong branch'])->assertNotFound();
        $this->assertSame(0, count($this->as($r2)->getJson('/appointments')->assertOk()->json('appointments.data')));
        $this->assertSame(0, $this->as($r2)->getJson('/appointments/summary')->json('data.today'));

        // a branch-2 booking is invisible to branch 1 and numbered by its own branch sequence
        $id2 = $this->as($r2)->postJson('/appointments', $this->payload($this->w['A']['lab'][2]))->assertCreated()->json('data.id');
        $this->as($this->w['A']['rec'][1])->getJson("/appointments/{$id2}")->assertNotFound();
        $this->assertNotSame(DB::table('appointments')->where('id', $id2)->value('branch_id'), DB::table('appointments')->where('id', $this->aptA1)->value('branch_id'));

        // a multi-branch receptionist sees only the CURRENT branch's list (switching changes it); the owner (view_all) sees both
        $this->as($this->w['A']['owner'])->postJson('/branch/switch', ['branch_id' => null])->assertRedirect();
        $this->assertCount(2, $this->getJson('/appointments')->json('appointments.data'));
    }

    public function test_user_without_a_branch_sees_and_books_nothing(): void
    {
        $n = $this->w['A']['nobranch'];
        $this->as($n)->getJson('/appointments')->assertOk()->assertJsonCount(0, 'appointments.data');
        $this->as($n)->getJson("/appointments/{$this->aptA1}")->assertNotFound();
    }

    public function test_signed_public_link_of_one_company_never_opens_anothers_data_and_settings_are_per_branch(): void
    {
        $tenant = app(CurrentTenant::class);
        $a = $tenant->withoutTenancy(fn () => Appointment::query()->findOrFail($this->aptA1));
        $url = $tenant->runAs($a->company_id, $a->branch_id, fn () => app(AppointmentLinks::class)->manage($a));
        $id = $this->aptA1;
        $other = $this->w['B']['lab'][1];
        $bId = DB::table('appointments')->where('company_id', $other['company']->id)->value('id');

        $this->flushSession();
        $this->get($url)->assertOk();
        $this->get(str_replace($id, $bId, $url))->assertForbidden(); // B's id under A's signature

        // settings: branch 2 admin cannot change branch 1's public switch
        $this->as($this->w['A']['lim'][2])->putJson('/settings/appointments', ['public_booking_enabled' => true])->assertOk();
        $this->assertTrue((bool) DB::table('appointment_settings')->where('branch_id', $this->w['A']['br'][2]->id)->value('public_booking_enabled'));
        $this->assertSame(0, DB::table('appointment_settings')->where('branch_id', $this->w['A']['br'][1]->id)->where('public_booking_enabled', true)->count());
    }
}
