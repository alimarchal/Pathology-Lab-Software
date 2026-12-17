<?php

namespace Tests\Support;

use App\Models\Appointment\AppointmentResource;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/** A lab with default appointment hours (Mon-Sat), staff of the roles that matter and a few helpers. */
trait BuildsAppointments
{
    use BuildsLabFixtures;

    /** @return array<string, mixed> */
    protected function bootApt(string $name = 'Appointments Lab'): array
    {
        $lab = $this->bootLab($name);
        $lab['phleb'] = $this->staff($lab, 'Phlebotomist');
        $lab['store'] = $this->staff($lab, 'Store Keeper');

        return $lab;
    }

    /** A Tuesday in the future (default hours are Mon-Sat, so any weekday but Sunday works). */
    protected function day(int $weeksAhead = 1): string
    {
        return Carbon::now()->next(Carbon::TUESDAY)->addWeeks($weeksAhead - 1)->toDateString();
    }

    protected function resource(array $lab, array $attrs = []): AppointmentResource
    {
        $this->app['auth']->forgetGuards();

        return $this->inLab($lab, fn () => AppointmentResource::query()->create($attrs + ['kind' => 'modality', 'code' => 'US'.random_int(100, 999), 'name' => 'Ultrasound room', 'modality' => 'ultrasound', 'capacity_per_slot' => 1]));
    }

    /** @return array<string, mixed> */
    protected function payload(array $lab, array $over = []): array
    {
        return $over + [
            'patient_id' => $this->patient($lab)->id, 'type' => 'lab_visit', 'date' => $this->day(), 'slot_start' => '10:00', 'source' => 'phone',
            'items' => [['type' => 'test', 'id' => $lab['hb']->id]],
        ];
    }

    protected function book(array $lab, User $by, array $over = []): TestResponse
    {
        return $this->as($by)->postJson('/appointments', $this->payload($lab, $over));
    }
}
