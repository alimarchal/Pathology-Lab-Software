<?php

namespace Tests\Feature\Analyzer;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** Addendum 27 (4): a typed value and a machine value that disagree are both kept until a person chooses; the choice is audited. */
class ResultConflictTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    private function conflicts()
    {
        return $this->asSystem(fn () => DB::table('result_conflicts')->orderBy('created_at')->get());
    }

    private function wbc()
    {
        return $this->results()[$this->lab['params']['wbc']];
    }

    public function test_a_machine_value_arriving_over_a_typed_value_is_kept_beside_it_and_blocks_verification_until_chosen(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->typeValue('wbc', 'wbc', '9.9');
        $r = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data');
        $this->assertSame(1, $r['conflicts']);
        $this->assertSame('9.9', rtrim(rtrim($this->wbc()->value_text, '0'), '.'), 'the typed value stands until a person chooses');
        $c = $this->conflicts()->first();
        $this->assertSame('pending', $c->status);
        $this->assertSame('7.5', rtrim(rtrim($c->machine_value, '0'), '.'));

        $this->as($this->lab['path'])->postJson("/lab/orders/{$this->order}/results/verify")->assertStatus(422)->assertJsonPath('reason', 'conflict_pending');

        $sheet = $this->as($this->lab['tech'])->getJson("/lab/orders/{$this->order}/results")->assertOk()->json();
        $this->assertStringContainsString($c->id, json_encode($sheet));

        $this->as($this->lab['tech'])->postJson("/lab/results/conflicts/{$c->id}/resolve", ['choice' => 'machine', 'note' => 'analyzer re-run is right'])->assertOk()->assertJsonPath('data.choice', 'machine');
        $row = $this->wbc();
        $this->assertSame('7.5', rtrim(rtrim($row->value_text, '0'), '.'));
        $this->assertSame('analyzer', $row->source);
        $this->assertSame('resolved', $this->conflicts()->first()->status);
        $this->as($this->lab['tech'])->postJson("/lab/results/conflicts/{$c->id}/resolve", ['choice' => 'manual'])->assertStatus(409)->assertJsonPath('reason', 'already_resolved');

        $log = $this->asSystem(fn () => DB::table('audit_logs')->whereRaw("new_values->>'action' = 'result_conflict_resolved'")->get());
        $this->assertCount(1, $log);
        $this->as($this->lab['path'])->postJson("/lab/orders/{$this->order}/results/verify")->assertOk();
    }

    public function test_keeping_the_typed_value_changes_nothing_but_closes_the_conflict(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->typeValue('wbc', 'wbc', '9.9');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202);
        $c = $this->conflicts()->first();
        $this->as($this->lab['tech'])->postJson("/lab/results/conflicts/{$c->id}/resolve", ['choice' => 'manual'])->assertOk();
        $this->assertSame('9.9', rtrim(rtrim($this->wbc()->value_text, '0'), '.'));
        $this->assertSame('manual', $this->wbc()->source);
        $this->as($this->lab['tech'])->postJson("/lab/results/conflicts/{$c->id}/resolve", ['choice' => 'nonsense'])->assertStatus(422);
    }

    public function test_typing_over_an_unverified_machine_value_also_records_a_conflict(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->assertJsonPath('data.created', 1);
        $this->typeValue('wbc', 'wbc', '8.8');
        $c = $this->conflicts()->first();
        $this->assertNotNull($c);
        $this->assertSame('pending', $c->status);
        $this->assertSame('8.8', rtrim(rtrim($this->wbc()->value_text, '0'), '.'));
        $this->assertSame('7.5', rtrim(rtrim($c->machine_value, '0'), '.'));
    }

    public function test_the_same_value_from_the_machine_is_no_conflict(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->typeValue('wbc', 'wbc', '7.5');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202);
        $this->assertCount(0, $this->conflicts());
    }

    public function test_a_verified_result_cannot_be_overwritten_by_the_machine_or_resolved_away(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->typeValue('wbc', 'wbc', '9.9');
        $this->as($this->lab['path'])->postJson("/lab/orders/{$this->order}/results/verify")->assertOk();
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202);
        $this->assertSame('9.9', rtrim(rtrim($this->wbc()->value_text, '0'), '.'));
        $this->assertCount(0, $this->conflicts()->where('status', 'pending'));
    }

    public function test_review_acceptance_over_a_typed_value_keeps_both(): void
    {
        $this->bootAnalyzer('auto_import_review');
        $this->typeValue('wbc', 'wbc', '9.9');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->assertJsonPath('data.queued', 1);
        $item = $this->as($this->lab['tech'])->getJson('/lab/analyzer/queue?filter[status]=pending')->json('items.data.0.id');
        $this->as($this->lab['tech'])->postJson("/lab/analyzer/queue/{$item}/accept")->assertOk()->assertJsonPath('data.conflict', true);
        $this->assertCount(1, $this->conflicts());
        $this->assertSame('9.9', rtrim(rtrim($this->wbc()->value_text, '0'), '.'));
    }

    public function test_another_company_cannot_resolve_it_and_a_receptionist_cannot_either(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->typeValue('wbc', 'wbc', '9.9');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202);
        $c = $this->conflicts()->first();
        $other = $this->bootLab('Neighbour Lab');
        $this->as($other['tech'])->postJson("/lab/results/conflicts/{$c->id}/resolve", ['choice' => 'machine'])->assertNotFound();
        $this->as($this->lab['reception'])->postJson("/lab/results/conflicts/{$c->id}/resolve", ['choice' => 'machine'])->assertForbidden();
        $this->assertSame('pending', $this->conflicts()->first()->status);
    }
}
