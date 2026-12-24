<?php

namespace Tests\Feature\Analyzer;

use App\Models\Inventory\Instrument;
use App\Services\Analyzer\AnalyzerIngestionService;
use App\Services\Analyzer\MachineSeeder;
use App\Services\Analyzer\PortProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** "Add machine" wizard: library search, create from a model, setup card, connection check, dry-run simulator, map suggestions, isolation. */
class MachineWizardTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    private bool $listening = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listening = true;
        $test = $this;
        // no real network in tests: the probe is a fake
        $this->app->instance(PortProbe::class, new class($test) extends PortProbe
        {
            public function __construct(private MachineWizardTest $t) {}

            public function isOpen(int $port): bool
            {
                return $this->t->listening();
            }
        });
        $this->bootAnalyzer('manual_only');
    }

    public function listening(): bool
    {
        return $this->listening;
    }

    private function model(string $vendor, string $model): array
    {
        $rows = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?'.http_build_query(['filter' => ['search' => "$vendor $model"], 'per_page' => 100]))->assertOk()->json('data');

        return collect($rows)->firstWhere('model', $model) ?? $this->fail("$vendor $model not in the library");
    }

    private function create(array $lab, array $m, array $extra = [])
    {
        return $this->as($lab['owner'])->postJson("/admin/api/instruments/library/{$m['id']}/instruments", $extra + ['code' => 'LIB'.random_int(100, 999), 'name' => $m['model'].' bench', 'branch_id' => $lab['branch']->id, 'department_id' => $lab['hem']->id ?? null, 'machine_ip' => '192.168.1.50']);
    }

    public function test_search_filters_sorts_and_rejects_unknown_filters(): void
    {
        $this->assertGreaterThan(300, $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?per_page=1')->json('total'));
        $hits = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?filter[search]=sysmex xn&per_page=50')->json('data');
        $this->assertNotEmpty($hits);
        foreach ($hits as $h) {
            $this->assertSame('Sysmex', $h['vendor']);
        }
        $cat = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?filter[category]=molecular&sort=model&per_page=50')->json('data');
        $this->assertSame(['molecular'], array_values(array_unique(array_column($cat, 'category'))));
        // compared with the order of the database itself: upper/lower case and hyphens sort differently from one collation to the next
        $byModel = DB::table('analyzer_machine_models')->where('category', 'molecular')->orderBy('model')->limit(50)->pluck('model')->all();
        $this->assertSame($byModel, array_column($cat, 'model'));
        $desc = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?filter[category]=molecular&sort=-model&per_page=50')->json('data');
        $this->assertSame(array_reverse($byModel), array_column($desc, 'model'));
        $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?filter[password]=x')->assertStatus(400);
        $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?filter[search]=%25_%25')->assertOk();
        $facets = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library/facets')->json('data');
        $this->assertArrayHasKey('hematology', $facets['categories']);
        $this->assertContains('Mindray', $facets['vendors']);
    }

    public function test_library_ids_are_uuid_v7_and_every_row_says_verify(): void
    {
        $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library?per_page=1')->assertOk();
        $this->assertSame(0, DB::table('analyzer_machine_models')->whereRaw("substr(id::text, 15, 1) <> '7'")->count());
        $this->assertSame(0, DB::table('analyzer_machine_models')->whereRaw("verify_note not ilike '%interface manual%'")->count());
        $this->assertSame(0, DB::table('analyzer_machine_models')->where('verify_note', 'ilike', '%certified driver%')->where('verify_note', 'not ilike', '%not a certified%')->count());
    }

    public function test_show_returns_mapping_template_setup_card_and_links(): void
    {
        $m = $this->model('Mindray', 'BC-5000');
        $d = $this->as($this->lab['owner'])->getJson("/admin/api/instruments/library/{$m['id']}")->assertOk()->json('data');
        $this->assertSame('hl7', $d['interface_type']);
        $this->assertContains('6690-2', array_column($d['code_map'], 'code'));
        $this->assertNotEmpty($d['setup']['settings']);
        $this->assertLessThanOrEqual(4, count($d['links']));
        $this->assertContains('unchecked', array_column($d['links'], 'status'));
        $this->assertStringContainsString('interface manual', mb_strtolower($d['setup']['verify']));
    }

    public function test_wizard_creates_a_manual_only_instrument_with_port_profile_maps_and_audit(): void
    {
        $m = $this->model('Sysmex', 'XN-1000');
        $r = $this->create($this->lab, $m)->assertCreated()->json('data');
        $this->assertGreaterThanOrEqual(5100, $r['tcp_port']);
        $this->assertGreaterThanOrEqual(2, $r['mapped']);
        $this->assertNotEmpty($r['missing'], 'codes the catalog lacks are listed, not invented');
        $this->assertContains('192.168.1.50', array_column($r['setup']['settings'], 'value'), 'allowed IP shown');
        $i = $this->asSystem(fn () => DB::table('instruments')->where('id', $r['id'])->first());
        $this->assertSame('manual_only', $i->analyzer_mode);
        $this->assertSame('astm', $i->interface_type);
        $this->assertSame('192.168.1.50', $i->tcp_allowed_ips);
        $this->assertSame('Sysmex', $i->manufacturer);
        $this->assertSame($this->lab['company']->id, $i->company_id);
        $this->assertSame('7', $i->id[14]);
        $profile = $this->asSystem(fn () => DB::table('analyzer_profiles')->where('id', $r['profile_id'])->first());
        $this->assertSame($this->lab['company']->id, $profile->company_id);
        $this->assertSame('7', $profile->id[14]);
        $this->assertStringContainsString("verify against your analyzer's interface manual", mb_strtolower($profile->verify_note));
        $hgb = $this->asSystem(fn () => DB::table('analyzer_test_maps')->where('instrument_id', $r['id'])->where('analyzer_code', 'HGB')->exists());
        $this->assertTrue($hgb);
        $logged = $this->asSystem(fn () => DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->whereRaw("new_values->>'action' = 'instrument_created_from_library'")->count());
        $this->assertSame(1, $logged);

        // second machine of the same model: own port, same editable company profile
        $r2 = $this->create($this->lab, $m)->assertCreated()->json('data');
        $this->assertNotSame($r['tcp_port'], $r2['tcp_port']);
        $this->assertSame($r['profile_id'], $r2['profile_id']);
    }

    public function test_wizard_validates_and_needs_the_manage_permission(): void
    {
        $m = $this->model('Mindray', 'BC-5000');
        $this->as($this->lab['owner'])->postJson("/admin/api/instruments/library/{$m['id']}/instruments", ['code' => 'bad code!', 'name' => '', 'branch_id' => 'x', 'machine_ip' => 'http://evil'])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'branch_id', 'machine_ip']);
        $this->as($this->lab['reception'])->postJson("/admin/api/instruments/library/{$m['id']}/instruments", ['code' => 'X1', 'name' => 'x', 'branch_id' => $this->lab['branch']->id])->assertForbidden();
        $this->create($this->lab, $m, ['code' => 'DUP1'])->assertCreated();
        $this->create($this->lab, $m, ['code' => 'dup1'])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_picture_only_and_washer_models_create_without_a_listener_port(): void
    {
        $us = $this->model('Mindray', 'DC-N3');
        $r = $this->create($this->lab, $us)->assertCreated()->json('data');
        $this->assertNull($r['tcp_port']);
        $row = $this->asSystem(fn () => DB::table('instruments')->where('id', $r['id'])->first());
        $this->assertSame('ultrasound', $row->image_kind);
        $this->assertSame('file', $row->interface_type);
    }

    public function test_test_connection_reports_each_step_and_never_touches_the_network(): void
    {
        $m = $this->model('Mindray', 'BC-5000');
        $id = $this->create($this->lab, $m)->assertCreated()->json('data.id');
        $this->listening = false;
        $bad = $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/test-connection")->assertOk()->json('data');
        $this->assertSame('blocked', $bad['status']);
        $this->assertSame('fail', collect($bad['checks'])->firstWhere('key', 'listener')['status']);

        $this->listening = true;
        $ok = $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/test-connection")->assertOk()->json('data');
        $this->assertSame('attention', $ok['status'], 'listener fine, but no message has arrived yet');
        $this->assertSame('ok', collect($ok['checks'])->firstWhere('key', 'listener')['status']);
        $this->assertSame('warn', collect($ok['checks'])->firstWhere('key', 'last_message')['status']);

        $this->as($this->lab['owner'])->patchJson("/admin/api/instruments/{$id}", ['tcp_allowed_ips' => null])->assertOk();
        $noip = $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/test-connection")->json('data');
        $this->assertSame('fail', collect($noip['checks'])->firstWhere('key', 'allowed_ips')['status']);
    }

    public function test_simulator_is_a_dry_run_that_shows_mapping_and_flags_unknown_codes(): void
    {
        $m = $this->model('Mindray', 'BC-5000');
        $id = $this->create($this->lab, $m)->assertCreated()->json('data.id');
        $before = $this->asSystem(fn () => [DB::table('results')->count(), DB::table('analyzer_messages')->count(), DB::table('analyzer_review_queue')->count()]);
        $sim = $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/simulate", ['with_unknown_code' => true])->assertOk()->json('data');
        $this->assertTrue($sim['dry_run']);
        $this->assertSame('hl7', $sim['protocol']);
        $this->assertStringStartsWith('MSH|', $sim['raw']);
        $this->assertGreaterThanOrEqual(2, $sim['mapped']);
        $this->assertSame(['XYZ99'], $sim['unmapped']);
        $this->assertContains('718-7', array_column($sim['lines'], 'code'));
        $after = $this->asSystem(fn () => [DB::table('results')->count(), DB::table('analyzer_messages')->count(), DB::table('analyzer_review_queue')->count()]);
        $this->assertSame($before, $after, 'nothing is written');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->whereRaw("new_values->>'action' = 'instrument_sample_message_simulated'")->count()));
    }

    public function test_a_wizard_instrument_really_ingests_a_library_style_message_end_to_end(): void
    {
        $id = $this->create($this->lab, $this->model('Mindray', 'BC-5000'))->assertCreated()->json('data.id');
        $this->as($this->lab['owner'])->patchJson("/admin/api/instruments/{$id}", ['analyzer_mode' => 'auto_import_direct'])->assertOk();
        $hl7 = implode("\r", ['MSH|^~\\&|Mindray|BC-5000|LIS|LAB|20261218093500||ORU^R01|FIX-E2E-1|P|2.3.1', 'PID|1||SIM', 'OBR|1||'.$this->barcode, 'OBX|1|NM|718-7^HGB^LN||13.9|g/dL|||N|||F', 'OBX|2|NM|6690-2^WBC^LN||7.76|10*9/L|||N|||F']);
        $out = $this->inLab($this->lab, fn () => app(AnalyzerIngestionService::class)->ingest(Instrument::allBranches()->findOrFail($id), $hl7));
        $rows = $this->results();
        $this->assertNotEmpty($out);
        $this->assertSame('analyzer', $rows[$this->lab['params']['hb']]->source);
        $this->assertCount(2, $rows);
    }

    public function test_map_suggestions_by_code_and_name_then_accept(): void
    {
        $id = $this->create($this->lab, $this->model('Mindray', 'BS-480'))->assertCreated()->json('data.id');
        $s = $this->as($this->lab['owner'])->getJson("/admin/api/instruments/{$id}/map-suggestions")->assertOk()->json('data');
        $glu = collect($s)->firstWhere('analyzer_code', 'GLU');
        $this->assertNotNull($glu, 'GLU maps to FBS which this catalog lacks, so it is open');
        $this->assertSame('GLU', $glu['candidates'][0]['code']);
        $this->assertGreaterThanOrEqual(80, $glu['candidates'][0]['score']);

        $choice = ['analyzer_code' => 'GLU', 'parameter_id' => $glu['candidates'][0]['parameter_id']];
        $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/map-suggestions", ['choices' => [$choice]])->assertOk()->assertJsonPath('data.created', 1);
        $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/map-suggestions", ['choices' => [$choice]])->assertOk()->assertJsonPath('data.skipped', 1);
        $left = $this->as($this->lab['owner'])->getJson("/admin/api/instruments/{$id}/map-suggestions")->json('data');
        $this->assertNull(collect($left)->firstWhere('analyzer_code', 'GLU'));
        $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/map-suggestions", ['choices' => [['analyzer_code' => 'NOPE', 'parameter_id' => $choice['parameter_id']]]])->assertStatus(422);
    }

    public function test_another_company_cannot_see_use_or_map_into_this_companys_machines(): void
    {
        $m = $this->model('Mindray', 'BC-5000');
        $created = $this->create($this->lab, $m)->assertCreated()->json('data');
        $id = $created['id'];
        $paramA = $this->lab['params']['hb'];

        $b = $this->createLab('Other Co');
        $owner = $b['owner'];
        foreach (['get' => ['setup-card', 'map-suggestions'], 'post' => ['test-connection', 'simulate']] as $verb => $paths) {
            foreach ($paths as $p) {
                $this->as($owner)->json($verb, "/admin/api/instruments/{$id}/{$p}")->assertNotFound();
            }
        }
        $this->as($owner)->postJson("/admin/api/instruments/{$id}/map-suggestions", ['choices' => [['analyzer_code' => 'WBC', 'parameter_id' => $paramA]]])->assertNotFound();
        $this->assertNotContains($id, array_column($this->as($owner)->getJson('/admin/api/instruments')->json('data'), 'id'));
        $this->assertSame([], $this->as($owner)->getJson('/admin/api/instruments/profiles')->json('data') === [] ? [] : array_values(array_filter($this->as($owner)->getJson('/admin/api/instruments/profiles')->json('data'), fn ($p) => str_starts_with($p['code'], 'LIB-'))));

        // company B builds its own machine from the same library model: its own profile, own maps, port never shared
        $r = $this->as($owner)->postJson("/admin/api/instruments/library/{$m['id']}/instruments", ['code' => 'B1', 'name' => 'B bench', 'branch_id' => $b['branch']->id, 'machine_ip' => '10.0.0.9'])->assertCreated()->json('data');
        $this->assertNotSame($created['profile_id'], $r['profile_id']);
        $this->assertNotSame($created['tcp_port'], $r['tcp_port']);
        $this->assertSame($b['company']->id, $this->asSystem(fn () => DB::table('analyzer_profiles')->where('id', $r['profile_id'])->value('company_id')));
        $this->assertSame(0, $this->asSystem(fn () => DB::table('analyzer_test_maps')->where('instrument_id', $r['id'])->where('company_id', '<>', $b['company']->id)->count()));
        // a foreign parameter id is refused for company A's own instrument too
        $this->as($this->lab['owner'])->postJson("/admin/api/instruments/{$id}/map-suggestions", ['choices' => [['analyzer_code' => 'WBC', 'parameter_id' => (string) Str::uuid7()]]])->assertStatus(422);
    }

    public function test_seeding_the_library_twice_changes_nothing(): void
    {
        $seeder = app(MachineSeeder::class);
        $seeder->seed();
        $n = DB::table('analyzer_machine_models')->count();
        $ids = DB::table('analyzer_machine_models')->orderBy('key')->pluck('id', 'key');
        $r = $seeder->seed();
        $this->assertSame(0, $r['created']);
        $this->assertSame($n, DB::table('analyzer_machine_models')->count());
        $this->assertEquals($ids, DB::table('analyzer_machine_models')->orderBy('key')->pluck('id', 'key'));
    }

    public function test_flow_and_software_depend_on_how_the_machine_connects(): void
    {
        $serial = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library/'.$this->model('Sysmex', 'KX-21N')['id'])->assertOk()->json('data.setup');
        $keys = array_column($serial['flow'], 'key');
        $this->assertSame(['analyzer', 'link', 'bridge', 'lis', 'mapping', 'sheet'], $keys);
        $this->assertStringContainsString('analyzer:serial-bridge', collect($serial['flow'])->firstWhere('key', 'bridge')['values'][0]['value']);
        $this->assertStringContainsString('ftdichip.com', $serial['software'][0]['url']);
        $net = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library/'.$this->model('Mindray', 'BC-5000')['id'])->json('data.setup');
        $this->assertSame([], $net['software'], 'network machines need nothing installed');
        $this->assertNotContains('bridge', array_column($net['flow'], 'key'));
        $file = $this->as($this->lab['owner'])->getJson('/admin/api/instruments/library/'.$this->model('Mindray', 'DC-N3')['id'])->json('data.setup');
        $this->assertSame(['analyzer', 'link', 'lis', 'mapping', 'sheet'], array_column($file['flow'], 'key'));
    }
}
