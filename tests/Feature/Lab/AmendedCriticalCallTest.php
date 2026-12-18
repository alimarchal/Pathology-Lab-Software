<?php

namespace Tests\Feature\Lab;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** A call logged for the ORIGINAL critical value never covers an amended value that is critical with a different value or direction. */
class AmendedCriticalCallTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
    }

    /** An approved critical Hb (5 g/dL, male) with its call logged. @return array{0: string, 1: string} order id, result id */
    private function approvedCritical(): array
    {
        $p = $this->patient($this->lab, ['sex' => 'male']);
        $order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $order)->value('id'));
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results", ['entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['hb'], 'value' => '5']]])->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$order}/results/verify")->assertOk();
        $id = (string) $this->asSystem(fn () => DB::table('results')->where('order_item_id', $item)->value('id'));
        $this->as($this->lab['path'])->postJson("/lab/results/{$id}/critical-call", ['called_to' => 'Dr Khan', 'role' => 'physician', 'read_back' => true])->assertCreated();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$order}/results/approve")->assertOk();

        return [$order, $id];
    }

    private function calls(string $resultId): int
    {
        return $this->asSystem(fn () => DB::table('critical_notifications')->where('result_id', $resultId)->count());
    }

    private function amend(string $id, string $value, ?array $call = null)
    {
        $body = ['value' => $value, 'reason' => 'transcription check against analyser slip'] + ($call ? ['critical_call' => $call] : []);

        return $this->as($this->staff($this->lab, 'Pathologist'))->postJson("/lab/results/{$id}/amend", $body);
    }

    private const CALL = ['called_to' => 'Dr Ali', 'role' => 'physician', 'read_back' => true];

    public function test_amended_to_a_different_critical_value_needs_a_new_call(): void
    {
        [, $id] = $this->approvedCritical();
        $this->assertSame(1, $this->calls($id));

        $this->amend($id, '4')->assertStatus(422)->assertJsonPath('reason', 'critical_call_required');
        $this->assertSame('5', rtrim(rtrim((string) $this->asSystem(fn () => DB::table('results')->where('id', $id)->value('value_text')), '0'), '.'), 'nothing changed');

        $this->amend($id, '4', ['read_back' => false] + self::CALL)->assertStatus(422)->assertJsonPath('reason', 'read_back_required');
        $this->amend($id, '4', self::CALL)->assertCreated();
        $this->assertSame(2, $this->calls($id));
        $this->assertStringContainsString('amended value: 4', (string) $this->asSystem(fn () => DB::table('critical_notifications')->where('result_id', $id)->whereNotNull('notes')->value('notes')));
    }

    public function test_amended_to_the_opposite_critical_direction_needs_a_new_call(): void
    {
        [, $id] = $this->approvedCritical();

        $this->amend($id, '22')->assertStatus(422)->assertJsonPath('reason', 'critical_call_required');
        $this->amend($id, '22', self::CALL)->assertCreated();
        $this->assertSame(2, $this->calls($id));
    }

    public function test_amended_to_a_normal_value_needs_no_call(): void
    {
        [, $id] = $this->approvedCritical();

        $this->amend($id, '14')->assertCreated();
        $this->assertSame(1, $this->calls($id));
    }

    public function test_amended_to_the_same_critical_value_keeps_the_existing_call(): void
    {
        [, $id] = $this->approvedCritical();

        $this->amend($id, '5.0')->assertCreated();
        $this->assertSame(1, $this->calls($id));
    }

    public function test_returning_to_a_critical_value_after_a_normal_amendment_needs_a_call_again(): void
    {
        [, $id] = $this->approvedCritical();
        $this->amend($id, '14')->assertCreated();

        $this->amend($id, '5')->assertStatus(422)->assertJsonPath('reason', 'critical_call_required');
    }
}
