<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use App\Support\Lab\ReferenceRangeSelector;
use Database\Seeders\Narrative\NarrativeTemplateSeeder;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Resolution of the independent data audit (docs/research/data-audit.csv): the seeded catalog must agree with the CSV action of every row.
 * Owner rule: a number is stored only when it genuinely exists internationally and we are >= 90 % confident; everything else loses the number.
 */
class DataAuditResolutionTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    /** CSV ids of parameters whose code the audit renamed (collisions): old => new */
    private const RENAMED = ['CBC.PCT' => 'CBC.PLTCRIT', 'PT.PTT' => 'PT.PT-PAT'];

    private static ?array $csv = null;

    private static ?array $retired = null;

    private function seeded(): string
    {
        $lab = $this->createLab('Audit Lab');
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);

        return $lab['company']->id;
    }

    /** @return array<int,array<string,string>> */
    private static function csv(): array
    {
        if (self::$csv !== null) {
            return self::$csv;
        }
        $h = fopen(base_path('docs/research/data-audit.csv'), 'r');
        $head = fgetcsv($h, 0, ',', '"', '');
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if ($r !== [null]) {
                $rows[] = array_combine($head, array_pad($r, count($head), ''));
            }
        }

        return self::$csv = $rows;
    }

    private static function retired(): array
    {
        return self::$retired ??= require database_path('seeders/Catalog/expansion/retired.php');
    }

    /** the audit key of a live range row: TEST.PARAM.<a|m|f><age_min>-<age_max> */
    private function rangeRows(string $company): array
    {
        $out = [];
        $rows = DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->where('r.company_id', $company)->whereNull('r.deleted_at')->whereNull('p.deleted_at')->whereNull('t.deleted_at')
            ->get(['t.code as tc', 'p.code as pc', 'r.sex', 'r.age_min_days', 'r.age_max_days', 'r.low', 'r.high', 'r.critical_low', 'r.critical_high', 'r.text_range', 'r.source_type', 'r.citation', 'r.verified_from_primary_source', 'r.condition']);
        foreach ($rows as $r) {
            $out[$r->tc.'.'.$r->pc.'.'.['any' => 'a', 'male' => 'm', 'female' => 'f'][$r->sex].$r->age_min_days.'-'.($r->age_max_days ?? '')] = $r;
        }

        return $out;
    }

    /** "TEST.PARAM" keys that carry web-sourced numeric ranges (Catalog/sourced_ranges.php): covered by SourcedRangesTest, not by the audit CSV */
    private static function sourcedParams(): array
    {
        $keys = [];
        foreach (glob(database_path('seeders/Catalog/sourced_ranges*.php')) as $file) {
            $keys = array_merge($keys, array_keys((require $file)['ranges']));
        }

        return $keys;
    }

    private static function isSourcedParam(string $rowKey): bool
    {
        [$test, $param] = array_pad(explode('.', $rowKey), 3, '');

        return in_array("$test.$param", self::sourcedParams(), true);
    }

    private function mapId(string $csvId): string
    {
        foreach (self::RENAMED as $old => $new) {
            if (str_starts_with($csvId, $old.'.')) {
                return $new.substr($csvId, strlen($old));
            }
        }

        return $csvId;
    }

    private function retiredCode(string $csvId): bool
    {
        return array_key_exists(explode('.', $csvId)[0], self::retired()['tests']);
    }

    // ------------------------------------------------------------------ ranges and criticals follow the CSV action

    public function test_every_csv_range_row_is_applied_exactly(): void
    {
        $rows = $this->rangeRows($this->seeded());
        $dropped = $assay = $criticalDropped = $kept = 0;

        foreach (self::csv() as $c) {
            if ($c['type'] !== 'range' || $this->retiredCode($c['id']) || self::isSourcedParam($this->mapId($c['id']))) {
                continue;
            }
            $r = $rows[$this->mapId($c['id'])] ?? null;
            $this->assertNotNull($r, "range {$c['id']} missing from the seeded catalog");

            if (in_array($c['recommended_action'], ['drop_number', 'needs_assay_specific_text'], true)) {
                $this->assertNull($r->low, "{$c['id']} keeps a lower limit");
                $this->assertNull($r->high, "{$c['id']} keeps an upper limit");
                $this->assertNotEmpty($r->text_range, "{$c['id']} lost its number but has no honest text");
                $this->assertSame('manufacturer_insert_required', $r->source_type, $c['id']);
                $c['recommended_action'] === 'drop_number' ? $dropped++ : $assay++;
            } else {
                $kept++;
            }
        }

        foreach (self::csv() as $c) {
            if ($c['type'] !== 'critical' || $c['recommended_action'] !== 'drop_number' || $this->retiredCode($c['id'])) {
                continue;
            }
            if (self::isSourcedParam($this->mapId($c['id']))) {
                $criticalDropped++; // the sourced band ships no critical limit (SourcedRangesTest) - the CSV row is honoured by construction

                continue;
            }
            $r = $rows[$this->mapId(substr($c['id'], 0, -5))] ?? null;
            $this->assertNotNull($r, $c['id']);
            $this->assertNull($r->critical_low, "{$c['id']} keeps a critical low");
            $this->assertNull($r->critical_high, "{$c['id']} keeps a critical high");
            $criticalDropped++;
        }

        // sourced batches A-E replace audit drop_number rows with cited needs_review numbers (skipped above), so fewer drop rows remain: 209 after batch E, was >230
        $this->assertGreaterThan(200, $dropped);
        // same reason as above: 321 needs_assay_specific_text rows remain after batch E (was >330)
        $this->assertGreaterThan(310, $assay);
        $this->assertSame(177, $criticalDropped);
        $this->assertGreaterThan(580, $kept);
    }

    public function test_numbers_that_survive_are_only_those_the_audit_rated_at_least_90_percent(): void
    {
        $rows = $this->rangeRows($this->seeded());
        $keep = [];
        foreach (self::csv() as $c) {
            if ($c['type'] === 'range' && $c['recommended_action'] === 'keep') {
                $keep[$this->mapId($c['id'])] = (int) $c['confidence_pct'];
            }
        }

        $unknown = [];
        foreach ($rows as $key => $r) {
            if ($r->low === null && $r->high === null) {
                continue;
            }
            // a web-sourced range replaces the audit row of its parameter and is checked by SourcedRangesTest
            if (self::isSourcedParam($key) && stripos((string) $r->citation, 'looked up') !== false) {
                continue;
            }
            if (! isset($keep[$key])) {
                $unknown[] = $key;
            } else {
                $this->assertGreaterThanOrEqual(90, $keep[$key], "$key survives with confidence {$keep[$key]} %");
            }
        }
        $this->assertSame([], $unknown, 'a numeric range exists that the audit never rated (or rated below 90 %): '.implode(', ', array_slice($unknown, 0, 10)));
    }

    public function test_no_range_or_critical_remains_without_provenance(): void
    {
        $rows = $this->rangeRows($this->seeded());
        $this->assertNotEmpty($rows);
        foreach ($rows as $key => $r) {
            $this->assertContains($r->source_type, RangeProvenance::TYPES, $key);
            $this->assertNotEmpty($r->citation, "$key has no provenance note");
            $this->assertFalse((bool) $r->verified_from_primary_source, "$key claims primary-source verification the seed cannot support");
            $this->assertSame('needs_review', $r->condition, $key);
            $this->assertTrue($r->low !== null || $r->high !== null || trim((string) $r->text_range) !== '', "$key carries neither a number nor a text");
            // a number is never attached to a row that says the number is assay specific
            if ($r->source_type === 'manufacturer_insert_required' && ($r->text_range !== null && str_contains(strtolower($r->text_range), 'manufacturer'))) {
                $this->assertNull($r->low, $key);
                $this->assertNull($r->high, $key);
            }
        }
    }

    // ------------------------------------------------------------------ duplicates, packages, sample types

    public function test_codes_are_unique_every_package_member_exists_and_no_test_lacks_a_sample_type(): void
    {
        $c = $this->seeded();

        $this->assertSame([], DB::table('tests')->where('company_id', $c)->whereNull('deleted_at')->selectRaw('lower(code) c')->groupBy('c')->havingRaw('count(*) > 1')->pluck('c')->all());
        $this->assertSame([], DB::table('packages')->where('company_id', $c)->whereNull('deleted_at')->selectRaw('lower(code) c')->groupBy('c')->havingRaw('count(*) > 1')->pluck('c')->all());
        $this->assertSame([], DB::table('test_parameters')->where('company_id', $c)->whereNull('deleted_at')->selectRaw('test_id, lower(code) c')->groupBy('test_id', 'c')->havingRaw('count(*) > 1')->get()->all());
        // an alias never equals another test's code
        $this->assertSame([], DB::table('test_aliases as a')->join('tests as t', fn ($j) => $j->on('t.company_id', '=', 'a.company_id')->whereRaw('lower(t.code) = lower(a.alias)')->whereNull('t.deleted_at'))
            ->where('a.company_id', $c)->whereColumn('a.test_id', '<>', 't.id')->pluck('a.alias')->all());

        $members = DB::table('package_items as i')->leftJoin('tests as t', 't.id', '=', 'i.test_id')->where('i.company_id', $c)->get(['i.package_id', 't.id as tid', 't.is_active', 't.deleted_at']);
        $this->assertGreaterThan(300, $members->count());
        $this->assertSame(0, $members->filter(fn ($m) => $m->tid === null || $m->deleted_at !== null || ! $m->is_active)->count(), 'a package member is missing or retired');

        $this->assertSame([], DB::table('tests')->where('company_id', $c)->whereNull('deleted_at')->where('kind', '<>', 'imaging')->whereNull('sample_type_id')->pluck('code')->all());
        // a test that asks for fasting says how
        $this->assertSame([], DB::table('tests')->where('company_id', $c)->whereNull('deleted_at')->where('fasting_required', true)->where(fn ($q) => $q->whereNull('preparation')->orWhere('preparation', ''))->pluck('code')->all());
    }

    // ------------------------------------------------------------------ retired / merged / renamed

    public function test_retired_merged_and_renamed_items_are_not_in_the_seeded_catalog(): void
    {
        $c = $this->seeded();
        $retired = self::retired();
        foreach (array_keys($retired['tests']) as $code) {
            $this->assertFalse(DB::table('tests')->where('company_id', $c)->whereRaw('lower(code) = ?', [strtolower($code)])->exists(), "$code must not be seeded");
        }
        foreach (['DOP-SINGSH', 'USG-ANTEFE', 'LIFEGEN', 'FOODIGG', 'PROC3', 'SOD', 'LECELL', 'HAMS', 'UD-PPX', 'UD-MQL', 'TBAB'] as $code) {
            $this->assertArrayHasKey($code, $retired['tests'], "$code must be retired");
        }
        foreach ($retired['tests'] as $code => $into) {
            if ($into !== null) {
                $this->assertTrue(DB::table('tests')->where('company_id', $c)->where('code', $into)->exists(), "merge target $into of $code missing");
            }
        }
        $this->assertFalse(DB::table('tests')->where('company_id', $c)->where('code', 'RC-ETTTEST')->exists());
        $this->assertTrue(DB::table('tests')->where('company_id', $c)->where('code', 'CARD-ETT')->exists());
        $this->assertFalse(DB::table('packages')->where('company_id', $c)->whereIn('code', ['PKG-CHEM7', 'PKG-HEPB'])->exists());
        $this->assertTrue(DB::table('packages')->where('company_id', $c)->where('code', 'PKG-HEPSCR')->exists());
    }

    public function test_refresh_retires_merges_and_renames_in_place_and_never_loses_a_row(): void
    {
        $c = $this->seeded();
        $seeder = new TestCatalogSeeder;
        $cat = DB::table('test_categories')->where('company_id', $c)->where('code', 'HEM-HB')->first();

        // a company seeded BEFORE the audit: the old tests exist, one is in a package, one carries lab-typed aliases
        $legacy = function (string $code, string $name) use ($c, $cat) {
            $id = (string) Str::uuid7();
            DB::table('tests')->insert(['id' => $id, 'company_id' => $c, 'department_id' => $cat->department_id, 'category_id' => $cat->id, 'code' => $code, 'name' => $name, 'tat_hours' => 4, 'base_price' => 100, 'sort_order' => 99999]);
            DB::table('test_aliases')->insert(['id' => (string) Str::uuid7(), 'company_id' => $c, 'test_id' => $id, 'alias' => $name.' (lab alias)']);

            return $id;
        };
        $hams = $legacy('HAMS', 'Ham Test legacy');
        $dotg = $legacy('MYCODOTG', 'Mycoplasma Antibody IgG (Mycodot)');
        $pkg = DB::table('packages')->where('company_id', $c)->where('code', 'PKG-MYCOSER')->value('id');
        DB::table('package_items')->insert(['id' => (string) Str::uuid7(), 'company_id' => $c, 'package_id' => $pkg, 'test_id' => $dotg, 'sort_order' => 990]);
        $ett = DB::table('tests')->where('company_id', $c)->where('code', 'CARD-ETT')->value('id');
        DB::table('tests')->where('id', $ett)->update(['code' => 'RC-ETTTEST']);
        $plt = DB::table('test_parameters as p')->join('tests as t', 't.id', '=', 'p.test_id')->where('t.company_id', $c)->where('t.code', 'CBC')->where('p.code', 'PLTCRIT')->value('p.id');
        DB::table('test_parameters')->where('id', $plt)->update(['code' => 'PCT']);

        $hep = DB::table('packages')->where('company_id', $c)->where('code', 'PKG-HEPSCR')->value('id');
        DB::table('packages')->where('id', $hep)->update(['code' => 'PKG-HEPB']);

        $stats = $seeder->seedCompany($c, refresh: true);

        $this->assertSame($hep, DB::table('packages')->where('company_id', $c)->where('code', 'PKG-HEPSCR')->value('id'), 'package renamed in place');
        $this->assertSame(0, DB::table('packages')->where('company_id', $c)->where('code', 'PKG-HEPB')->count());

        $this->assertFalse((bool) DB::table('tests')->where('id', $hams)->value('is_active'), 'HAMS is deactivated');
        $this->assertNull(DB::table('tests')->where('id', $hams)->value('deleted_at'), 'but never deleted: orders and prices keep pointing at the row');
        $this->assertFalse((bool) DB::table('tests')->where('id', $dotg)->value('is_active'));
        $target = DB::table('tests')->where('company_id', $c)->where('code', 'MYCOIGG')->value('id');
        $this->assertTrue(DB::table('test_aliases')->where('test_id', $target)->whereRaw('lower(alias) = ?', ['mycoplasma antibody igg (mycodot)'])->exists(), 'the old name now finds the surviving test');
        $this->assertTrue(DB::table('test_aliases')->where('test_id', $target)->where('alias', 'MYCODOTG')->exists());
        $this->assertFalse(DB::table('package_items')->where('package_id', $pkg)->where('test_id', $dotg)->exists(), 'retired tests leave packages');
        $this->assertSame($ett, DB::table('tests')->where('company_id', $c)->where('code', 'CARD-ETT')->value('id'), 'renamed in place: same id, so orders follow');
        $this->assertTrue(DB::table('test_aliases')->where('test_id', $ett)->where('alias', 'RC-ETTTEST')->exists());
        $this->assertSame('PLTCRIT', DB::table('test_parameters')->where('id', $plt)->value('code'), 'parameter renamed in place: results and ranges follow');
        $this->assertSame(0, DB::table('test_parameters as p')->join('tests as t', 't.id', '=', 'p.test_id')->where('t.company_id', $c)->where('t.code', 'CBC')->where('p.code', 'PCT')->count());
        $this->assertSame(1, $stats['tests_retired'] ?? 0);
        $this->assertSame(1, $stats['tests_merged'] ?? 0);

        // a second refresh changes nothing
        $again = $seeder->seedCompany($c, refresh: true);
        foreach (['tests_retired', 'tests_merged', 'tests_code_renamed', 'parameters_renamed', 'ranges_replaced_params'] as $k) {
            $this->assertSame(0, $again[$k] ?? 0, "$k on the second refresh");
        }
    }

    // ------------------------------------------------------------------ the named audit fixes

    public function test_named_collisions_and_mislabelled_items_are_fixed(): void
    {
        $c = $this->seeded();
        $param = fn (string $test, string $code) => DB::table('test_parameters as p')->join('tests as t', 't.id', '=', 'p.test_id')->where('t.company_id', $c)->where('t.code', $test)->where('p.code', $code)->first(['p.*']);

        // PCT (plateletcrit) no longer shares a code with the procalcitonin test; PT result no longer uses the PTT code
        $this->assertNull($param('CBC', 'PCT'));
        $this->assertNotNull($param('CBC', 'PLTCRIT'));
        $this->assertNull($param('PT', 'PTT'));
        $this->assertNotNull($param('PT', 'PT-PAT'));
        $this->assertTrue(DB::table('tests')->where('company_id', $c)->where('code', 'PCT')->where('name', 'Procalcitonin')->exists());
        // a parameter code equal to ANOTHER test's code is fine only when it is the same analyte (CBC.HB / test HB); never two different analytes (PCT)
        $same = DB::table('test_parameters as p')->join('tests as t', 't.id', '=', 'p.test_id')
            ->join('tests as t2', fn ($j) => $j->on('t2.company_id', '=', 'p.company_id')->whereRaw('lower(t2.code) = lower(p.code)')->whereColumn('t2.id', '<>', 't.id')->whereNull('t2.deleted_at'))
            ->where('p.company_id', $c)->where('p.kind', 'parameter')->whereNull('p.deleted_at')->get(['t.code as tc', 'p.code as pc', 'p.name as pn', 't2.name as tn']);
        $this->assertGreaterThan(50, $same->count());
        foreach ($same as $row) {
            [$pn, $tn] = [strtolower($row->pn), strtolower($row->tn)];
            $words = fn (string $x) => array_filter(preg_split('/[^a-z0-9]+/', $x), fn ($w) => strlen($w) >= 3);
            $this->assertTrue(str_contains($tn, $pn) || str_contains($pn, $tn) || array_intersect($words($pn), $words($tn)) !== [], "parameter {$row->tc}.{$row->pc} ({$row->pn}) shares its code with a different analyte ({$row->tn})");
        }

        // troponin: assay specific text, no Abbott-only 99th percentile on a CLIA/ELFA method; BHCG weekly text and free testosterone carry no numbers
        $rows = $this->rangeRows($c);
        foreach (['TROPI.TROPI.f6570-', 'TROPI.TROPI.m6570-', 'TROPT.TROPT.f6570-', 'TROPT.TROPT.m6570-'] as $k) {
            $this->assertNull($rows[$k]->low, $k);
            $this->assertNull($rows[$k]->critical_high, $k);
            $this->assertStringContainsString('99th percentile', $rows[$k]->text_range);
            $this->assertSame('manufacturer_insert_required', $rows[$k]->source_type);
        }
        $this->assertStringNotContainsString('mIU/mL', (string) $rows['BHCG-PREG.BHCGP.f4380-']->text_range);
        $this->assertDoesNotMatchRegularExpression('/\d{3,}/', (string) $rows['BHCG-PREG.BHCGP.f4380-']->text_range);
        foreach (['FTESTO.FTESTO.f6570-', 'FTESTO.FTESTO.m6570-'] as $k) {
            $this->assertNull($rows[$k]->low);
            $this->assertNull($rows[$k]->high);
        }
        // OGTT: no 1-hour limit outside pregnancy; the pregnancy test keeps the IADPSG limits
        $this->assertNull($rows['OGTT.OG1.a0-']->high);
        $this->assertEquals(180, $rows['OGTT-GDM.GD1.f4380-']->high);

        // insulin: the modern WHO / IFCC factor
        $this->assertSame(0, DB::table('unit_conversions')->where('company_id', $c)->where('factor', 6.945)->count());
        $this->assertGreaterThan(0, DB::table('unit_conversions')->where('company_id', $c)->where('analyte_code', 'INS')->where('factor', 6.0)->count());
        $this->assertSame(0, DB::table('unit_conversions')->where('company_id', $c)->where('analyte_code', 'GAL3')->count());

        // renames / relabels
        $name = fn (string $code) => DB::table('tests')->where('company_id', $c)->where('code', $code)->value('name');
        $this->assertStringNotContainsString('Ice', $name('UD-METH'));
        $this->assertStringNotContainsString('HBV', $name('HCVRESIST'));
        $this->assertStringContainsString('Elastography', $name('USG-FIBR'));
        $this->assertStringNotContainsString('Ultrasound', $name('USG-FIBR'));
        $this->assertStringNotContainsString('PNS', $name('CT-ANGIBRA'));
        $this->assertStringNotContainsString('Tubex', $name('TUBEX'));
        $this->assertStringNotContainsString('100K', $name('CNVSEQ'));
        $this->assertSame('Comprehensive Chemistry Panel', DB::table('packages')->where('company_id', $c)->where('code', 'PKG-CHEM12')->value('name'));
        $this->assertStringNotContainsString('Free & Free/Total', $name('FPSA'));
        $this->assertTrue(DB::table('test_aliases as a')->join('tests as t', 't.id', '=', 'a.test_id')->where('t.company_id', $c)->where('t.code', 'TUBEX')->where('a.alias', 'Tubex')->exists());

        // sex restrictions of obstetric / prostate imaging
        foreach (['MRI-FETA' => 'female', 'USG-OBST3D' => 'female', 'USG-FETAWE' => 'female', 'MRI-PROS' => 'male'] as $code => $sex) {
            $this->assertSame($sex, DB::table('tests')->where('company_id', $c)->where('code', $code)->value('applicable_sex'), $code);
        }

        // missing sample / container / preparation data
        $t = fn (string $code) => DB::table('tests')->where('company_id', $c)->where('code', $code)->first();
        $this->assertNotNull($t('MANTOUX')->sample_type_id);
        $this->assertStringContainsString('5 mm', $t('MANTOUX')->preparation);
        $this->assertStringContainsString('15 mm', $t('MANTOUX')->preparation);
        $this->assertNotNull($t('BTCT')->container_id);
        $this->assertGreaterThanOrEqual(24, $t('TUBEX')->tat_hours);
        foreach (['CTX', 'CPEP', 'GH', 'LDL', 'FE', 'BSFR', 'INSR'] as $code) {
            $this->assertNotEmpty(trim((string) $t($code)->preparation), "$code asks for fasting but has no preparation text");
        }

        // MALB: inputs + calculated ratio instead of one bare number
        $malb = DB::table('test_parameters')->where('test_id', $t('MALB')->id)->where('kind', 'parameter')->orderBy('sort_order')->get(['code', 'result_type', 'formula']);
        $this->assertSame(['MALB-ALB', 'MALB-CRE', 'MALB'], $malb->pluck('code')->all());
        $this->assertSame('formula', $malb->last()->result_type);
    }

    public function test_every_survivor_of_the_audit_keeps_a_paediatric_statement_not_a_silent_adult_range(): void
    {
        // an adult-only band never answers for a child: the selector returns nothing and paediatricGap supplies the explicit text
        $adult = [(object) ['id' => 'a', 'sex' => 'male', 'age_min_days' => 6570, 'age_max_days' => null, 'low' => 13, 'high' => 17, 'text_range' => null, 'effective_from' => null, 'effective_to' => null, 'deleted_at' => null]];
        $this->assertNull(ReferenceRangeSelector::select($adult, 'male', 365 * 5));
        $gap = ReferenceRangeSelector::paediatricGap($adult, 365 * 5);
        $this->assertSame(ReferenceRangeSelector::NO_PAEDIATRIC_TEXT, $gap->text_range);
        $this->assertNull($gap->low);
        $this->assertNull($gap->id);
        $this->assertSame(ReferenceRangeSelector::NO_PAEDIATRIC_TEXT, ReferenceRangeSelector::display($gap));
        // adults and parameters without any range are untouched
        $this->assertNull(ReferenceRangeSelector::paediatricGap($adult, 365 * 30));
        $this->assertNull(ReferenceRangeSelector::paediatricGap([], 365 * 5));
        $this->assertNotNull(ReferenceRangeSelector::select($adult, 'male', 365 * 30));
    }

    // ------------------------------------------------------------------ narrative templates

    public function test_vascular_and_cardiac_templates_carry_no_canned_normal_impression_and_split_afi_dvp(): void
    {
        $defs = collect(NarrativeTemplateSeeder::definitions())->keyBy('code');
        foreach (['ECHO-TTE', 'DOP-CAR', 'DOP-VEN-LL', 'DOP-ART-LL'] as $code) {
            $this->assertNull($defs[$code]['impression'], "$code must not offer a normal impression");
        }
        $keys = collect($defs['USG-OB2']['sections'])->pluck('key');
        $this->assertTrue($keys->contains('afi'));
        $this->assertTrue($keys->contains('dvp'));
        $this->assertCount(2, collect($defs['USG-OB2']['sections'])->filter(fn ($s) => in_array($s['key'], ['afi', 'dvp'], true)));
        $this->assertTrue(collect($defs['DOP-CAR']['sections'])->pluck('key')->contains('right_stenosis'));
    }

    public function test_seeded_narrative_templates_never_prefill_an_impression_on_the_report(): void
    {
        $c = $this->seeded();
        // the impression exists only as a template proposal; no seeded result row carries one and every section default is flagged for confirmation
        $this->assertSame(0, DB::table('narrative_results')->where('company_id', $c)->whereNotNull('impression')->count());
        $withNormal = DB::table('narrative_templates')->where('company_id', $c)->whereNotNull('impression_default')->pluck('code')->all();
        $this->assertNotContains('ECHO-TTE', $withNormal);
        $this->assertNotContains('DOP-CAR', $withNormal);
        $this->assertSame(15, count($withNormal), 'the remaining normal impressions are proposals inserted only by the logged action (NarrativeReportTest)');
    }
}
