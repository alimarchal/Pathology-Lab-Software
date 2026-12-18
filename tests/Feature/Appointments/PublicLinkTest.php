<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment\Appointment;
use App\Services\Appointments\AppointmentLinks;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

class PublicLinkTest extends TestCase
{
    use BuildsAppointments, RefreshDatabase;

    private array $lab;

    private string $apt;

    private string $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootApt();
        $p = $this->patient($this->lab, ['name' => 'Sara Ahmed Malik', 'phone' => '0300-5550000']);
        $this->apt = $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id, 'slot_start' => '15:00'])->assertCreated()->json('data.id');
        $this->link = $this->linkFor($this->apt);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    private function linkFor(string $id): string
    {
        $t = app(CurrentTenant::class);
        $a = $t->withoutTenancy(fn () => Appointment::query()->findOrFail($id));

        return $t->runAs($a->company_id, $a->branch_id, fn () => app(AppointmentLinks::class)->manage($a->load('patient')));
    }

    /** @return array<string, mixed> Inertia page props of a rendered guest page */
    private function props(string $url): array
    {
        return $this->get($url)->assertOk()->original->getData()['page']['props'];
    }

    public function test_signed_link_shows_name_and_time_but_no_other_patient_data(): void
    {
        $page = $this->props($this->link)['appointment'];

        $this->assertSame('Sara', $page['name']);
        $this->assertSame('15:00', $page['time']);
        $this->assertTrue($page['can_change']);
        $json = json_encode($page);
        foreach (['5550000', 'Malik', 'MRN-', '12 ', 'estimated', 'Hemoglobin'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_tampering_expiry_and_unsigned_access_are_refused(): void
    {
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=deadbeef', $this->link))->assertForbidden();
        $this->get(explode('?', $this->link)[0])->assertForbidden();
        $this->get(str_replace('expires=', 'expires=9', $this->link))->assertForbidden();
        $this->get(str_replace($this->apt, $this->uuid(), $this->link))->assertForbidden();
        $this->postJson(explode('?', $this->link)[0].'/cancel')->assertForbidden();
        $this->postJson(str_replace($this->apt, $this->uuid(), $this->props($this->link)['appointment']['urls']['cancel']))->assertForbidden();

        $this->travel(15)->days();
        $this->get($this->link)->assertForbidden();
        $this->assertSame('requested', DB::table('appointments')->where('id', $this->apt)->value('status'));
    }

    public function test_patient_reschedules_and_cancels_through_the_signed_urls(): void
    {
        $urls = $this->props($this->link)['appointment']['urls'];

        $slots = $this->getJson($urls['slots'].'&date='.$this->day())->assertOk()->json('data.slots');
        $this->assertNotEmpty($slots);
        $this->postJson($urls['reschedule'], ['date' => $this->day(), 'slot_start' => '16:00'])->assertOk()->assertJsonPath('data.time', '16:00');
        $row = DB::table('appointments')->where('id', $this->apt)->first();
        $this->assertSame('rescheduled', $row->status);
        $this->assertSame('public_link', json_decode(DB::table('appointment_status_history')->where('appointment_id', $this->apt)->where('event', 'rescheduled')->value('meta'), true)['via']);

        $this->postJson($urls['cancel'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($urls['cancel'])->assertStatus(409)->assertJsonPath('reason', 'not_editable');
        $this->assertNull(DB::table('appointment_status_history')->where('appointment_id', $this->apt)->where('to_status', 'cancelled')->value('actor_id'));
    }

    public function test_too_close_to_the_visit_the_patient_is_told_to_call(): void
    {
        $urls = $this->props($this->link)['appointment']['urls'];
        DB::table('appointments')->where('id', $this->apt)->update(['starts_at' => now()->addMinutes(30)]);

        $this->postJson($urls['cancel'])->assertStatus(409)->assertJsonPath('reason', 'too_late');
        $this->assertTrue($this->props($this->linkFor($this->apt))['appointment']['too_late']);
    }

    public function test_public_links_are_rate_limited(): void
    {
        config(['appointments.public.per_minute' => 3]);
        foreach (range(1, 3) as $_) {
            $this->get($this->link)->assertOk();
        }
        $this->get($this->link)->assertStatus(429);
    }

    // ---- public booking page --------------------------------------------------------------------------------------------------

    private function enable(array $extra = []): string
    {
        $r = $this->as($this->lab['manager'])->putJson('/settings/appointments', ['public_booking_enabled' => true] + $extra)->assertOk();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $r->json('data.public_url');
    }

    private function bookingUrls(?int $v = null): array
    {
        $branch = $this->lab['branch']->id;
        $v ??= (int) DB::table('appointment_settings')->where('branch_id', $branch)->value('public_link_version');

        return [
            'page' => URL::signedRoute('public.booking.show', ['branch' => $branch, 'v' => $v]),
            'slots' => URL::signedRoute('public.booking.slots', ['branch' => $branch, 'v' => $v]),
            'store' => URL::signedRoute('public.booking.store', ['branch' => $branch, 'v' => $v]),
        ];
    }

    private function form(array $over = []): array
    {
        return $over + ['name' => 'Walk In Web', 'phone' => '0333-9998887', 'sex' => 'male', 'age_years' => 40, 'type' => 'lab_visit', 'date' => $this->day(2), 'slot_start' => '10:00'];
    }

    public function test_public_booking_is_off_by_default_even_with_a_valid_signature(): void
    {
        $u = $this->bookingUrls(1);
        $this->get($u['page'])->assertNotFound();
        $this->postJson($u['store'], $this->form())->assertNotFound();
        $this->assertSame(0, DB::table('appointments')->where('source', 'web_link')->count());
    }

    public function test_enabled_page_books_a_visit_with_a_new_patient_and_confirms(): void
    {
        $url = $this->enable();
        $this->assertStringContainsString('signature=', $url);
        $u = $this->bookingUrls();

        $page = $this->props($u['page'])['page'];
        $this->assertSame(['lab_visit', 'home_collection'], $page['types']);
        $slots = $this->getJson($u['slots'].'&type=lab_visit&date='.$this->day(2))->assertOk()->json('data.slots');
        $this->assertNotEmpty($slots);

        $r = $this->postJson($u['store'], $this->form(['slot_start' => $slots[0]['start']]))->assertCreated();
        $this->assertStringContainsString('/a/', $r->json('data.manage_url'));
        $row = DB::table('appointments')->where('appointment_no', $r->json('data.appointment_no'))->first();
        $this->assertSame('web_link', $row->source);
        $this->assertSame('requested', $row->status);
        $this->assertSame(1, DB::table('patients')->where('name', 'Walk In Web')->count());
        $this->assertSame(3, DB::table('appointment_messages')->where('appointment_id', $row->id)->where('kind', 'confirmation')->count());
        // security review 2: a public request is never attached to an existing patient record; the front desk matches it
        $this->assertStringContainsString('not matched', (string) $row->notes);
        $this->postJson($u['store'], $this->form(['slot_start' => $slots[1]['start']]))->assertCreated();
        $this->assertSame(2, DB::table('patients')->where('name', 'Walk In Web')->count());
    }

    public function test_honeypot_validation_notice_and_closed_types_are_handled(): void
    {
        $this->enable(['public_types' => ['lab_visit']]);
        $u = $this->bookingUrls();

        $bot = $this->postJson($u['store'], $this->form(['website' => 'http://spam.example']))->assertCreated();
        $this->assertSame(0, DB::table('appointments')->where('source', 'web_link')->count(), 'honeypot: looks like success, creates nothing');
        $this->assertNotEmpty($bot->json('data.appointment_no'));

        $this->postJson($u['store'], $this->form(['type' => 'home_collection', 'address' => '1 Road']))->assertStatus(422)->assertJsonPath('reason', 'type_not_available');
        $this->postJson($u['store'], $this->form(['date' => now()->toDateString(), 'slot_start' => '23:00']))->assertStatus(422);
        $this->postJson($u['store'], $this->form(['date' => $this->day(20)]))->assertStatus(422)->assertJsonPath('reason', 'out_of_window');
        $this->postJson($u['store'], $this->form(['phone' => '1']))->assertStatus(422);
    }

    public function test_public_booking_is_rate_limited_and_old_links_die_when_the_link_is_rotated(): void
    {
        $this->enable();
        config(['appointments.public.bookings_per_hour' => 2]);
        $u = $this->bookingUrls();
        $this->postJson($u['store'], $this->form(['slot_start' => '10:00', 'phone' => '0333-1110001']))->assertCreated();
        $this->postJson($u['store'], $this->form(['slot_start' => '10:15', 'phone' => '0333-1110002', 'name' => 'Second Person']))->assertCreated();
        $this->postJson($u['store'], $this->form(['slot_start' => '10:30', 'phone' => '0333-1110003', 'name' => 'Third Person']))->assertStatus(429);

        $this->as($this->lab['manager'])->putJson('/settings/appointments', ['rotate_link' => true])->assertOk()->assertJsonPath('data.public_link_version', 2);
        $this->flushSession();
        $this->get($u['page'])->assertNotFound();
        $this->get($this->bookingUrls()['page'])->assertOk();
    }

    public function test_home_collection_picks_a_route_with_room_and_refuses_when_all_are_full(): void
    {
        $route = $this->resource($this->lab, ['kind' => 'route', 'modality' => null, 'name' => 'Only route', 'capacity_per_slot' => 1, 'zone_charge' => 80]);
        $this->enable();
        $u = $this->bookingUrls();
        $f = $this->form(['type' => 'home_collection', 'address' => '7 Canal View', 'slot_start' => '08:00']);

        $r = $this->postJson($u['store'], $f)->assertCreated();
        $this->assertSame($route->id, DB::table('appointments')->where('appointment_no', $r->json('data.appointment_no'))->value('resource_id'));
        $this->postJson($u['store'], $f + [])->assertStatus(409);
        $slots = $this->getJson($u['slots'].'&type=home_collection&date='.$this->day(2))->assertOk()->json('data.slots');
        $this->assertNotContains('08:00', array_column($slots, 'start'));
    }
}
