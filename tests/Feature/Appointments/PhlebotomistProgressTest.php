<?php

namespace Tests\Feature\Appointments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsAppointments;
use Tests\TestCase;

/** Security review 2: a phlebotomist may dispatch / collect only their own home-collection visits. */
class PhlebotomistProgressTest extends TestCase
{
    use BuildsAppointments, RefreshDatabase;

    public function test_a_phlebotomist_progresses_only_their_own_home_visits(): void
    {
        $lab = $this->bootApt();
        $mine = $this->resource($lab, ['kind' => 'route', 'modality' => null, 'name' => 'My route', 'code' => 'R1', 'capacity_per_slot' => 5, 'user_id' => $lab['phleb']->id]);
        $other = $this->resource($lab, ['kind' => 'route', 'modality' => null, 'name' => 'Other route', 'code' => 'R2', 'capacity_per_slot' => 5]);
        $home = fn (string $route, string $slot) => $this->book($lab, $lab['reception'], ['type' => 'home_collection', 'resource_id' => $route, 'address' => '12 Garden Road', 'slot_start' => $slot])->assertCreated()->json('data.id');

        $own = $home($mine->id, '07:00');
        $foreign = $home($other->id, '08:00');
        $visit = $this->book($lab, $lab['reception'], ['slot_start' => '09:00'])->assertCreated()->json('data.id');
        foreach ([$own, $foreign, $visit] as $id) {
            $this->as($lab['reception'])->postJson("/appointments/{$id}/confirm")->assertOk();
        }

        $this->as($lab['phleb'])->postJson("/appointments/{$foreign}/dispatch")->assertForbidden();
        $this->as($lab['phleb'])->postJson("/appointments/{$visit}/dispatch")->assertForbidden();
        $this->as($lab['phleb'])->postJson("/appointments/{$foreign}/collect")->assertForbidden();
        $this->as($lab['phleb'])->postJson("/appointments/{$own}/dispatch")->assertOk()->assertJsonPath('data.status', 'dispatched');
        // never the front-desk transitions, even on their own visit
        $this->as($lab['phleb'])->postJson("/appointments/{$own}/complete")->assertForbidden();
    }
}
