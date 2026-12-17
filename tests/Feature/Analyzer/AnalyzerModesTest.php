<?php

namespace Tests\Feature\Analyzer;

use App\Models\Inventory\Instrument;
use App\Support\Analyzer\AnalyzerMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** Addendum 27 (1): the four modes behave per the table, are audited, and re-delivery is idempotent in every mode. */
class AnalyzerModesTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    private function setMode(?string $mode): void
    {
        $owner = $this->lab['owner'];
        $this->as($owner)->patchJson("/admin/api/instruments/{$this->instrument->id}", ['analyzer_mode' => $mode])->assertOk();
        $this->instrument->refresh();
    }

    private function counts(): array
    {
        return $this->asSystem(fn () => [
            'messages' => DB::table('analyzer_messages')->count(), 'queue' => DB::table('analyzer_review_queue')->where('status', 'pending')->count(),
            'results' => DB::table('results')->where('source', 'analyzer')->count(),
        ]);
    }

    public function test_default_is_manual_only_and_nothing_is_applied_but_the_message_is_logged(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->asSystem(fn () => DB::table('instruments')->where('id', $this->instrument->id)->update(['analyzer_mode' => null])); // no mode of its own, department default
        $this->assertSame('manual_only', $this->asSystem(fn () => (string) DB::table('departments')->where('id', $this->lab['hem']->id)->value('analyzer_mode')));

        $r = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data');
        $this->assertSame(0, $r['created']);
        $this->assertSame(0, $r['queued']);
        $this->assertSame('manual_only', $r['mode']);
        $this->assertSame(['messages' => 1, 'queue' => 0, 'results' => 0], $this->counts());
        $this->assertSame('manual_only', $this->asSystem(fn () => (string) DB::table('analyzer_messages')->value('mode_applied')));
        $this->assertCount(0, $this->results());
    }

    public function test_schema_default_for_a_new_instrument_is_the_department_default_manual_only(): void
    {
        $this->bootAnalyzer();
        $row = $this->asSystem(fn () => $this->ins('instruments', ['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'code' => 'NEW1', 'name' => 'New analyzer']));
        $this->assertNull($this->asSystem(fn () => DB::table('instruments')->where('id', $row)->value('analyzer_mode')));
        $this->assertSame('manual_only', AnalyzerMode::effective(Instrument::allBranches()->find($row))->value);
    }

    public function test_review_mode_queues_every_usable_value_and_one_click_applies_it(): void
    {
        $this->bootAnalyzer('auto_import_review');
        $r = $this->send($this->hl7([['HGB', '95', 'L', 'F'], ['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data');
        $this->assertSame(0, $r['created']);
        $this->assertSame(2, $r['queued']);
        $this->assertCount(0, $this->results());

        $items = $this->as($this->lab['tech'])->getJson('/lab/analyzer/queue?filter[status]=pending')->json('items.data');
        $this->assertCount(2, $items);
        $this->assertSame(['awaiting_review'], array_values(array_unique(array_column($items, 'reason'))));
        $hb = collect($items)->firstWhere('analyzer_code', 'HGB');
        $this->assertSame('9.5', rtrim(rtrim($hb['value_text'], '0'), '.'), 'the reviewer sees the catalog-unit value (multiplier applied)');

        $this->as($this->lab['tech'])->postJson("/lab/analyzer/queue/{$hb['id']}/accept")->assertOk();
        $row = $this->results()[$this->lab['params']['hb']];
        $this->assertSame('entered', $row->status);
        $this->assertSame('analyzer', $row->source);
        $this->assertSame('9.5', rtrim(rtrim($row->value_text, '0'), '.'));
        $this->assertSame('low', $row->flag);
    }

    public function test_direct_mode_applies_values_as_entered(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $r = $this->send($this->hl7([['HGB', '135', 'N', 'F'], ['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data');
        $this->assertSame(2, $r['created']);
        $this->assertSame('entered', $this->results()[$this->lab['params']['wbc']]->status);
    }

    public function test_off_mode_logs_the_message_but_never_applies_or_stores_pictures(): void
    {
        $this->bootAnalyzer('off');
        $body = $this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('WBC_HIST', $this->png())]);
        $r = $this->send($body)->assertStatus(202)->json('data');
        $this->assertSame('discarded', $r['status']);
        $this->assertSame(0, $r['created'] + $r['queued'] + $r['images']);
        $this->assertSame(1, $this->counts()['messages']);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_images')->count()));
        $this->assertSame(0, $this->counts()['results']);
        $this->assertSame('discarded', $this->asSystem(fn () => (string) DB::table('analyzer_messages')->value('status')));
    }

    public function test_a_message_logged_under_manual_only_can_be_sent_to_review_by_a_person_but_an_off_message_cannot(): void
    {
        $this->bootAnalyzer('manual_only');
        $id = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data.message_id');
        $detail = $this->as($this->lab['tech'])->getJson("/lab/analyzer/messages/{$id}")->assertOk()->json('data');
        $this->assertTrue($detail['can_reprocess']);
        $this->assertStringContainsString('OBX', $detail['payload']);

        $this->as($this->lab['tech'])->postJson("/lab/analyzer/messages/{$id}/reprocess")->assertOk()->assertJsonPath('data.queued', 1);
        $this->as($this->lab['tech'])->postJson("/lab/analyzer/messages/{$id}/reprocess")->assertStatus(409)->assertJsonPath('reason', 'not_reprocessable');

        $this->setMode('off');
        $off = $this->send($this->hl7([['WBC', '7.7', 'N', 'F']], null, 'M2'))->assertStatus(202)->json('data.message_id');
        $this->as($this->lab['tech'])->postJson("/lab/analyzer/messages/{$off}/reprocess")->assertStatus(409);
    }

    public function test_mode_changes_are_audited_and_apply_to_the_next_message(): void
    {
        $this->bootAnalyzer('manual_only');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1'))->assertStatus(202)->assertJsonPath('data.created', 0);
        $this->setMode('auto_import_direct');
        $this->send($this->hl7([['WBC', '7.6', 'N', 'F']], null, 'M2'))->assertStatus(202)->assertJsonPath('data.created', 1);
        $this->setMode('off');
        $this->send($this->hl7([['WBC', '7.7', 'N', 'F']], null, 'M3'))->assertStatus(202)->assertJsonPath('data.status', 'discarded');

        $log = $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $this->instrument->id)->get());
        $changes = $log->filter(fn ($l) => str_contains((string) $l->new_values, 'instrument_mode_changed'));
        $this->assertCount(2, $changes);
        $this->assertStringContainsString('auto_import_direct', (string) $changes->first()->new_values);
    }

    public function test_department_default_drives_instruments_without_their_own_mode(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->setMode(null);
        $this->as($this->lab['owner'])->putJson("/admin/api/instruments/department-modes/{$this->lab['hem']->id}", ['analyzer_mode' => 'auto_import_review'])->assertOk();
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->assertJsonPath('data.queued', 1)->assertJsonPath('data.mode', 'auto_import_review');
        $this->as($this->lab['owner'])->putJson("/admin/api/instruments/department-modes/{$this->lab['hem']->id}", ['analyzer_mode' => 'nonsense'])->assertStatus(422);
        $log = $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $this->lab['hem']->id)->get());
        $this->assertTrue($log->contains(fn ($l) => str_contains((string) $l->new_values, 'department_analyzer_mode_changed')));
    }

    public function test_redelivery_is_idempotent_in_every_mode(): void
    {
        foreach (['manual_only', 'auto_import_review', 'auto_import_direct', 'off'] as $i => $mode) {
            $this->bootAnalyzer($mode, ['code' => 'IDEM'.$i, 'api_key_id' => 'ak_idem'.$i]);
            $body = $this->hl7([['WBC', '7.5', 'N', 'F']], null, 'ID'.$i);
            $first = $this->send($body, null, null, 'ak_idem'.$i)->assertStatus(202)->json('data');
            $again = $this->send($body, null, null, 'ak_idem'.$i)->assertOk()->json('data');
            $this->assertTrue($again['duplicate'], $mode);
            $this->assertSame($first['message_id'], $again['message_id']);
            $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_messages')->where('instrument_id', $this->instrument->id)->count()), $mode);
            $this->assertLessThanOrEqual(1, $this->asSystem(fn () => DB::table('analyzer_review_queue')->where('instrument_id', $this->instrument->id)->count()), $mode);
        }
    }

    public function test_a_person_uploading_a_csv_to_a_manual_only_instrument_gets_review_items_and_an_off_instrument_refuses(): void
    {
        $this->bootAnalyzer('manual_only');
        $csv = "barcode,code,value\n{$this->barcode},WBC,6.9\n";
        $file = UploadedFile::fake()->createWithContent('run.csv', $csv);
        $this->as($this->lab['tech'])->post('/lab/analyzer/import-csv', ['instrument_id' => $this->instrument->id, 'file' => $file], ['Accept' => 'application/json'])->assertStatus(201)->assertJsonPath('data.queued', 1);

        $this->setMode('off');
        $file = UploadedFile::fake()->createWithContent('run2.csv', "barcode,code,value\n{$this->barcode},WBC,7.9\n");
        $this->as($this->lab['tech'])->post('/lab/analyzer/import-csv', ['instrument_id' => $this->instrument->id, 'file' => $file], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_the_same_analyte_in_another_test_of_the_sample_is_found_by_parameter_code(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        // the order carries the Hb line; map HGB to a parameter that only exists in a different test row with the same code
        $this->send($this->hl7([['HGB', '140', 'N', 'F']]))->assertStatus(202)->assertJsonPath('data.created', 1);
        $this->assertSame('14', rtrim(rtrim($this->results()[$this->lab['params']['hb']]->value_text, '0'), '.'));
    }

    public function test_other_companies_cannot_see_or_change_this_instrument_or_its_messages(): void
    {
        $this->bootAnalyzer('manual_only');
        $id = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data.message_id');
        $other = $this->bootLab('Other Lab');
        $stranger = $this->staff($other, 'Pathologist');

        $this->as($stranger)->getJson("/lab/analyzer/messages/{$id}")->assertNotFound();
        $this->as($stranger)->postJson("/lab/analyzer/messages/{$id}/reprocess")->assertNotFound();
        $this->as($other['owner'])->patchJson("/admin/api/instruments/{$this->instrument->id}", ['analyzer_mode' => 'off'])->assertNotFound();
        $this->assertSame([], $this->as($stranger)->getJson('/lab/analyzer/messages')->json('messages.data'));
        $this->assertSame('manual_only', $this->asSystem(fn () => (string) DB::table('instruments')->where('id', $this->instrument->id)->value('analyzer_mode')));
    }
}
