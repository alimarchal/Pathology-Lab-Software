<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\FormulaEngine;
use App\Support\Lab\RangeProvenance;
use Database\Seeders\Narrative\NarrativeTemplateSeeder;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Catalog expansion (docs/research/full-gap-resolution.csv): data-integrity checks generated from the seeder data files, plus seeding,
 * idempotency, refresh, tenant-isolation and patient-safety checks against the database.
 */
class CatalogExpansionTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private const MAIN_FILES = ['hematology', 'chemistry', 'immunology', 'endocrinology', 'tumor_markers', 'microbiology', 'urine_stool', 'histopathology', 'molecular', 'toxicology'];

    /** numeric parameters that are dimensionless by nature (ratios, pH, SG, indices) */
    private const UNITLESS = ['FAG-R', 'BUNCR-R', 'FIB4-R', 'APRI-R', 'FAI-R', 'LT-PR', 'LT-LR', 'LT-LU', 'GLR-R', 'QA-R', 'UCC-R', 'UUA-R', 'ADRR-X', 'OGI-HOMA', 'FL-PH', 'CSF-PH', 'CSF-SG'];

    private static array $data;

    /** @return array{main: array<int,array>, exp: array<int,array>, packages: array, aliases: array, masters: array} */
    private static function data(): array
    {
        if (isset(self::$data)) {
            return self::$data;
        }
        require_once database_path('seeders/Catalog/helpers.php');
        $dir = database_path('seeders/Catalog');
        $main = $exp = [];
        foreach (self::MAIN_FILES as $f) {
            foreach (require "$dir/$f.php" as $t) {
                $main[] = $t;
            }
        }
        foreach (TestCatalogSeeder::EXPANSION_FILES as $f) {
            foreach (require "$dir/expansion/$f.php" as $t) {
                $t['_file'] = $f;
                $exp[] = $t;
            }
        }
        $masters = array_merge_recursive(require "$dir/masters.php", require "$dir/expansion/masters.php");

        return self::$data = ['main' => $main, 'exp' => $exp, 'packages' => require "$dir/expansion/packages.php", 'aliases' => require "$dir/expansion/aliases.php", 'masters' => $masters,
            'old_packages' => require "$dir/packages.php"];
    }

    /** @return array<int,array> leaf parameters of a test */
    private static function leaves(array $params): array
    {
        $out = [];
        foreach ($params as $p) {
            if ($p['kind'] === 'heading') {
                array_push($out, ...self::leaves($p['children']));
            } else {
                $out[] = $p;
            }
        }

        return $out;
    }

    private function seeded(string $name = 'Seed Lab'): string
    {
        $lab = $this->createLab($name);
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);

        return $lab['company']->id;
    }

    // ---------------------------------------------------------------- generated data checks (no DB)

    public function test_no_duplicate_codes_or_names_and_no_alias_collisions_anywhere_in_the_catalog(): void
    {
        $d = self::data();
        $all = array_merge($d['main'], $d['exp']);
        $codes = $names = $aliases = [];
        foreach ($all as $t) {
            $c = mb_strtolower($t['code']);
            $this->assertArrayNotHasKey($c, $codes, "duplicate test code {$t['code']}");
            $codes[$c] = $t['code'];
            $n = mb_strtolower($t['name']);
            $this->assertArrayNotHasKey($n, $names, "duplicate test name {$t['name']}");
            $names[$n] = $t['code'];
        }
        // aliases defined on tests + alias additions on existing tests
        $owned = [];
        foreach ($all as $t) {
            foreach ($t['alias'] ?? [] as $a) {
                $owned[] = [$t['code'], $a];
            }
        }
        foreach ($d['aliases'] as $code => $list) {
            $this->assertArrayHasKey(mb_strtolower($code), $codes, "alias additions reference unknown test $code");
            foreach ($list as $a) {
                $owned[] = [$code, $a];
            }
        }
        foreach ($owned as [$code, $a]) {
            $k = mb_strtolower($a);
            if (isset($aliases[$k])) {
                $this->assertSame($aliases[$k], $code, "alias '$a' is on both {$aliases[$k]} and $code");
            }
            $aliases[$k] = $code;
            if (isset($codes[$k])) {
                $this->assertSame(mb_strtolower($code), $k, "alias '$a' of $code equals the code of {$codes[$k]}");
            }
            if (isset($names[$k])) {
                $this->assertSame($code, $names[$k], "alias '$a' of $code equals the name of {$names[$k]}");
            }
        }
    }

    public function test_every_expansion_test_is_complete_and_formulas_parse(): void
    {
        $d = self::data();
        $cats = $d['masters']['categories'];
        $engine = new FormulaEngine;
        foreach ($d['exp'] as $t) {
            $c = $t['code'];
            $this->assertLessThanOrEqual(30, strlen($c), "code too long: $c");
            $this->assertArrayHasKey($t['cat'], $cats, "$c: unknown category {$t['cat']}");
            $this->assertNotEmpty($t['sample'], "$c: no sample type");
            $this->assertArrayHasKey($t['sample'], $d['masters']['sample_types'], "$c: unknown sample {$t['sample']}");
            $this->assertNotEmpty($t['cont'], "$c: no container");
            $this->assertArrayHasKey($t['cont'], $d['masters']['containers'], "$c: unknown container {$t['cont']}");
            $this->assertNotSame('RAD', $cats[$t['cat']][0], "$c: radiology is a separate step");
            $leaves = self::leaves($t['params']);
            $this->assertNotEmpty($leaves, "$c: no parameter");
            $pc = [];
            foreach ($leaves as $p) {
                $this->assertLessThanOrEqual(30, strlen($p['code']), "{$p['code']} too long");
                $this->assertArrayNotHasKey(mb_strtolower($p['code']), $pc, "$c: duplicate parameter code {$p['code']}");
                $pc[mb_strtolower($p['code'])] = true;
            }
            foreach ($leaves as $p) {
                if ($p['type'] === 'numeric' || $p['type'] === 'formula') {
                    if (! in_array($p['code'], self::UNITLESS, true)) {
                        $this->assertNotEmpty($p['unit'], "$c/{$p['code']}: numeric parameter without a unit");
                    }
                }
                if ($p['type'] === 'formula') {
                    foreach ($engine->placeholders($p['formula']) as $ref) {
                        $this->assertArrayHasKey(mb_strtolower($ref), $pc, "$c/{$p['code']}: formula references unknown sibling [$ref]");
                        $this->assertNotSame(mb_strtolower($p['code']), mb_strtolower($ref));
                    }
                    $engine->validate($p['formula']);
                }
                if ($p['type'] === 'option') {
                    $this->assertNotEmpty($p['options'], "$c/{$p['code']}: option parameter without options");
                }
            }
        }
    }

    public function test_send_outs_flagged_and_packages_only_contain_existing_tests(): void
    {
        $d = self::data();
        $codes = array_map(fn ($t) => mb_strtolower($t['code']), array_merge($d['main'], $d['exp']));
        $pk = array_merge($d['old_packages'], $d['packages']);
        $seen = [];
        foreach ($d['packages'] as [$code, $name, $desc, $tests]) {
            $this->assertArrayNotHasKey(mb_strtolower($code), $seen, "duplicate package $code");
            $seen[mb_strtolower($code)] = true;
            $this->assertNotEmpty($tests);
            $this->assertSame(count($tests), count(array_unique($tests)), "$code repeats a test");
            foreach ($tests as $tc) {
                $this->assertContains(mb_strtolower($tc), $codes, "package $code references unknown test $tc");
            }
        }
        $this->assertCount(count($pk), array_unique(array_map(fn ($p) => mb_strtolower($p[0]), $pk)), 'package codes must be unique across main and expansion');

        foreach ($d['exp'] as $t) {
            if (in_array($t['cat'], ['MOL-GEN', 'MOL-NIPT', 'TOX-CONF', 'TOX-HM', 'CHEM-TDM'], true) && $t['cat'] !== 'TOX-CONF') {
                $this->assertTrue((bool) ($t['out'] ?? false), "{$t['code']} should be a send-out");
            }
        }
    }

    public function test_gap_rows_outside_radiology_and_verify_names_are_resolved_in_the_csv(): void
    {
        $gap = $this->csv(base_path('docs/research/full-gap-list.csv'));
        $res = $this->csv(base_path('docs/research/full-gap-resolution.csv'));
        $resolved = [];
        foreach ($res as $r) {
            $this->assertNotSame('', trim($r['outcome']), 'blank outcome: '.json_encode($r));
            $resolved[$r['set'].'|'.$r['source_key']] = $r;
        }
        $n = 0;
        foreach ($gap as $r) {
            if (str_starts_with($r['proposed category'], 'RAD')) {
                continue;
            }
            $n++;
            $this->assertArrayHasKey('gap|'.$r['proposed code'], $resolved, 'gap row not resolved: '.$r['proposed code']);
        }
        $this->assertSame(327, $n);
        $verify = $this->csv(base_path('docs/research/full-gap-verify.csv'));
        $this->assertCount(139, $verify);
        $this->assertSame(139, count(array_filter($res, fn ($r) => $r['set'] === 'verify')));
        // every code the resolution names exists
        $d = self::data();
        $codes = array_map('mb_strtolower', array_column(array_merge($d['main'], $d['exp'], NarrativeTemplateSeeder::radiologyData()['tests']), 'code'));
        $pcodes = array_map('mb_strtolower', array_column(array_merge($d['old_packages'], $d['packages']), 0));
        // the research CSV is history: codes the data audit retired, merged or renamed (Catalog/expansion/retired.php) are still legitimate names in it
        $audit = require database_path('seeders/Catalog/expansion/retired.php');
        $codes = array_merge($codes, array_map('mb_strtolower', [...array_keys($audit['tests']), ...array_values($audit['test_code_renames'])]));
        $pcodes = array_merge($pcodes, array_map('mb_strtolower', [...array_keys($audit['packages']), ...array_values($audit['package_code_renames'])]));
        foreach ($res as $r) {
            foreach (array_filter(array_map('trim', explode(';', $r['our_codes']))) as $c) {
                $this->assertTrue(in_array(mb_strtolower($c), $codes, true) || in_array(mb_strtolower($c), $pcodes, true), "resolution names unknown code $c ({$r['source_key']})");
            }
        }
    }

    /** @return array<int,array<string,string>> */
    private function csv(string $file): array
    {
        $h = fopen($file, 'r');
        $head = fgetcsv($h, 0, ',', '"', '');
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if ($r === [null]) {
                continue;
            }
            $rows[] = array_combine($head, array_pad($r, count($head), ''));
        }
        fclose($h);

        return $rows;
    }

    // ---------------------------------------------------------------- database

    public function test_seeds_every_expansion_test_with_complete_master_data_and_counts_per_department(): void
    {
        $company = $this->seeded();
        $d = self::data();
        $codes = array_column($d['exp'], 'code');

        $reference = array_change_key_case(require database_path('seeders/Catalog/prices.php'), CASE_LOWER);
        $rows = DB::table('tests')->where('company_id', $company)->whereIn('code', $codes)->get();
        $this->assertCount(count($codes), $rows);
        foreach ($rows as $t) {
            $this->assertNotNull($t->department_id, $t->code);
            $this->assertNotNull($t->category_id, $t->code);
            $this->assertNotNull($t->sample_type_id, $t->code);
            $this->assertNotNull($t->container_id, $t->code);
            // reference prices exist only where database/seeders/Catalog/prices.php has one; the rest stay unpriced (Missing prices screen)
            $this->assertEquals($reference[strtolower($t->code)] ?? 0, $t->base_price, "{$t->code} price must match the reference list or be unpriced");
        }
        $expected = [];
        foreach ($d['exp'] as $t) {
            $dept = $d['masters']['categories'][$t['cat']][0];
            $expected[$dept] = ($expected[$dept] ?? 0) + 1;
        }
        $actual = DB::table('tests as t')->join('departments as dp', 'dp.id', '=', 't.department_id')->where('t.company_id', $company)->whereIn('t.code', $codes)
            ->selectRaw('dp.code, count(*) n')->groupBy('dp.code')->pluck('n', 'code')->map(fn ($n) => (int) $n)->all();
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertArrayNotHasKey('RAD', $expected);

        // new categories, sample types and containers exist
        foreach (['IMM-NEURO', 'IMM-FUN', 'ENDO-DYN', 'CHEM-TDM', 'TOX-CONF', 'TOX-HM', 'MOL-GEN', 'MOL-NIPT', 'MICRO-ENV'] as $c) {
            $this->assertTrue(DB::table('test_categories')->where('company_id', $company)->where('code', $c)->exists(), $c);
        }
        foreach (['HAIR', 'GLV', 'STONE', 'WATER'] as $s) {
            $this->assertTrue(DB::table('sample_types')->where('company_id', $company)->where('code', $s)->exists(), $s);
        }
        // numeric parameters carry a unit; SI pairs exist for the new glucose / cortisol / insulin analytes
        $this->assertSame(0, DB::table('test_parameters as p')->join('tests as t', 't.id', '=', 'p.test_id')->where('p.company_id', $company)->whereIn('t.code', $codes)
            ->where('p.result_type', 'numeric')->whereNull('p.unit_id')->whereNotIn('p.code', self::UNITLESS)->whereNull('p.deleted_at')->count());
        foreach (['GS', 'CORTMN', 'FL-GLU', 'CSF-GLU', 'OGI-I0'] as $a) {
            $this->assertTrue(DB::table('unit_conversions')->where('company_id', $company)->where('analyte_code', $a)->exists(), "no SI conversion for $a");
        }
        // packages created
        foreach ($d['packages'] as $p) {
            $pkg = DB::table('packages')->where('company_id', $company)->where('code', $p[0])->first();
            $this->assertNotNull($pkg, $p[0]);
            $this->assertEquals(0, $pkg->price);
            $this->assertSame(count($p[3]), DB::table('package_items')->where('package_id', $pkg->id)->count(), $p[0]);
        }
    }

    public function test_catalog_sanity_checks_pass_for_the_whole_seeded_catalog(): void
    {
        $company = $this->seeded();
        $q = fn (string $sql) => (int) DB::selectOne($sql, [$company])->n;

        $this->assertSame(0, $q('SELECT count(*) n FROM (SELECT lower(a.alias) FROM test_aliases a JOIN tests t ON t.id=a.test_id AND t.deleted_at IS NULL WHERE a.company_id=? GROUP BY 1 HAVING count(DISTINCT a.test_id) > 1) x'));
        $this->assertSame(0, $q('SELECT count(*) n FROM test_aliases a JOIN tests t2 ON t2.company_id=a.company_id AND lower(t2.code)=lower(a.alias) AND t2.id<>a.test_id AND t2.deleted_at IS NULL WHERE a.company_id=?'));
        $this->assertSame(0, $q('SELECT count(*) n FROM test_aliases a JOIN tests t2 ON t2.company_id=a.company_id AND lower(t2.name)=lower(a.alias) AND t2.id<>a.test_id AND t2.deleted_at IS NULL WHERE a.company_id=?'));
        $this->assertSame(0, $q('SELECT count(*) n FROM (SELECT lower(name) FROM tests WHERE company_id=? AND deleted_at IS NULL GROUP BY 1 HAVING count(*)>1) x'));
        $this->assertSame(0, $q("SELECT count(*) n FROM test_parameters p WHERE p.company_id=? AND p.result_type='option' AND p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM parameter_options o WHERE o.parameter_id=p.id)"));
        $this->assertSame(0, $q('SELECT count(*) n FROM packages p WHERE p.company_id=? AND p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM package_items i WHERE i.package_id=p.id)'));
        $this->assertSame(0, $q("SELECT count(*) n FROM (SELECT pi.package_id, lower(tp.code), t.applicable_sex FROM package_items pi JOIN tests t ON t.id=pi.test_id JOIN test_parameters tp ON tp.test_id=t.id AND tp.kind='parameter' AND tp.deleted_at IS NULL WHERE pi.company_id=? GROUP BY 1,2,3 HAVING count(*)>1) x"));
        $this->assertSame(0, $q("SELECT count(*) n FROM reference_ranges WHERE company_id=? AND deleted_at IS NULL AND (condition IS DISTINCT FROM 'needs_review' OR verified_from_primary_source)"));
        $this->assertSame(0, $q("SELECT count(*) n FROM tests t WHERE t.company_id=? AND t.deleted_at IS NULL AND t.kind = 'lab' AND NOT EXISTS (SELECT 1 FROM test_parameters p WHERE p.test_id=t.id AND p.kind='parameter')"));
    }

    public function test_range_provenance_of_expansion_tests_is_honest(): void
    {
        $company = $this->seeded();
        $codes = array_column(self::data()['exp'], 'code');
        $ranges = DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->where('r.company_id', $company)->whereIn('t.code', $codes)->whereNull('r.deleted_at')->get(['t.code as tcode', 'r.*']);
        $this->assertGreaterThan(200, $ranges->count());
        foreach ($ranges as $r) {
            $this->assertContains($r->source_type, RangeProvenance::TYPES);
            $this->assertFalse((bool) $r->verified_from_primary_source);
            $this->assertSame('needs_review', $r->condition);
            // text-only "per manufacturer insert" ranges never carry a number and are never presented as textbook values
            if (str_starts_with((string) $r->text_range, 'Per manufacturer') || str_starts_with((string) $r->text_range, 'Per protocol') || str_starts_with((string) $r->text_range, 'Per assay')) {
                $this->assertSame('manufacturer_insert_required', $r->source_type, $r->tcode);
                $this->assertNull($r->low, $r->tcode);
                $this->assertNull($r->high, $r->tcode);
            }
        }
        // WHO limits are tagged who, and only for the semen / water tests. WATARS now ships the WHO 10 ug/L guideline value from sourced_ranges_e.php (cited, needs_review, never verified), so it is tagged who too
        $who = $ranges->where('source_type', 'who')->pluck('tcode')->unique()->sort()->values()->all();
        $this->assertSame(['SLPC', 'WATARS', 'WATCULT'], $who);
        // therapeutic drug monitoring, toxicology confirmation and heavy metals carry no invented numbers (CADMIUM is excluded: it ships a cited, needs_review decision limit from sourced_ranges_e.php)
        foreach ($ranges->filter(fn ($r) => in_array($r->tcode, ['EVEROLIM', 'FLECAINI', 'LAMOTRIG', 'LEVETIR', 'SIROLIM', 'CYCLOC2', 'MANGANESE', 'FLUORIDE', 'UQ-COC', 'BQ-MEOH'], true)) as $r) {
            $this->assertNull($r->low);
            $this->assertNull($r->high);
            $this->assertNull($r->critical_low);
            $this->assertNull($r->critical_high);
        }
    }

    public function test_database_formulas_evaluate(): void
    {
        $company = $this->seeded();
        $engine = new FormulaEngine;
        $f = DB::table('test_parameters')->where('company_id', $company)->where('result_type', 'formula')->whereNull('deleted_at')->get(['code', 'formula', 'test_id']);
        $this->assertGreaterThan(30, $f->count());
        foreach ($f as $p) {
            $engine->validate($p->formula);
        }
        $get = fn (string $code) => DB::table('test_parameters')->where('company_id', $company)->where('code', $code)->value('formula');
        $this->assertEquals(9.6, round($engine->evaluate($get('CCA-R'), ['cca-ca' => 8.0, 'cca-alb' => 2.0]), 2));
        $this->assertEquals(0.82, round($engine->evaluate($get('LT-LR'), ['lt-fl' => 164, 'lt-sl' => 200]), 2));
        $this->assertEquals(15.0, $engine->evaluate($get('ACTHST-PK'), ['acthst-0' => 2, 'acthst-30' => 15, 'acthst-60' => 9]));
        $this->assertNull($engine->evaluate($get('BUNCR-R'), ['bcr-bun' => 14, 'bcr-cre' => '']));
        $this->assertEquals(0.5, round($engine->evaluate($get('FSE-R'), ['fse-una' => 20, 'fse-scr' => 1.0, 'fse-sna' => 140, 'fse-ucr' => 28.57]), 2));
    }

    public function test_seeding_twice_and_refreshing_are_idempotent(): void
    {
        $company = $this->seeded();
        $counts = fn () => [
            'tests' => DB::table('tests')->where('company_id', $company)->count(),
            'params' => DB::table('test_parameters')->where('company_id', $company)->count(),
            'aliases' => DB::table('test_aliases')->where('company_id', $company)->count(),
            'ranges' => DB::table('reference_ranges')->where('company_id', $company)->whereNull('deleted_at')->count(),
            'packages' => DB::table('packages')->where('company_id', $company)->count(),
            'items' => DB::table('package_items')->where('company_id', $company)->count(),
            'units' => DB::table('units')->where('company_id', $company)->count(),
            'conv' => DB::table('unit_conversions')->where('company_id', $company)->count(),
        ];
        $before = $counts();

        $second = (new TestCatalogSeeder)->seedCompany($company);
        $this->assertSame($before, $counts());
        $this->assertArrayNotHasKey('tests', $second);
        $this->assertArrayNotHasKey('aliases', $second);

        $refresh = (new TestCatalogSeeder)->seedCompany($company, refresh: true);
        $this->assertSame($before, $counts());
        $this->assertArrayNotHasKey('tests', $refresh);
        $this->assertArrayNotHasKey('ranges_inserted', $refresh);

        // lab edits survive: a typed price and a renamed test are never overwritten by the create-if-missing seed
        $id = DB::table('tests')->where('company_id', $company)->where('code', 'BNP')->value('id');
        DB::table('tests')->where('id', $id)->update(['base_price' => 4321]);
        (new TestCatalogSeeder)->seedCompany($company);
        $this->assertEquals(4321, DB::table('tests')->where('id', $id)->value('base_price'));
    }

    public function test_refresh_removes_the_unsafe_aliases_from_an_already_seeded_company(): void
    {
        $company = $this->seeded();
        // simulate a database seeded before the safety fix
        foreach ([['PROBNP', 'BNP'], ['HBVQ', 'HBV PCR'], ['HCVQ', 'HCV PCR'], ['QUANTI', 'IGRA']] as [$code, $alias]) {
            $id = DB::table('tests')->where('company_id', $company)->where('code', $code)->value('id');
            $this->assertFalse(DB::table('test_aliases')->where('test_id', $id)->whereRaw('lower(alias)=?', [mb_strtolower($alias)])->exists(), "$code still has alias $alias on a fresh seed");
            DB::table('test_aliases')->insert(['id' => (string) Str::uuid7(), 'company_id' => $company, 'test_id' => $id, 'alias' => $alias]);
        }
        $out = (new TestCatalogSeeder)->seedCompany($company, refresh: true);
        $this->assertSame(4, $out['aliases_removed']);
        $this->assertSame(0, DB::table('test_aliases')->where('company_id', $company)->whereIn(DB::raw('lower(alias)'), ['bnp', 'hbv pcr', 'hcv pcr', 'igra'])->count());
    }

    public function test_tenant_isolation_each_company_gets_its_own_rows(): void
    {
        $a = $this->seeded('Alpha');
        $codes = array_column(self::data()['exp'], 'code');
        $b = $this->createLab('Beta')['company']->id;

        $this->assertSame(0, DB::table('tests')->where('company_id', $b)->count());
        $this->assertSame(0, DB::table('test_aliases')->where('company_id', $b)->count());

        (new TestCatalogSeeder)->seedCompany($b);
        $this->assertSame(count($codes), DB::table('tests')->where('company_id', $b)->whereIn('code', $codes)->count());
        $this->assertSame(DB::table('tests')->where('company_id', $a)->count(), DB::table('tests')->where('company_id', $b)->count());

        // nothing is shared: no row of B points at a master or test of A
        $this->assertSame(0, DB::table('tests as t')->join('test_categories as c', 'c.id', '=', 't.category_id')->where('t.company_id', $b)->whereColumn('c.company_id', '<>', 't.company_id')->count());
        $this->assertSame(0, DB::table('test_aliases as al')->join('tests as t', 't.id', '=', 'al.test_id')->whereColumn('t.company_id', '<>', 'al.company_id')->count());
        $this->assertSame(0, DB::table('package_items as pi')->join('tests as t', 't.id', '=', 'pi.test_id')->whereColumn('t.company_id', '<>', 'pi.company_id')->count());
        $ids = DB::table('tests')->where('company_id', $a)->pluck('id')->all();
        $this->assertSame(0, DB::table('tests')->where('company_id', $b)->whereIn('id', $ids)->count());
        // a lab edit in A never leaks into B
        DB::table('tests')->where('company_id', $a)->where('code', 'BNP')->update(['name' => 'Renamed in A']);
        $this->assertSame('BNP (B-type Natriuretic Peptide)', DB::table('tests')->where('company_id', $b)->where('code', 'BNP')->value('name'));
    }

    // ---------------------------------------------------------------- patient-safety fixes

    public function test_bnp_and_nt_probnp_are_separate_assays_with_no_shared_alias(): void
    {
        $company = $this->seeded();
        $t = fn (string $c) => DB::table('tests')->where('company_id', $company)->where('code', $c)->first();
        $this->assertNotNull($t('BNP'));
        $this->assertNotSame($t('BNP')->id, $t('PROBNP')->id);
        $this->assertSame('EDTA', DB::table('containers')->where('id', $t('BNP')->container_id)->value('code'));
        $aliases = fn (string $c) => DB::table('test_aliases')->where('test_id', $t($c)->id)->pluck('alias')->map(fn ($a) => mb_strtolower($a))->all();
        $this->assertNotContains('bnp', $aliases('PROBNP'));
        $this->assertNotContains('nt-probnp', $aliases('BNP'));
        $this->assertNotContains('nt pro bnp', $aliases('BNP'));
        $this->assertContains('plasma bnp', $aliases('BNP'));
    }

    public function test_rapid_card_and_lab_immunoassay_versions_stay_separate_with_the_method_named(): void
    {
        $company = $this->seeded();
        $m = fn (string $c) => DB::table('tests as t')->leftJoin('methods as m', 'm.id', '=', 't.method_id')->where('t.company_id', $company)->where('t.code', $c)->value('m.name');
        foreach ([['HBSAG', 'HBSAGC'], ['ANTIHCV', 'ANTIHCVC'], ['HIV', 'HIVC']] as [$rapid, $lab]) {
            $this->assertNotNull(DB::table('tests')->where('company_id', $company)->where('code', $rapid)->first());
            $this->assertNotNull(DB::table('tests')->where('company_id', $company)->where('code', $lab)->first());
            $this->assertStringContainsStringIgnoringCase('immunochromatography', (string) $m($rapid));
            $this->assertMatchesRegularExpression('/CLIA|ELISA/', (string) $m($lab).' '.DB::table('tests')->where('company_id', $company)->where('code', $lab)->value('name'));
        }
        // PCR: qualitative and quantitative are explicit in the name and the method, and the bare alias is gone
        foreach (['HBVQ' => 'Quantitative', 'HBVQL' => 'Qualitative', 'HCVQ' => 'Quantitative', 'HCVQL' => 'Qualitative', 'HIVQ' => 'Quantitative', 'HIVQL' => 'Qualitative'] as $code => $word) {
            $name = DB::table('tests')->where('company_id', $company)->where('code', $code)->value('name');
            $this->assertStringContainsString($word, $name, $code);
            $this->assertStringContainsStringIgnoringCase(strtolower($word), (string) $m($code), $code);
        }
        $this->assertSame(0, DB::table('test_aliases')->where('company_id', $company)->whereIn(DB::raw('lower(alias)'), ['hbv pcr', 'hcv pcr', 'hepatitis b pcr'])->count());
        // clinical review 2 (S1): a bare 'NAT' request is ambiguous (qualitative vs viral load), so no test carries a NAT alias
        $this->assertSame(0, DB::table('test_aliases')->where('company_id', $company)->whereIn(DB::raw('lower(alias)'), ['hbv nat', 'hcv nat', 'hiv nat'])->count());
    }

    public function test_tspot_is_never_aliased_with_quantiferon(): void
    {
        $company = $this->seeded();
        $ts = DB::table('tests')->where('company_id', $company)->where('code', 'TSPOTTB')->first();
        $qf = DB::table('tests')->where('company_id', $company)->where('code', 'QUANTI')->first();
        $this->assertNotNull($ts);
        $this->assertNotSame($ts->id, $qf->id);
        $this->assertNotSame($ts->container_id, $qf->container_id);
        foreach ([[$ts->id, ['quantiferon', 'qft', 'igra', 'tb gold']], [$qf->id, ['t-spot', 'tspot', 'elispot', 't spot', 'igra']]] as [$id, $banned]) {
            $have = DB::table('test_aliases')->where('test_id', $id)->pluck('alias')->map(fn ($a) => mb_strtolower($a))->all();
            foreach ($banned as $b) {
                foreach ($have as $h) {
                    $this->assertStringNotContainsString($b, $h, "alias '$h' mixes the two IGRA assays");
                }
            }
        }
    }

    public function test_partially_covered_assays_and_dynamic_tests_exist(): void
    {
        $company = $this->seeded();
        foreach (['BRUIGG', 'BRUIGM', 'LEPTOG', 'MYCOIGG', 'HDVIGM', 'CYCLOC2', 'UQ-COC', 'CORTMN', 'DSTLOW', 'DSTHIGH', 'ACTHST', 'GHSTIM', 'GHSUPP', 'INSTIME', 'GTT100', 'SAAG', 'LIGHT', 'CSF-GLU', 'CSF-PRO', 'FL-LDH', 'FL-ALB', 'FL-GLU', 'FL-PRO', 'CSF-CC', 'ADA-PL', 'ADA-CSF', 'UC-COC', 'HR-DOA', 'GL-POISON'] as $code) {
            $this->assertTrue(DB::table('tests')->where('company_id', $company)->where('code', $code)->exists(), $code);
        }
        // SAAG and the timed tests are calculated with the existing [CODE] syntax
        $this->assertSame('[SA-SA]-[SA-FA]', DB::table('test_parameters')->where('company_id', $company)->where('code', 'SA-G')->value('formula'));
        $this->assertSame('max([ACTHST-0],[ACTHST-30],[ACTHST-60])', DB::table('test_parameters')->where('company_id', $company)->where('code', 'ACTHST-PK')->value('formula'));
        // send-outs
        $out = DB::table('tests')->where('company_id', $company)->whereIn('code', ['WES', 'NIPTSTD', 'CYCLOC2', 'EVEROLIM', 'HR-DOA'])->pluck('is_outsourced', 'code')->map(fn ($v) => (bool) $v)->all();
        ksort($out);
        $this->assertSame(['CYCLOC2' => true, 'EVEROLIM' => true, 'HR-DOA' => true, 'NIPTSTD' => true, 'WES' => true], $out);
    }
}
