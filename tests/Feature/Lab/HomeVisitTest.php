<?php

namespace Tests\Feature\Lab;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class HomeVisitTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private string $visit;

    private string $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->lab['phleb'] = $this->staff($this->lab, 'Phlebotomist');
        $this->lab['tech'] = $this->staff($this->lab, 'Technician');
        $this->openShift($this->lab);
        $res = $this->as($this->lab['reception'])->postJson('/lab/orders', [
            'patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
            'home_collection' => ['address' => '12 Garden Road', 'scheduled_date' => now()->toDateString(), 'slot_start' => '09:00', 'slot_end' => '10:00', 'contact_phone' => '0300-1234567'],
        ])->assertCreated();
        $this->order = $res->json('data.order.id');
        $this->visit = (string) DB::table('home_collection_visits')->where('order_id', $this->order)->value('id');
    }

    public function test_phlebotomist_sees_open_visits_with_pending_tube_count(): void
    {
        $rows = $this->as($this->lab['phleb'])->getJson('/lab/home-visits?filter[open]=1')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($this->visit, $rows[0]['id']);
        $this->assertSame('12 Garden Road', $rows[0]['address']);
        $this->assertSame(2, (int) $rows[0]['tubes_pending']);
    }

    public function test_complete_collects_every_pending_tube_of_the_order(): void
    {
        $this->as($this->lab['phleb'])->postJson("/lab/home-visits/{$this->visit}/start")->assertOk()->assertJsonPath('data.status', 'en_route');
        $this->as($this->lab['phleb'])->postJson("/lab/home-visits/{$this->visit}/complete")->assertOk()->assertJsonPath('data.collected', 2);

        $this->assertSame(0, DB::table('samples')->where('order_id', $this->order)->where('status', 'pending')->count());
        $this->assertSame('collected', DB::table('home_collection_visits')->where('id', $this->visit)->value('status'));
        $this->as($this->lab['phleb'])->postJson("/lab/home-visits/{$this->visit}/complete")->assertStatus(409)->assertJsonPath('reason', 'visit_closed');
    }

    public function test_failed_visit_needs_a_reason_and_is_final(): void
    {
        $this->as($this->lab['phleb'])->postJson("/lab/home-visits/{$this->visit}/fail", [])->assertStatus(422);
        $this->as($this->lab['phleb'])->postJson("/lab/home-visits/{$this->visit}/fail", ['reason' => 'Patient not at home'])->assertOk()->assertJsonPath('data.status', 'failed');
        $this->as($this->lab['phleb'])->postJson("/lab/home-visits/{$this->visit}/start")->assertStatus(409);
    }

    public function test_receptionist_cannot_complete_a_visit(): void
    {
        $this->as($this->lab['reception'])->postJson("/lab/home-visits/{$this->visit}/complete")->assertForbidden();
    }

    public function test_worklist_rows_carry_abnormal_and_critical_counts_and_modality_filter_is_allowed(): void
    {
        $this->as($this->lab['tech'])->getJson('/lab/worklist?filter[modality]=ultrasound')->assertOk()->assertJsonPath('items.total', 0);
        $row = $this->as($this->lab['tech'])->getJson('/lab/worklist')->assertOk()->json('items.data.0');
        $this->assertArrayHasKey('abnormal_count', $row);
        $this->assertArrayHasKey('critical_count', $row);
    }
}
