<?php

namespace Tests\Feature\Catalog;

use App\Models\Catalog\Test;
use Database\Seeders\Narrative\NarrativeTemplateSeeder;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Radiology & Imaging catalog expansion (Catalog/expansion/radiology.php + Narrative/modalities.php): data integrity, seeding, idempotency,
 * tenant isolation and the "every imaging test has a report template" rule.
 */
class RadiologyCatalogTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private const GENERIC = ['CT-GEN', 'MRI-GEN', 'FLU-GEN', 'NUC-GEN', 'MAM-GEN', 'DEXA-GEN', 'USG-GEN', 'DOP-GEN', 'CARD-FN', 'FUNC-GEN'];

    private function data(): array
    {
        return NarrativeTemplateSeeder::radiologyData();
    }

    /** test code => template code, from the template files ('tests') plus the radiology data ('tpl') */
    private function templateMap(): array
    {
        $map = [];
        foreach (NarrativeTemplateSeeder::definitions() as $d) {
            foreach ($d['tests'] as $c) {
                $map[strtolower($c)] = $d['code'];
            }
        }
        foreach ($this->data()['tests'] as $t) {
            if (isset($t['tpl'])) {
                $map[strtolower($t['code'])] = $t['tpl'];
            }
        }

        return $map;
    }

    private function seeded(string $name = 'Rad Lab'): string
    {
        $lab = $this->createLab($name);
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);

        return $lab['company']->id;
    }

    public function test_data_has_no_duplicate_codes_names_or_aliases_and_every_test_has_a_template(): void
    {
        $d = $this->data();
        $codes = $names = $aliases = [];
        $templates = array_column(NarrativeTemplateSeeder::definitions(), 'code');
        $map = $this->templateMap();

        foreach ($d['tests'] as $t) {
            $this->assertSame('imaging', $t['kind'], $t['code']);
            $this->assertArrayHasKey($t['cat'], $d['categories'], $t['code']);
            $this->assertLessThanOrEqual(30, strlen($t['code']), $t['code']);
            $this->assertNotContains(strtolower($t['code']), $codes, "duplicate code {$t['code']}");
            $this->assertNotContains(strtolower($t['name']), $names, "duplicate name {$t['name']}");
            $codes[] = strtolower($t['code']);
            $names[] = strtolower($t['name']);
            $this->assertArrayNotHasKey('price', $t);
            $this->assertArrayHasKey(strtolower($t['code']), $map, "{$t['code']} has no template");
            $this->assertContains($map[strtolower($t['code'])], $templates, "{$t['code']} -> missing template");
            $this->assertGreaterThan(0, $t['tat']);
        }
        $owners = [];
        foreach ($d['tests'] as $t) {
            $owners[strtolower($t['code'])] = strtolower($t['code']);
            $owners[strtolower($t['name'])] = strtolower($t['code']);
        }
        $lists = [];
        foreach ($d['tests'] as $t) {
            $lists[strtolower($t['code'])] = $t['alias'] ?? [];
        }
        foreach ($d['alias_add'] as $c => $list) {
            $lists[strtolower($c)] = array_merge($lists[strtolower($c)] ?? [], $list);
        }
        foreach ($lists as $owner => $list) {
            foreach ($list as $a) {
                $this->assertNotContains(strtolower($a), $aliases, "duplicate alias {$a}");
                // an alias may equal its own test's code (case only), never another test's code or name
                $this->assertContains($owners[strtolower($a)] ?? $owner, [$owner], "alias {$a} collides with another test");
                $aliases[] = strtolower($a);
            }
        }
        foreach (array_keys($d['alias_add']) as $c) {
            $this->assertContains(strtolower($c), $codes);
        }
    }

    public function test_every_gap_row_is_resolved_and_the_modality_rules_hold(): void
    {
        $d = $this->data();
        $byCode = [];
        foreach ($d['tests'] as $t) {
            $byCode[$t['code']] = $t;
        }

        // all RAD gap rows are in the resolution file and point at a real test
        $resolved = [];
        $fh = fopen(base_path('docs/research/full-gap-resolution.csv'), 'r');
        fgetcsv($fh);
        while (($r = fgetcsv($fh)) !== false) {
            $resolved[$r[0].'|'.$r[1]] = $r;
        }
        $gap = fopen(base_path('docs/research/full-gap-list.csv'), 'r');
        $head = fgetcsv($gap);
        $dept = array_search('proposed department', $head, true);
        $code = array_search('proposed code', $head, true);
        $audit = require database_path('seeders/Catalog/expansion/retired.php');
        $n = 0;
        while (($r = fgetcsv($gap)) !== false) {
            if (! str_contains($r[$dept], 'RAD')) {
                continue;
            }
            $n++;
            $this->assertArrayHasKey('gap|'.$r[$code], $resolved, $r[$code]);
            $row = $resolved['gap|'.$r[$code]];
            $this->assertContains($row[3], ['added_test', 'merged_alias'], $r[$code]);
            // the research CSV is history: a code the data audit retired, merged or renamed (Catalog/expansion/retired.php) is still a legitimate target in it
            $this->assertTrue(isset($byCode[$row[4]]) || array_key_exists($row[4], $audit['tests']) || in_array($row[4], $audit['test_code_renames'], true), "{$r[$code]} -> {$row[4]}");
        }
        $this->assertSame(261, $n);

        foreach ($d['tests'] as $t) {
            $tpl = $t['tpl'] ?? null;
            $generic = ['RAD-CT' => 'CT-GEN', 'RAD-MRI' => 'MRI-GEN', 'RAD-FLU' => 'FLU-GEN', 'RAD-NUC' => 'NUC-GEN'];
            if (isset($generic[$t['cat']])) {
                $this->assertTrue((bool) ($t['out'] ?? false), "{$t['code']} must be outsourced");
                $this->assertSame($generic[$t['cat']], $tpl, $t['code']);
            }
            if (isset($t['gap'])) {
                $this->assertNotEmpty($t['prep'] ?? '', $t['code']);
            }
            if (! isset($t['gap'])) {
                continue;
            }
            if ($t['cat'] === 'RAD-MRI') {
                $this->assertStringContainsString('pacemaker', $t['prep'], $t['code']);
                $this->assertStringContainsString('pregnan', strtolower($t['prep']), $t['code']);
            }
            if ($t['cat'] === 'RAD-CT') {
                $this->assertStringContainsString('regnan', $t['prep'], $t['code']);
            }
            if (isset($t['gap']) && in_array($t['cat'], ['RAD-CT', 'RAD-FLU', 'RAD-MAM', 'RAD-DEXA', 'RAD-NUC', 'RAD-XR'], true)) {
                $this->assertStringContainsString('regnan', $t['prep'], $t['code'].' needs a pregnancy warning');
            }
            // no numeric limits / reference values in prep or data
            $this->assertArrayNotHasKey('normal_low', $t);
        }
        $this->assertSame('MAM-GEN', $byCode['MAM-MAMMBI']['tpl']);
        $this->assertSame('DEXA-GEN', $byCode['DXA-DEXA']['tpl']);
        $this->assertSame('USG-OB2', $byCode['USG-OB2-TW']['tpl']);
    }

    public function test_generic_templates_are_conservative(): void
    {
        $defs = [];
        foreach (NarrativeTemplateSeeder::definitions() as $x) {
            $defs[$x['code']] = $x;
        }
        foreach (self::GENERIC as $c) {
            $this->assertArrayHasKey($c, $defs);
            $this->assertNull($defs[$c]['impression'], "$c must not prefill the impression");
            $this->assertNotEmpty($defs[$c]['sections']);
            foreach ($defs[$c]['sections'] as $s) {
                if ($s['type'] === 'select') {
                    $this->assertContains($s['key'], ['side', 'contrast', 'density', 'birads', 'classification', 'endpoint', 'result'], "$c select {$s['key']}");
                    $this->assertNull($s['default'], "$c.{$s['key']} select must have no default");
                }
                $this->assertFalse($s['required'] && trim((string) $s['default']) !== '', "$c.{$s['key']} required field prefilled");
                if ($s['type'] === 'measurement') {
                    $this->assertNull($s['default']);
                }
            }
        }
        $this->assertSame('ct', $defs['CT-GEN']['modality']);
        $this->assertSame('mri', $defs['MRI-GEN']['modality']);
    }

    public function test_seeding_creates_all_imaging_tests_linked_and_is_idempotent(): void
    {
        $company = $this->seeded();
        $expected = count($this->data()['tests']);
        $rad = DB::table('departments')->where('company_id', $company)->where('code', 'RAD')->value('id');
        $q = fn () => DB::table('tests')->where('company_id', $company)->where('department_id', $rad)->where('kind', 'imaging');

        $this->assertSame($expected, $q()->count());
        $this->assertSame(0, $q()->whereNull('narrative_template_id')->count(), 'imaging test without template');
        // imaging prices come only from the reference list (database/seeders/Catalog/prices.php); everything else stays unpriced
        $reference = array_change_key_case(require database_path('seeders/Catalog/prices.php'), CASE_LOWER);
        $this->assertSame([], $q()->where('base_price', '<>', 0)->pluck('code')->reject(fn ($c) => isset($reference[mb_strtolower($c)]))->all());
        $this->assertSame([], $q()->where('base_price', 0)->pluck('code')->filter(fn ($c) => isset($reference[mb_strtolower($c)]))->all());
        $this->assertSame(0, $q()->whereNull('preparation')->whereNotIn('code', ['USG-OB2', 'USG-OB3', 'USG-THY', 'USG-BRE', 'USG-SCR', 'DOP-VEN-LL', 'DOP-ART-LL', 'DOP-CAR', 'DOP-OB'])->count());
        foreach (['XR-ABD', 'XR-KUB', 'XR-PELVIS', 'XR-CHEST', 'XR-LSPINE'] as $c) {
            $this->assertStringContainsString('regnan', DB::table('tests')->where('company_id', $company)->where('code', $c)->value('preparation'), $c);
        }
        foreach (['CT', 'MRI', 'FLU', 'NUC', 'MAM', 'DEXA'] as $cat) {
            $this->assertGreaterThan(0, DB::table('test_categories')->where('company_id', $company)->where('code', 'RAD-'.$cat)->count(), $cat);
        }
        $this->assertSame(0, $q()->whereIn('category_id', DB::table('test_categories')->where('company_id', $company)->whereIn('code', ['RAD-CT', 'RAD-MRI', 'RAD-FLU', 'RAD-NUC'])->pluck('id'))->where('is_outsourced', false)->count());
        $this->assertSame(0, $q()->whereIn('category_id', DB::table('test_categories')->where('company_id', $company)->whereIn('code', ['RAD-US', 'RAD-XR', 'RAD-MAM', 'RAD-DEXA'])->pluck('id'))->where('is_outsourced', true)->count());

        // CT and MRI studies share ONE template each
        foreach (['RAD-CT' => 'CT-GEN', 'RAD-MRI' => 'MRI-GEN'] as $cat => $tpl) {
            $ids = DB::table('tests')->where('company_id', $company)->whereIn('category_id', DB::table('test_categories')->where('company_id', $company)->where('code', $cat)->pluck('id'))->pluck('narrative_template_id')->unique();
            $this->assertCount(1, $ids);
            $this->assertSame($tpl, DB::table('narrative_templates')->where('id', $ids->first())->value('code'));
        }

        // aliases: unique per company, none equals another test's code or name
        $dupes = DB::table('test_aliases')->where('company_id', $company)->selectRaw('lower(alias) a, count(*) n')->groupBy('a')->havingRaw('count(*) > 1')->count();
        $this->assertSame(0, $dupes);
        $clash = DB::table('test_aliases as a')->join('tests as t', fn ($j) => $j->on('t.company_id', '=', 'a.company_id')->where(fn ($w) => $w->whereRaw('lower(t.code) = lower(a.alias)')->orWhereRaw('lower(t.name) = lower(a.alias)')))
            ->where('a.company_id', $company)->whereColumn('t.id', '<>', 'a.test_id')->whereNull('t.deleted_at')->count();
        $this->assertSame(0, $clash);
        $this->assertSame(0, DB::table('tests')->where('company_id', $company)->whereNull('deleted_at')->selectRaw('lower(code) c')->groupByRaw('lower(code)')->havingRaw('count(*) > 1')->get()->count());

        // second run, and a --refresh run, create nothing
        $counts = fn () => [DB::table('tests')->where('company_id', $company)->count(), DB::table('test_aliases')->where('company_id', $company)->count(),
            DB::table('narrative_templates')->where('company_id', $company)->count(), DB::table('test_categories')->where('company_id', $company)->count()];
        $before = $counts();
        (new TestCatalogSeeder)->seedCompany($company);
        $this->assertSame($before, $counts());
        (new TestCatalogSeeder)->seedCompany($company, true);
        $this->assertSame($before, $counts());
        $this->assertSame(0, DB::table('narrative_templates')->where('company_id', $company)->where('review_status', '<>', 'needs_review')->count());
    }

    public function test_companies_are_isolated_for_radiology_tests(): void
    {
        $a = $this->createLab('Rad Alpha');
        $b = $this->createLab('Rad Beta');
        (new TestCatalogSeeder)->seedCompany($a['company']->id);

        $this->assertSame(0, DB::table('tests')->where('company_id', $b['company']->id)->where('kind', 'imaging')->count());
        $this->assertSame(0, DB::table('test_categories')->where('company_id', $b['company']->id)->where('code', 'like', 'RAD-%')->count());

        (new TestCatalogSeeder)->seedCompany($b['company']->id);
        $n = count($this->data()['tests']);
        foreach ([$a, $b] as $lab) {
            $this->assertSame($n, DB::table('tests')->where('company_id', $lab['company']->id)->where('kind', 'imaging')->count());
        }
        // no imaging test points at another company's template or category
        $this->assertSame(0, DB::table('tests as t')->join('narrative_templates as nt', 'nt.id', '=', 't.narrative_template_id')->whereColumn('nt.company_id', '<>', 't.company_id')->count());
        $this->assertSame(0, DB::table('tests as t')->join('test_categories as c', 'c.id', '=', 't.category_id')->whereColumn('c.company_id', '<>', 't.company_id')->count());
        $this->assertSame(0, DB::table('test_aliases as al')->join('tests as t', 't.id', '=', 'al.test_id')->whereColumn('al.company_id', '<>', 't.company_id')->count());
        // the tenant scope only shows the caller's tests
        $ids = DB::table('tests')->where('company_id', $a['company']->id)->where('kind', 'imaging')->pluck('id')->all();
        $this->assertSame([], $this->inLab($b, fn () => Test::query()->whereIn('id', $ids)->pluck('id')->all()));
    }
}
