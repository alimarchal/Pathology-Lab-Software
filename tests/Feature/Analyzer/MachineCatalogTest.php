<?php

namespace Tests\Feature\Analyzer;

use App\Services\Analyzer\PortProbe;
use App\Support\Analyzer\Library\Machines;
use Database\Seeders\AnalyzerProfileSeeder;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The library against the real seeded catalog: every mapping target exists, SI units convert, the seeder fills the table. */
class MachineCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_migrated_and_seeded_databases_contain_the_whole_library(): void
    {
        $this->assertTrue(Schema::hasTable('analyzer_machine_models'));
        $n = count(Machines::all());
        $this->assertSame($n, DB::table('analyzer_machine_models')->count(), 'filled by the migration');
        DB::table('analyzer_machine_models')->delete();
        (new AnalyzerProfileSeeder)->run(); // what `migrate:fresh --seed` runs
        $this->assertSame($n, DB::table('analyzer_machine_models')->count());
        $this->assertGreaterThanOrEqual(400, $n);
    }

    public function test_every_code_map_target_exists_in_a_freshly_seeded_catalog(): void
    {
        $lab = $this->createLab();
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);
        $params = DB::table('test_parameters as tp')->join('tests as t', 't.id', '=', 'tp.test_id')->where('tp.company_id', $lab['company']->id)->whereNull('tp.deleted_at')->whereNull('t.deleted_at')->where('tp.kind', 'parameter')
            ->get(['tp.code as p', 't.code as t'])->groupBy(fn ($r) => strtolower($r->p))->map(fn ($g) => $g->pluck('t')->map('strtolower')->all());
        $bad = [];
        foreach (Machines::all() as $m) {
            foreach ($m['code_map'] as [$code, $param, $test]) {
                $tests = $params[strtolower($param)] ?? null;
                if ($tests === null) {
                    $bad[$param.' (no such parameter)'] = $m['key'];
                } elseif ($test !== null && ! in_array(strtolower($test), $tests, true)) {
                    $bad["$param not in test $test"] = $m['key'];
                }
            }
        }
        $this->assertSame([], $bad, 'library targets missing from the catalog');
    }

    public function test_models_without_a_code_map_are_picture_only_washers_or_generic_templates(): void
    {
        foreach (Machines::all() as $m) {
            if ($m['code_map'] === []) {
                $this->assertTrue(! $m['has_results'] || $m['category'] === 'generic', $m['key'].' has no code map and is not flagged');
            }
        }
    }

    public function test_si_machines_get_multipliers_from_the_unit_conversion_table(): void
    {
        $this->app->instance(PortProbe::class, new PortProbe);
        $lab = $this->createLab();
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);
        $owner = $lab['owner'];
        $model = collect($this->actingAs($owner)->getJson('/admin/api/instruments/library?filter[search]=mindray bs-480&per_page=5')->json('data'))->firstWhere('model', 'BS-480');
        $mk = fn (string $code, string $system) => $this->actingAs($owner)->postJson("/admin/api/instruments/library/{$model['id']}/instruments", ['code' => $code, 'name' => $code, 'branch_id' => $lab['branch']->id, 'unit_system' => $system, 'machine_ip' => '10.1.1.5'])->assertCreated()->json('data');
        $mult = fn (string $id, string $code) => (float) DB::table('analyzer_test_maps')->where('instrument_id', $id)->where('analyzer_code', $code)->value('multiplier');

        $plain = $mk('BS-PLAIN', 'catalog');
        $this->assertSame(1.0, $mult($plain['id'], 'GLU'));

        $si = $mk('BS-SI', 'si');
        $this->assertGreaterThan(5, $si['units']['converted']);
        $this->assertContains('ALT', $si['units']['unchanged'], 'U/L enzymes have no SI conversion and stay x1');
        $this->assertEqualsWithDelta(1 / 0.0555, $mult($si['id'], 'GLU'), 0.001);       // mmol/L -> mg/dL
        $this->assertEqualsWithDelta(1 / 88.4, $mult($si['id'], 'CREA'), 0.00001);       // umol/L -> mg/dL
        $this->assertEqualsWithDelta(1 / 0.02586, $mult($si['id'], 'CHOL'), 0.001);
        $this->assertSame(1.0, $mult($si['id'], 'ALT'));
        // company isolation: nothing leaked into another company's conversions
        $this->assertSame(0, DB::table('analyzer_test_maps')->where('instrument_id', $si['id'])->where('company_id', '<>', $lab['company']->id)->count());
    }
}
