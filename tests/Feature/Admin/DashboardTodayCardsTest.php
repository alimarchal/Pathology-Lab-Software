<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Dashboard cards of addendum 23: today's appointments and no-shows, home visits pending, tubes on the road, repeat tests. */
class DashboardTodayCardsTest extends AdminTestCase
{
    private function appointment(string $status, string $type = 'lab_visit', ?string $date = null): void
    {
        $lab = $this->lab;
        $tz = (string) DB::table('companies')->where('id', $lab['company']->id)->value('timezone');
        $day = $date ?? Carbon::now($tz)->toDateString();
        static $n = 0;
        $n++;
        $this->ins('appointments', [
            'company_id' => $lab['company']->id, 'branch_id' => $lab['branch']->id, 'appointment_no' => 'AP-T-'.$n, 'patient_id' => $this->patient($lab)->id, 'type' => $type, 'status' => $status,
            'appointment_date' => $day, 'slot_start' => '10:00', 'slot_end' => '10:15', 'starts_at' => Carbon::parse("{$day} 10:00", $tz), 'address' => $type === 'home_collection' ? 'House 5, Street 2' : null,
            'cancelled_at' => $status === 'cancelled' ? now() : null,
        ]);
    }

    public function test_front_desk_cards_count_today_only_and_follow_the_permission(): void
    {
        $this->appointment('confirmed');
        $this->appointment('no_show');
        $this->appointment('requested', 'home_collection');
        $this->appointment('cancelled');
        $this->appointment('confirmed', 'lab_visit', Carbon::now()->addDays(3)->toDateString());

        $live = $this->as($this->owner())->getJson('/admin/api/dashboard')->assertOk()->json('sections.live');
        $this->assertSame(3, $live['appointments_today'], 'cancelled and other days do not count');
        $this->assertSame(1, $live['no_shows_today']);
        $this->assertSame(1, $live['home_pending']);

        // a technician has no appointments permission: the numbers are not even computed for them
        $tech = $this->staff($this->lab, 'Technician');
        $this->assertArrayNotHasKey('appointments_today', $this->as($tech)->getJson('/admin/api/dashboard')->assertOk()->json('sections.live') ?? []);
    }

    public function test_repeat_tests_today_counts_a_test_repeated_inside_its_window_only(): void
    {
        $lab = $this->lab;
        $patient = $this->patient($lab);
        DB::table('tests')->where('id', $lab['hb']->id)->update(['repeat_warning_days' => 30]);

        $old = $this->makeOrderItem($lab, $patient, $lab['hb']);
        DB::table('orders')->where('id', $old->order_id)->update(['ordered_at' => now()->subDays(10)]);
        $this->makeOrderItem($lab, $patient, $lab['hb']);   // today, inside the 30 day window: counts

        $this->assertSame(1, $this->as($this->owner())->getJson('/admin/api/dashboard')->assertOk()->json('sections.live.repeat_tests_today'));

        DB::table('tests')->where('id', $lab['hb']->id)->update(['repeat_warning_days' => 5]);   // the old one is now outside the window
        $this->assertSame(0, $this->as($this->owner())->getJson('/admin/api/dashboard')->assertOk()->json('sections.live.repeat_tests_today'));
    }
}
