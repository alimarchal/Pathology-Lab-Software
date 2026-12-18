<?php

namespace Tests\Feature\Appointments;

use App\Services\Appointments\PublicBookingChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

/** Security review 2: no existence oracle, no attaching to existing patients, per-phone limit, challenge hook, public reschedule window. */
class PublicBookingSecurityTest extends TestCase
{
    use BuildsAppointments, RefreshDatabase;

    private array $lab;

    private string $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootApt();
        $this->as($this->lab['manager'])->putJson('/settings/appointments', ['public_booking_enabled' => true])->assertOk();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $v = (int) DB::table('appointment_settings')->where('branch_id', $this->lab['branch']->id)->value('public_link_version');
        $this->store = URL::signedRoute('public.booking.store', ['branch' => $this->lab['branch']->id, 'v' => $v]);
    }

    private function form(array $over = []): array
    {
        return $over + ['name' => 'Sara Ahmed Malik', 'phone' => '0300-5550000', 'sex' => 'female', 'age_years' => 30, 'type' => 'lab_visit', 'date' => $this->day(2), 'slot_start' => '15:00'];
    }

    public function test_a_public_booking_never_attaches_to_an_existing_patient_nor_reveals_one(): void
    {
        $p = $this->patient($this->lab, ['name' => 'Sara Ahmed Malik', 'phone' => '0300-5550000']);
        $apt = $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id, 'slot_start' => '15:00', 'date' => $this->day(2)])->assertCreated()->json('data');

        // same name + phone + slot: no "already booked" answer, no appointment number of the real booking
        $same = $this->postJson($this->store, $this->form());
        $other = $this->postJson($this->store, $this->form(['name' => 'Someone Else', 'slot_start' => '15:15', 'phone' => '0300-7770000']));
        $this->assertNotSame($p->id, DB::table('appointments')->where('source', 'web_link')->value('patient_id'));
        $this->assertStringNotContainsString($apt['appointment_no'], $same->getContent());
        $same->assertCreated();
        $other->assertCreated();

        $web = DB::table('appointments')->where('source', 'web_link')->get();
        $this->assertCount(2, $web);
        $this->assertNotContains($p->id, $web->pluck('patient_id')->all());
        $this->assertStringContainsString('not matched', (string) $web->first()->notes);
        $this->assertSame(1, DB::table('appointments')->where('patient_id', $p->id)->count(), 'the real patient record gained nothing');
    }

    public function test_one_phone_number_can_only_request_a_few_bookings_an_hour(): void
    {
        config(['appointments.public.bookings_per_phone_per_hour' => 2, 'appointments.public.bookings_per_hour' => 100]);
        $this->postJson($this->store, $this->form(['slot_start' => '10:00']))->assertCreated();
        $this->postJson($this->store, $this->form(['slot_start' => '10:15', 'name' => 'B Person']))->assertCreated();
        $this->postJson($this->store, $this->form(['slot_start' => '10:30', 'name' => 'C Person', 'phone' => '0300 555 0000']))->assertStatus(429);
        $this->postJson($this->store, $this->form(['slot_start' => '10:30', 'name' => 'C Person', 'phone' => '0300-5551111']))->assertCreated();
    }

    public function test_the_challenge_hook_is_off_by_default_and_blocks_when_configured(): void
    {
        $this->postJson($this->store, $this->form(['slot_start' => '10:00']))->assertCreated();

        config(['appointments.public.challenge' => DenyChallenge::class]);
        $this->postJson($this->store, $this->form(['slot_start' => '10:15', 'phone' => '0300-5552222']))->assertStatus(422)->assertJsonPath('reason', 'challenge_failed');
        $this->assertSame(1, DB::table('appointments')->where('source', 'web_link')->count());
    }

    public function test_a_public_reschedule_obeys_the_booking_window_and_minimum_notice(): void
    {
        $p = $this->patient($this->lab, ['name' => 'Sara Ahmed Malik', 'phone' => '0300-5550000']);
        $id = $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id, 'slot_start' => '15:00', 'date' => $this->day(2)])->assertCreated()->json('data.id');
        $url = URL::temporarySignedRoute('public.appointments.reschedule', now()->addDays(120), ['appointment' => $id]);

        $this->postJson($url, ['date' => $this->day(60), 'slot_start' => '15:00'])->assertStatus(422)->assertJsonPath('reason', 'out_of_window');
        $this->postJson($url, ['date' => now()->toDateString(), 'slot_start' => now()->addMinutes(5)->format('H:i')])->assertStatus(422);
        $this->postJson($url, ['date' => $this->day(2), 'slot_start' => '16:00'])->assertOk();
    }
}

class DenyChallenge implements PublicBookingChallenge
{
    public function passes(Request $request): bool
    {
        return false;
    }
}
