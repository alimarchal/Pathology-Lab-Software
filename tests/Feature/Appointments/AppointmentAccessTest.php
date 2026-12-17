<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment\Appointment;
use App\Services\Access\EffectivePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsAppointments;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Role defaults, menu entries, the Settings hub item and list/calendar query budgets. */
class AppointmentAccessTest extends TestCase
{
    use BuildsAppointments, CountsQueries, RefreshDatabase;

    /** @return array<string, mixed> */
    private function page($user, string $url): array
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->get($url)->assertOk()->viewData('page')['props'];
    }

    public function test_default_roles_get_the_right_appointment_permissions_and_menu(): void
    {
        $lab = $this->bootApt();
        $nav = fn ($user) => collect($this->page($user, '/dashboard')['nav']['items'])->pluck('key');

        $names = fn ($user) => app(EffectivePermissions::class)->names($user);
        foreach (['reception' => ['view', 'create'], 'phleb' => ['view'], 'manager' => ['view', 'create', 'manage', 'override']] as $who => $has) {
            foreach (['view', 'create', 'manage', 'override'] as $p) {
                $this->assertSame(in_array($p, $has, true), in_array("appointments.{$p}", $names($lab[$who]), true), "{$who} appointments.{$p}");
            }
        }
        $this->assertNotContains('appointments.view', $names($lab['tech']));
        $this->assertTrue($nav($lab['reception'])->contains('appointments'));
        $this->assertTrue($nav($lab['phleb'])->contains('appointments'));
        $this->assertFalse($nav($lab['tech'])->contains('appointments'));
    }

    public function test_settings_hub_lists_appointments_only_for_managers(): void
    {
        $lab = $this->bootApt();
        $groups = collect($this->page($lab['manager'], '/settings')['groups'])->flatMap(fn ($g) => collect($g['items'])->pluck('key'));

        $this->assertTrue($groups->contains('appointments'));
        $this->as($lab['reception'])->getJson('/settings/appointments')->assertForbidden();
        $this->as($lab['tech'])->getJson('/appointments')->assertForbidden();
    }

    public function test_list_and_calendar_run_a_constant_number_of_queries(): void
    {
        $lab = $this->bootApt();
        $rec = $lab['reception'];
        $this->as($rec)->getJson('/appointments')->assertOk();

        $count = function () use ($rec): array {
            $one = $this->countQueries(fn () => $this->as($rec)->getJson('/appointments?per_page=50')->assertOk());
            $cal = $this->countQueries(fn () => $this->as($rec)->getJson('/appointments/calendar?date='.$this->day())->assertOk());

            return [$one, $cal];
        };
        for ($i = 0; $i < 3; $i++) {
            $this->book($lab, $rec, ['patient_id' => $this->patient($lab)->id, 'slot_start' => sprintf('%02d:00', 9 + $i)])->assertCreated();
        }
        [$list3, $cal3] = $count();
        for ($i = 0; $i < 6; $i++) {
            $this->book($lab, $rec, ['patient_id' => $this->patient($lab)->id, 'slot_start' => sprintf('%02d:30', 9 + $i)])->assertCreated();
        }
        [$list9, $cal9] = $count();

        $this->assertSame(9, Appointment::query()->withoutGlobalScopes()->count());
        $this->assertSame($list3, $list9, 'index query count must not grow with rows');
        $this->assertSame($cal3, $cal9, 'calendar query count must not grow with rows');
        $this->assertLessThanOrEqual(25, $list9);
        $this->assertLessThanOrEqual(30, $cal9);
    }
}
