<?php

namespace Tests\Feature\Lab;

use App\Models\Inventory\Instrument;
use App\Services\Analyzer\AnalyzerSignature;
use App\Support\Lab\SystemUsers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class AnalyzerIngestionTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private Instrument $instrument;

    private string $order;

    private string $barcode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
        $cid = $this->lab['company']->id;

        $this->instrument = $this->asSystem(function () use ($cid) {
            $i = Instrument::factory()->state(['company_id' => $cid, 'branch_id' => $this->lab['branch']->id, 'department_id' => $this->lab['hem']->id])->create(['interface_type' => 'hl7', 'analyzer_mode' => 'auto_import_direct', 'api_key_id' => 'ak_sysmex01', 'api_secret' => 'top-secret-value']);
            $this->ins('analyzer_test_maps', ['company_id' => $cid, 'instrument_id' => $i->id, 'parameter_id' => $this->lab['params']['hb'], 'analyzer_code' => 'HGB', 'multiplier' => 0.1]); // analyzer reports g/L
            $this->ins('analyzer_test_maps', ['company_id' => $cid, 'instrument_id' => $i->id, 'parameter_id' => $this->lab['params']['wbc'], 'analyzer_code' => 'WBC', 'multiplier' => 1]);

            return $i;
        });

        $this->order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab, ['sex' => 'male'])->id, 'collect_now' => true, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['wbc']->id]]])->assertCreated()->json('data.order.id');
        $this->barcode = $this->asSystem(fn () => (string) DB::table('samples')->where('order_id', $this->order)->value('barcode'));
    }

    private function hl7(array $obx, ?string $barcode = null, string $control = 'M1'): string
    {
        $lines = ["MSH|^~\\&|XN|LAB|LIS|LAB|20260101||ORU^R01|{$control}|P|2.5", 'PID|1||P1', 'OBR|1||'.($barcode ?? $this->barcode)];
        foreach ($obx as $i => [$code, $value, $flag, $status]) {
            $lines[] = 'OBX|'.($i + 1)."|NM|{$code}||{$value}|x||{$flag}|||{$status}";
        }

        return implode("\r", $lines);
    }

    private function send(string $body, ?string $secret = null, ?int $ts = null, ?string $key = null)
    {
        $ts ??= time();
        $headers = ['X-Analyzer-Key' => $key ?? 'ak_sysmex01', 'X-Analyzer-Timestamp' => (string) $ts, 'X-Analyzer-Signature' => AnalyzerSignature::sign($secret ?? 'top-secret-value', $ts, $body), 'Accept' => 'application/json'];
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->call('POST', '/api/v1/analyzer/messages', [], [], [], $this->transformHeadersToServerVars($headers) + ['CONTENT_TYPE' => 'text/plain'], $body);
    }

    private function results()
    {
        return $this->asSystem(fn () => DB::table('results as r')->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')->where('oi.order_id', $this->order)->get(['r.*'])->keyBy('parameter_id'));
    }

    public function test_credentials_are_checked_and_every_failure_looks_the_same(): void
    {
        $body = $this->hl7([['WBC', '7.5', 'N', 'F']]);
        $a = $this->send($body, 'wrong-secret')->assertStatus(401);
        $b = $this->send($body, null, null, 'ak_unknown')->assertStatus(401);
        $this->assertSame($a->json(), $b->json(), 'no oracle for key existence');
        $this->send($body, null, time() - 4000)->assertStatus(401); // replay window
        $this->send($body.' ')->assertStatus(202); // a different (valid) body signed correctly is fine; tampering is below
        $ts = time();
        $sig = AnalyzerSignature::sign('top-secret-value', $ts, $body);
        $this->call('POST', '/api/v1/analyzer/messages', [], [], [], $this->transformHeadersToServerVars(['X-Analyzer-Key' => 'ak_sysmex01', 'X-Analyzer-Timestamp' => (string) $ts, 'X-Analyzer-Signature' => $sig, 'Accept' => 'application/json']), $body.'TAMPERED')->assertStatus(401);
        $this->postJson('/api/v1/analyzer/messages', [])->assertStatus(401);

        $this->asSystem(fn () => DB::table('instruments')->where('id', $this->instrument->id)->update(['is_active' => false]));
        $this->send($this->hl7([['WBC', '7.6', 'N', 'F']]))->assertStatus(401);
    }

    public function test_mapped_values_become_analyzer_results_with_flags_scaling_and_the_system_user(): void
    {
        $r = $this->send($this->hl7([['HGB', '95', 'L', 'F'], ['WBC', '7.5', 'N', 'F']]))->assertStatus(202)->json('data');
        $this->assertSame(2, $r['created']);
        $this->assertSame(0, $r['queued']);

        $rows = $this->results();
        $hb = $rows[$this->lab['params']['hb']];
        $this->assertSame('9.5', rtrim(rtrim($hb->value_text, '0'), '.'), '95 g/L x 0.1');
        $this->assertSame('low', $hb->flag);
        $this->assertSame('analyzer', $hb->source);
        $this->assertSame('entered', $hb->status);
        $this->assertSame($this->instrument->id, $hb->instrument_id);
        $this->assertNotNull($hb->analyzer_message_id);
        $this->assertSame(SystemUsers::analyzer($this->lab['company']->id), $hb->entered_by);
        $this->assertSame('normal', $rows[$this->lab['params']['wbc']]->flag);
        $this->assertSame('resulted', $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $this->order)->where('test_id', $this->lab['hb']->id)->value('status')));
    }

    public function test_raw_message_is_stored_encrypted_and_redelivery_is_idempotent(): void
    {
        $body = $this->hl7([['WBC', '7.5', 'N', 'F']]);
        $first = $this->send($body)->assertStatus(202)->json('data');
        $again = $this->send($body)->assertOk()->json('data');
        $this->assertTrue($again['duplicate']);
        $this->assertSame($first['message_id'], $again['message_id']);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
        $this->assertSame(1, $this->results()->count());

        $raw = $this->asSystem(fn () => (string) DB::table('analyzer_messages')->value('payload'));
        $this->assertStringNotContainsString('ORU', $raw);
        $this->assertStringNotContainsString($this->barcode, $raw);
    }

    public function test_unmapped_code_unknown_sample_and_flagged_values_go_to_the_review_queue(): void
    {
        $body = $this->hl7([['XYZ', '1.0', 'N', 'F'], ['WBC', '8.0', 'E', 'F'], ['WBC', '7.9', 'N', 'P']]);
        $r = $this->send($body)->assertStatus(202)->json('data');
        $this->assertSame(0, $r['created']);
        $this->assertSame(3, $r['queued']);
        $this->send($this->hl7([['WBC', '7.0', 'N', 'F']], 'NO-SUCH-TUBE', 'M2'))->assertStatus(202)->assertJsonPath('data.queued', 1);

        $reasons = collect($this->as($this->lab['tech'])->getJson('/lab/analyzer/queue')->assertOk()->json('items.data'))->pluck('reason')->sort()->values()->all();
        $this->assertSame(['flagged', 'flagged', 'unmapped_code', 'unmatched_sample'], $reasons);
        $this->assertSame(0, $this->results()->count());
    }

    public function test_queue_rows_name_the_instrument_and_barcode_and_parameters_can_be_searched(): void
    {
        $this->send($this->hl7([['XYZ', '1.0', 'N', 'F']]))->assertStatus(202);
        $row = $this->as($this->lab['tech'])->getJson('/lab/analyzer/queue')->assertOk()->json('items.data.0');
        $this->assertSame($this->barcode, $row['barcode']);
        $this->assertNotEmpty($row['instrument']);

        $hits = $this->as($this->lab['tech'])->getJson('/lab/analyzer/parameters?q=hemo')->assertOk()->json('data');
        $this->assertContains('Hemoglobin', array_column($hits, 'name'));
        $this->as($this->lab['tech'])->getJson('/lab/analyzer/parameters?q=h')->assertStatus(422);
    }

    public function test_review_accept_creates_the_result_and_reject_closes_the_item(): void
    {
        $this->send($this->hl7([['WBC', '8.0', 'E', 'F'], ['WBC', '7.7', 'E', 'F']]))->assertStatus(202);
        $items = $this->as($this->lab['tech'])->getJson('/lab/analyzer/queue')->json('items.data');
        $this->assertCount(2, $items);

        $this->as($this->lab['reception'])->postJson("/lab/analyzer/queue/{$items[0]['id']}/accept")->assertForbidden();
        $this->as($this->lab['tech'])->postJson("/lab/analyzer/queue/{$items[0]['id']}/accept")->assertOk();
        $this->assertSame(1, $this->results()->count());
        $this->as($this->lab['tech'])->postJson("/lab/analyzer/queue/{$items[0]['id']}/accept")->assertStatus(409)->assertJsonPath('reason', 'already_resolved');

        $this->as($this->lab['tech'])->postJson("/lab/analyzer/queue/{$items[1]['id']}/reject", ['reason' => 'clot warning, repeat run'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertCount(0, $this->as($this->lab['tech'])->getJson('/lab/analyzer/queue?filter[status]=pending')->json('items.data'));
    }

    public function test_unmapped_code_can_be_mapped_while_accepting(): void
    {
        $this->asSystem(fn () => DB::table('analyzer_test_maps')->where('analyzer_code', 'WBC')->delete()); // one code per parameter per instrument
        $this->send($this->hl7([['LEU', '6.5', 'N', 'F']]))->assertStatus(202);
        $item = $this->as($this->lab['tech'])->getJson('/lab/analyzer/queue')->json('items.data.0');
        $this->as($this->lab['tech'])->postJson("/lab/analyzer/queue/{$item['id']}/accept", ['parameter_id' => $this->lab['params']['wbc'], 'remember_mapping' => true])->assertOk();
        $this->assertSame(1, $this->asSystem(fn () => DB::table('analyzer_test_maps')->where('analyzer_code', 'LEU')->count()));
        $this->send($this->hl7([['LEU', '6.6', 'N', 'F']], null, 'M9'))->assertStatus(202)->assertJsonPath('data.queued', 0);
    }

    public function test_a_rerun_replaces_an_unverified_analyzer_value_but_never_a_humans_entry(): void
    {
        $this->send($this->hl7([['WBC', '7.0', 'N', 'F']], null, 'R1'))->assertStatus(202);
        $this->send($this->hl7([['WBC', '7.2', 'N', 'F']], null, 'R2'))->assertStatus(202)->assertJsonPath('data.created', 1);
        $this->assertSame('7.2', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));

        // a technician types over it (manual entry), then a later analyzer result must not overwrite it
        $entries = [['order_item_id' => $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $this->order)->where('test_id', $this->lab['wbc']->id)->value('id')), 'parameter_id' => $this->lab['params']['wbc'], 'value' => '7.9']];
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$this->order}/results", ['entries' => $entries])->assertOk();
        $this->send($this->hl7([['WBC', '3.0', 'N', 'F']], null, 'R3'))->assertStatus(202)->assertJsonPath('data.created', 0)->assertJsonPath('data.queued', 0)->assertJsonPath('data.conflicts', 1);
        $this->assertSame('7.9', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));
        $this->assertSame('manual', $this->results()[$this->lab['params']['wbc']]->source);
        $this->assertSame('3.0', $this->asSystem(fn () => (string) DB::table('result_conflicts')->where('status', 'pending')->value('machine_value')), 'the machine value is kept beside the typed one');
    }

    public function test_auto_verify_rules_release_only_clean_analyzer_values(): void
    {
        $this->asSystem(fn () => $this->ins('department_workflow_settings', ['company_id' => $this->lab['company']->id, 'department_id' => $this->lab['hem']->id, 'auto_verify_enabled' => true, 'auto_verify_rules' => json_encode(['max_delta_percent' => 30])]));
        $this->send($this->hl7([['HGB', '150', 'N', 'F'], ['WBC', '25', 'H', 'F']]))->assertStatus(202);

        $rows = $this->results();
        $hb = $rows[$this->lab['params']['hb']];
        $this->assertSame('verified', $hb->status);
        $this->assertTrue((bool) $hb->auto_verified);
        $this->assertSame(SystemUsers::analyzer($this->lab['company']->id), $hb->verified_by);
        $this->assertSame('entered', $rows[$this->lab['params']['wbc']]->status, 'an abnormal value is never auto-verified');
        $this->assertFalse((bool) $rows[$this->lab['params']['wbc']]->auto_verified);

        $this->as($this->lab['path'])->postJson("/lab/orders/{$this->order}/results/approve")->assertOk()->assertJsonPath('data.approved', 1); // a human still signs
    }

    public function test_critical_analyzer_value_notifies_and_blocks_release(): void
    {
        $this->send($this->hl7([['HGB', '55', 'LL', 'F']]))->assertStatus(202)->assertJsonPath('data.created', 1);
        $this->assertSame('critical_low', $this->results()[$this->lab['params']['hb']]->flag);
        $n = $this->asSystem(fn () => DB::table('notifications')->whereRaw("data ->> 'event' = 'critical_result'")->count());
        $this->assertGreaterThan(0, $n, 'people who may call critical values are told');
    }

    public function test_astm_payload_is_accepted_through_the_same_endpoint(): void
    {
        $this->asSystem(fn () => DB::table('instruments')->where('id', $this->instrument->id)->update(['interface_type' => 'astm']));
        $astm = implode("\r", ['H|\\^&|||XN', 'P|1', "O|1|{$this->barcode}||^^^CBC", 'R|1|^^^WBC|6.1|x|4-10|N||F', 'L|1|N']);
        $this->send($astm)->assertStatus(202)->assertJsonPath('data.created', 1);
        $this->assertSame('6.1', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));
    }

    public function test_garbage_is_rejected_without_storing_anything(): void
    {
        $this->send('this is not a lab message')->assertStatus(422)->assertJsonPath('error.code', 'unprocessable_message');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_messages')->count()));
    }

    public function test_an_instrument_cannot_reach_another_labs_samples(): void
    {
        $other = $this->bootLab('Neighbour Lab');
        $o = $this->as($other['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($other)->id, 'items' => [['type' => 'test', 'id' => $other['wbc']->id]]])->assertCreated()->json('data.order.id');
        $theirTube = $this->asSystem(fn () => (string) DB::table('samples')->where('order_id', $o)->value('barcode'));

        $this->send($this->hl7([['WBC', '5.5', 'N', 'F']], $theirTube, 'X1'))->assertStatus(202); // barcodes repeat across labs (per-company sequences): the tube resolves inside THIS lab only
        $this->assertSame(0, $this->asSystem(fn () => DB::table('results as r')->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')->where('oi.order_id', $o)->count()));
    }

    public function test_csv_fallback_imports_through_the_same_mapping(): void
    {
        $csv = "barcode,code,value,unit,flag,run_id\n{$this->barcode},WBC,6.6,x10^3/uL,,RUN-7\n";
        $file = UploadedFile::fake()->createWithContent('run.csv', $csv);
        $this->as($this->lab['reception'])->post('/lab/analyzer/import-csv', ['instrument_id' => $this->instrument->id, 'file' => $file], ['Accept' => 'application/json'])->assertForbidden();
        $this->as($this->lab['tech'])->post('/lab/analyzer/import-csv', ['instrument_id' => $this->instrument->id, 'file' => $file], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.created', 1);
        $this->assertSame('RUN-7', $this->results()[$this->lab['params']['wbc']]->instrument_run_id);
    }

    public function test_secret_never_leaves_the_server(): void
    {
        $raw = $this->asSystem(fn () => (string) DB::table('instruments')->where('id', $this->instrument->id)->value('api_secret'));
        $this->assertStringNotContainsString('top-secret-value', $raw, 'stored encrypted');
        $this->assertArrayNotHasKey('api_secret', $this->asSystem(fn () => Instrument::query()->find($this->instrument->id)->toArray()));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_type', (new Instrument)->getMorphClass())->whereRaw('new_values::text like ?', ['%top-secret%'])->count()));
    }
}
