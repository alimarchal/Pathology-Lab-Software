<?php

namespace Tests\Feature\Appointments;

use App\Notifications\AppointmentNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    use BuildsAppointments, RefreshDatabase;

    private array $lab;

    private string $apt;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->lab = $this->bootApt();
        $this->inLab($this->lab, fn () => $this->lab['glu']->update(['fasting_required' => true, 'preparation' => 'No tea or coffee in the morning.']));
        $patient = $this->patient($this->lab, ['name' => 'Ali Raza Khan', 'phone' => '0300-1234567', 'email' => 'ali@example.test']);
        $this->apt = $this->book($this->lab, $this->lab['reception'], ['patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $this->lab['glu']->id]]])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/appointments/{$this->apt}/confirm")->assertOk();
        // the visit is 23 h away and was booked long ago: both reminders are "due" in time
        DB::table('appointments')->where('id', $this->apt)->update(['starts_at' => now()->addHours(23), 'created_at' => now()->subDays(3)]);
        DB::table('appointment_messages')->delete();
        Notification::fake();
    }

    private function cloud(): void
    {
        config(['whatsapp.access_token' => 'tok', 'whatsapp.phone_number_id' => '123456', 'whatsapp.base_url' => 'https://graph.example.test']);
    }

    public function test_reminder_goes_out_once_per_channel_with_prep_text_and_no_test_names(): void
    {
        $this->cloud();
        Http::fake(['graph.example.test/*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200)]);

        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->artisan('appointments:send-reminders')->assertSuccessful(); // idempotent

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['template']['name'] === 'appointment_reminder' && str_contains($r->url(), '/123456/messages') && $r['to'] === '923001234567');
        Notification::assertSentOnDemandTimes(AppointmentNotification::class, 1);
        Notification::assertSentOnDemand(AppointmentNotification::class, function ($n) {
            return str_contains($n->body, 'fast for 8 to 12 hours') && str_contains($n->body, 'No tea or coffee') && ! str_contains($n->body, 'Glucose') && str_contains($n->body, 'Ali');
        });
        $this->assertEquals(['sent', 'sent', 'sent'], DB::table('appointment_messages')->where('appointment_id', $this->apt)->where('kind', 'reminder_24h')->orderBy('channel')->pluck('status')->all());
        $this->assertSame('reminded', DB::table('appointments')->where('id', $this->apt)->value('status'));
        // PHI hygiene of the delivery log: masked recipient, no message body
        $logs = DB::table('notification_logs')->where('notifiable_id', $this->apt)->get();
        $this->assertGreaterThanOrEqual(3, $logs->count());
        foreach ($logs as $l) {
            $this->assertNull($l->body);
            $this->assertStringNotContainsString('1234567', $l->recipient);
            $this->assertStringNotContainsString('ali@example', $l->recipient);
        }
    }

    public function test_two_hour_reminder_follows_and_late_booked_visits_skip_the_day_before_reminder(): void
    {
        $this->cloud();
        Http::fake(['graph.example.test/*' => Http::response(['messages' => [['id' => 'w']]], 200)]);
        DB::table('appointments')->where('id', $this->apt)->update(['starts_at' => now()->addMinutes(100)]);

        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $kinds = DB::table('appointment_messages')->where('appointment_id', $this->apt)->distinct()->pluck('kind')->all();
        $this->assertSame(['reminder_2h'], $kinds); // 24 h one is pointless now

        DB::table('appointment_messages')->delete();
        DB::table('appointments')->where('id', $this->apt)->update(['starts_at' => now()->addHours(10), 'created_at' => now()->subHour()]);
        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->assertSame(0, DB::table('appointment_messages')->where('appointment_id', $this->apt)->count(), 'booked 1 h ago for a visit in 10 h: the confirmation was the reminder');
    }

    public function test_whatsapp_without_api_keys_becomes_a_click_to_send_link_and_sms_still_goes(): void
    {
        config(['reports.whatsapp.token' => null, 'whatsapp.access_token' => null]);
        Http::fake();
        $this->artisan('appointments:send-reminders')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('link', DB::table('appointment_messages')->where('appointment_id', $this->apt)->where('channel', 'whatsapp')->value('status'));
        $this->assertSame('sent', DB::table('appointment_messages')->where('appointment_id', $this->apt)->where('channel', 'sms')->value('status'));

        $m = $this->as($this->lab['reception'])->getJson("/appointments/{$this->apt}/message")->assertOk()->json('data');
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $m['whatsapp_url']);
        $this->assertStringContainsString('fast', $m['text']);
        $this->assertStringContainsString('/a/'.$this->apt, $m['text']); // signed manage link inside
    }

    public function test_a_rejected_whatsapp_message_is_left_to_the_whatsapp_layer_and_never_re_sent_by_the_reminder_job(): void
    {
        $this->cloud();
        Http::fake(['graph.example.test/*' => Http::response(['error' => ['code' => 131026, 'message' => 'Recipient not on WhatsApp']], 400)]);

        foreach (range(1, 4) as $_) {
            $this->artisan('appointments:send-reminders')->assertSuccessful();
        }
        Http::assertSentCount(1); // one attempt: the idempotency key "appt:{id}:reminder_24h" stops duplicates
        $this->assertSame(1, DB::table('whatsapp_messages')->where('related_id', $this->apt)->where('purpose', 'appointment_reminder')->count());
        $this->assertSame('failed', DB::table('whatsapp_messages')->where('related_id', $this->apt)->value('status'));
    }

    public function test_patients_who_opted_out_of_whatsapp_are_skipped_but_still_get_sms(): void
    {
        $this->cloud();
        Http::fake(['graph.example.test/*' => Http::response(['messages' => [['id' => 'w']]], 200)]);
        DB::table('patients')->where('id', DB::table('appointments')->where('id', $this->apt)->value('patient_id'))->update(['do_not_whatsapp' => true]);

        $this->artisan('appointments:send-reminders')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('skipped', DB::table('appointment_messages')->where('appointment_id', $this->apt)->where('channel', 'whatsapp')->value('status'));
        $this->assertSame('sent', DB::table('appointment_messages')->where('appointment_id', $this->apt)->where('channel', 'sms')->value('status'));
    }

    public function test_cancelled_and_closed_bookings_are_never_reminded_and_no_phone_is_skipped(): void
    {
        $this->as($this->lab['reception'])->postJson("/appointments/{$this->apt}/cancel", ['reason' => 'Patient is travelling'])->assertOk();
        DB::table('appointment_messages')->delete();
        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->assertSame(0, DB::table('appointment_messages')->count());

        $p = $this->patient($this->lab, ['phone' => null, 'email' => null]);
        $id = $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id, 'slot_start' => '10:30'])->assertCreated()->json('data.id');
        DB::table('appointments')->where('id', $id)->update(['starts_at' => now()->addHours(5), 'created_at' => now()->subDays(2), 'contact_phone' => null]);
        DB::table('appointment_messages')->delete();
        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->assertSame(['skipped'], DB::table('appointment_messages')->where('appointment_id', $id)->distinct()->pluck('status')->all());
    }

    public function test_confirmation_goes_out_at_booking_and_cancel_reschedule_notices_follow(): void
    {
        DB::table('appointment_messages')->delete();
        $p = $this->patient($this->lab, ['phone' => '0301-7654321']);
        $id = $this->book($this->lab, $this->lab['reception'], ['patient_id' => $p->id, 'slot_start' => '14:00'])->assertCreated()->json('data.id');
        $this->assertSame(3, DB::table('appointment_messages')->where('appointment_id', $id)->where('kind', 'confirmation')->count());

        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/reschedule", ['date' => $this->day(), 'slot_start' => '14:15'])->assertOk();
        $this->assertSame(3, DB::table('appointment_messages')->where('appointment_id', $id)->where('kind', 'rescheduled')->count());
        $this->as($this->lab['reception'])->postJson("/appointments/{$id}/cancel", ['reason' => 'Not needed now'])->assertOk();
        $this->assertSame(3, DB::table('appointment_messages')->where('appointment_id', $id)->where('kind', 'cancelled')->count());

        $this->as($this->lab['manager'])->putJson('/settings/appointments', ['send_confirmation' => false])->assertOk();
        $id2 = $this->book($this->lab, $this->lab['reception'], ['slot_start' => '14:30'])->assertCreated()->json('data.id');
        $this->assertSame(0, DB::table('appointment_messages')->where('appointment_id', $id2)->count());
    }

    public function test_manual_remind_button_sends_now_and_is_audited(): void
    {
        DB::table('appointment_messages')->delete();
        $this->as($this->lab['reception'])->postJson("/appointments/{$this->apt}/remind")->assertOk();
        $this->assertSame(3, DB::table('appointment_messages')->where('appointment_id', $this->apt)->where('kind', 'manual')->count());
        $this->assertSame(1, DB::table('appointment_status_history')->where('appointment_id', $this->apt)->where('event', 'reminder_sent')->count());
        $this->as($this->lab['tech'])->postJson("/appointments/{$this->apt}/remind")->assertForbidden();
    }

    public function test_no_show_command_marks_unattended_past_bookings_only(): void
    {
        $late = $this->book($this->lab, $this->lab['reception'], ['slot_start' => '09:00'])->assertCreated()->json('data.id');
        $arrived = $this->book($this->lab, $this->lab['reception'], ['slot_start' => '09:15'])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/appointments/{$arrived}/arrive")->assertOk();
        DB::table('appointments')->whereIn('id', [$late, $arrived, $this->apt])->update(['appointment_date' => now()->subDay()->toDateString(), 'slot_start' => '09:00', 'slot_end' => '09:15', 'starts_at' => now()->subDay()]);
        DB::table('appointments')->where('id', $arrived)->update(['slot_start' => '09:15', 'slot_end' => '09:30']);
        DB::table('appointments')->where('id', $this->apt)->update(['slot_start' => '09:30', 'slot_end' => '09:45']);

        $this->artisan('appointments:mark-no-shows')->assertSuccessful();

        $this->assertSame('no_show', DB::table('appointments')->where('id', $late)->value('status'));
        $this->assertSame('arrived', DB::table('appointments')->where('id', $arrived)->value('status'));
        $this->assertSame('no_show', DB::table('appointments')->where('id', $this->apt)->value('status'));
        $this->assertSame('Automatic: nobody arrived', DB::table('appointment_status_history')->where('appointment_id', $late)->where('to_status', 'no_show')->value('reason'));
        $this->assertNull(DB::table('appointment_status_history')->where('appointment_id', $late)->where('to_status', 'no_show')->value('actor_id'));
    }
}
