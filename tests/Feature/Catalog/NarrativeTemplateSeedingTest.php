<?php

namespace Tests\Feature\Catalog;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\Test;
use Database\Seeders\Narrative\NarrativeTemplateSeeder;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class NarrativeTemplateSeedingTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private function seeded(string $name = 'Seed Lab'): string
    {
        $lab = $this->createLab($name);
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);

        return $lab['company']->id;
    }

    private function rows(string $table, string $company): int
    {
        return DB::table($table)->where('company_id', $company)->count();
    }

    public function test_catalog_seed_creates_ready_templates_for_every_modality(): void
    {
        $company = $this->seeded();
        $defs = NarrativeTemplateSeeder::definitions();

        $this->assertSame(count($defs), $this->rows('narrative_templates', $company));
        $by = DB::table('narrative_templates')->where('company_id', $company)->selectRaw('modality, count(*) n')->groupBy('modality')->pluck('n', 'modality')->all();
        foreach (['ultrasound', 'doppler', 'xray', 'ecg', 'echo', 'histopathology', 'cytology', 'other'] as $modality) {
            $this->assertGreaterThan(0, $by[$modality] ?? 0, "no template for {$modality}");
        }
        $this->assertSame(14, $by['ultrasound']);

        // every named template of the brief exists
        $codes = DB::table('narrative_templates')->where('company_id', $company)->pluck('code')->all();
        foreach (['USG-ABD', 'USG-PELVIS-F', 'USG-KUB', 'USG-OB1', 'USG-OB2', 'USG-OB3', 'USG-THY', 'USG-BRE', 'USG-SCR', 'DOP-VEN-LL', 'XR-CHEST', 'XR-SPINE', 'XR-LIMB', 'XR-ABD', 'ECG-12', 'ECHO-TTE',
            'HP-BIOPSY', 'HP-RESECTION', 'CY-FNAC', 'CY-PAP', 'HM-PBF', 'HM-BMA', 'MB-CS-URINE', 'MB-CS'] as $c) {
            $this->assertContains($c, $codes);
        }
    }

    public function test_every_template_is_well_formed_review_flagged_versioned_and_linked(): void
    {
        $company = $this->seeded();

        foreach (DB::table('narrative_templates')->where('company_id', $company)->get() as $t) {
            $this->assertSame('needs_review', $t->review_status, $t->code);
            $this->assertSame(1, (int) $t->version, $t->code);
            $this->assertSame('en', $t->language);
            $this->assertNotNull($t->seed_hash);
            $this->assertStringStartsWith(NarrativeTemplateSeeder::REVIEW_PREFIX, $t->description);
            $sections = DB::table('narrative_template_sections')->where('template_id', $t->id)->orderBy('sort_order')->get();
            $this->assertGreaterThanOrEqual(3, $sections->count(), $t->code);
            $this->assertSame($sections->count(), $sections->pluck('key')->unique()->count(), "{$t->code} duplicate keys");
            $this->assertGreaterThan(0, DB::table('tests')->where('narrative_template_id', $t->id)->count(), "{$t->code} is linked to no test");
            foreach ($sections as $s) {
                if ($s->field_type === 'select') {
                    $this->assertTrue($s->default_text === null || in_array($s->default_text, json_decode($s->options, true), true), "{$t->code}.{$s->key} default not an option");
                }
                $this->assertNull($s->normal_low, 'no numeric normal limits are seeded');
            }
            if (in_array($t->modality, ['ultrasound', 'doppler', 'xray', 'ecg', 'echo'], true)) {
                $this->assertNotEmpty($t->recommendation_default, $t->code);
            }
        }
    }

    /** owner decision + clinical review B1-B7: default text is a proposal, never a result, and required / diagnostic fields are never prefilled */
    public function test_no_required_field_is_prefilled_and_unsafe_templates_offer_no_normal_impression(): void
    {
        $company = $this->seeded();
        $rows = DB::table('narrative_template_sections as s')->join('narrative_templates as t', 't.id', '=', 's.template_id')->where('t.company_id', $company)->get(['t.code as tcode', 's.key', 's.required', 's.default_text', 's.field_type']);
        $prefilledRequired = $rows->filter(fn ($r) => $r->required && trim((string) $r->default_text) !== '')->map(fn ($r) => "{$r->tcode}.{$r->key}")->all();
        $this->assertSame([], $prefilledRequired, 'a required field must be chosen / written by the reporter');

        $impression = fn (string $code) => DB::table('narrative_templates')->where('company_id', $company)->where('code', $code)->value('impression_default');
        foreach (['ECG-12', 'HM-PBF', 'CY-PAP', 'MB-CS-URINE', 'MB-CS', 'MB-CS-BLOOD', 'UR-STOOL-OP', 'USG-OB1', 'USG-OB2', 'USG-OB3', 'DOP-OB'] as $code) {
            $this->assertNull($impression($code), "{$code} must not offer a normal impression");
        }
        // an imaging template keeps its normal impression only as the text of the logged "Insert normal impression" action
        $this->assertNotEmpty($impression('USG-ABD'));

        $sec = fn (string $tpl, string $key) => $rows->first(fn ($r) => $r->tcode === $tpl && $r->key === $key);
        // each of these must be explicitly chosen / confirmed: required, no default
        foreach ([['ECG-12', 'rhythm'], ['ECG-12', 'axis'], ['ECG-12', 'st_t'], ['ECG-12', 'rate'], ['ECG-12', 'qtc'], ['CY-PAP', 'adequacy'], ['CY-PAP', 'category'], ['CY-PAP', 'interpretation'], ['MB-CS-URINE', 'culture'],
            ['UR-STOOL-OP', 'concentration'], ['HM-PBF', 'parasites'], ['HM-PBF', 'rbc'], ['HM-PBF', 'wbc'], ['HM-PBF', 'platelets'], ['USG-OB1', 'cardiac'], ['USG-OB1', 'presentation'], ['USG-OB1', 'number'], ['USG-OB2', 'cardiac'], ['USG-OB3', 'cardiac'],
            ['USG-OB3', 'afi'], ['DOP-OB', 'ua_flow']] as [$tpl, $key]) {
            $r = $sec($tpl, $key);
            $this->assertNotNull($r, "{$tpl}.{$key} missing");
            $this->assertTrue((bool) $r->required, "{$tpl}.{$key} must be required");
            $this->assertNull($r->default_text, "{$tpl}.{$key} must have no default");
        }
        // obstetric templates never prefill viability or a singleton pregnancy
        foreach ($rows->filter(fn ($r) => str_starts_with($r->tcode, 'USG-OB') || $r->tcode === 'DOP-OB') as $r) {
            $this->assertDoesNotMatchRegularExpression('/single live|cardiac activity is present|fetal cardiac activity and|forward end-diastolic|single fetus|three-vessel/i', (string) $r->default_text, "{$r->tcode}.{$r->key}");
        }
        // PBF / Pap / culture / O&P never prefill a negative
        foreach ($rows->filter(fn ($r) => in_array($r->tcode, ['HM-PBF', 'CY-PAP', 'MB-CS-URINE', 'UR-STOOL-OP'], true) && $r->key !== 'comment') as $r) { // the O&P comment is a caution, not a result
            $this->assertNull($r->default_text, "{$r->tcode}.{$r->key} must not prefill a negative result");
        }
    }

    public function test_radiology_tests_exist_and_free_text_catalog_tests_are_linked(): void
    {
        $company = $this->seeded();
        $rad = DB::table('departments')->where('company_id', $company)->where('code', 'RAD')->value('id');

        $this->assertNotNull($rad);
        $this->assertSame(count(NarrativeTemplateSeeder::radiologyData()['tests']), DB::table('tests')->where('company_id', $company)->where('department_id', $rad)->where('kind', 'imaging')->count());
        foreach (['USG-ABD', 'USG-KUB', 'USG-OB1', 'XR-CHEST', 'ECG', 'ECHO', 'DOP-VEN-LL'] as $code) {
            $this->assertNotNull(DB::table('tests')->where('company_id', $company)->where('code', $code)->whereNotNull('narrative_template_id')->first(), $code);
        }
        foreach (['PBF', 'BMA', 'BX-SMALL', 'FNAC', 'PAP', 'CS-URINE', 'CS-BLOOD', 'HCVGT'] as $code) {
            $t = DB::table('tests')->where('company_id', $company)->where('code', $code)->first();
            $this->assertSame('narrative', $t->kind, $code);
            $this->assertNotNull($t->narrative_template_id, $code);
        }
        // numeric analyte tests are untouched
        $this->assertSame('lab', DB::table('tests')->where('company_id', $company)->where('code', 'CBC')->value('kind'));
        $this->assertNull(DB::table('tests')->where('company_id', $company)->where('code', 'CBC')->value('narrative_template_id'));
    }

    public function test_second_run_creates_nothing_and_never_overwrites_lab_edits(): void
    {
        $company = $this->seeded();
        $tpl = NarrativeTemplateSeeder::definitions()[0];
        $row = DB::table('narrative_templates')->where('company_id', $company)->where('code', $tpl['code'])->first();
        DB::table('narrative_template_sections')->where('template_id', $row->id)->where('key', 'liver')->update(['default_text' => 'LAB WORDING']);
        DB::table('narrative_templates')->where('id', $row->id)->update(['name' => 'Lab renamed', 'review_status' => 'reviewed', 'seed_hash' => str_repeat('b', 64)]); // stale seed: a newer definition exists, but the lab edited this one
        $before = [$this->rows('narrative_templates', $company), $this->rows('narrative_template_sections', $company), $this->rows('tests', $company)];

        (new TestCatalogSeeder)->seedCompany($company);
        $stats = (new TestCatalogSeeder)->seedCompany($company, refresh: true);

        $this->assertSame($before, [$this->rows('narrative_templates', $company), $this->rows('narrative_template_sections', $company), $this->rows('tests', $company)]);
        $this->assertSame('LAB WORDING', DB::table('narrative_template_sections')->where('template_id', $row->id)->where('key', 'liver')->value('default_text'));
        $this->assertSame('Lab renamed', DB::table('narrative_templates')->where('id', $row->id)->value('name'));
        $this->assertSame(1, $stats['narrative_templates_skipped_edited']);
        $this->assertArrayNotHasKey('narrative_templates', $stats);
    }

    public function test_refresh_replaces_only_untouched_seeded_templates_and_bumps_the_version(): void
    {
        $company = $this->seeded();
        $row = DB::table('narrative_templates')->where('company_id', $company)->where('code', 'USG-ABD')->first();
        // simulate an older seeded wording: change the live text and re-stamp the hash so it still looks untouched
        DB::table('narrative_template_sections')->where('template_id', $row->id)->where('key', 'spleen')->update(['default_text' => 'OLD SEEDED TEXT']);
        $this->restamp($row->id);

        $stats = (new TestCatalogSeeder)->seedCompany($company, refresh: true);

        $this->assertSame(1, $stats['narrative_templates_updated']);
        $this->assertNotSame('OLD SEEDED TEXT', DB::table('narrative_template_sections')->where('template_id', $row->id)->where('key', 'spleen')->value('default_text'));
        $this->assertSame(2, (int) DB::table('narrative_templates')->where('id', $row->id)->value('version'));
        $this->assertSame(0, DB::table('narrative_templates')->where('id', $row->id)->where('review_status', '<>', 'needs_review')->count());

        $again = (new TestCatalogSeeder)->seedCompany($company, refresh: true);
        $this->assertArrayNotHasKey('narrative_templates_updated', $again);
    }

    public function test_a_deleted_or_lab_owned_template_and_a_test_in_use_are_left_alone(): void
    {
        $lab = $this->bootLab('Guard Lab');
        $cid = $lab['company']->id;
        $this->asSystem(function () use ($cid, $lab) {
            // lab-owned template with a seeded code, and a soft-deleted one
            $this->ins('narrative_templates', ['company_id' => $cid, 'code' => 'USG-ABD', 'name' => 'My own abdomen', 'modality' => 'ultrasound']);
            $this->ins('narrative_templates', ['company_id' => $cid, 'code' => 'USG-THY', 'name' => 'Deleted', 'modality' => 'ultrasound', 'seed_hash' => str_repeat('a', 64), 'deleted_at' => now()]);
            // a lab test with a seeded code that already has an order line
            $dept = DB::table('departments')->where('company_id', $cid)->where('code', 'HEM')->value('id');
            $test = Test::factory()->state(['company_id' => $cid, 'department_id' => $dept])->create(['code' => 'PBF', 'name' => 'Peripheral Blood Film (PBF) Examination', 'base_price' => 100]);
            $this->ins('price_list_items', ['company_id' => $cid, 'price_list_id' => $lab['price_list_id'], 'test_id' => $test->id, 'price' => 100]);
        });
        $this->openShift($lab);
        $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($lab)->id, 'items' => [['type' => 'test', 'id' => $this->asSystem(fn () => (string) DB::table('tests')->where('company_id', $cid)->where('code', 'PBF')->value('id'))]]])->assertCreated();

        $stats = $this->asSystem(fn () => (new NarrativeTemplateSeeder)->seedCompany($cid));

        $this->assertSame(1, $stats['narrative_templates_skipped_lab_owned']);
        $this->assertSame(1, $stats['narrative_templates_skipped_deleted']);
        $this->assertSame(1, $stats['narrative_tests_skipped_in_use']);
        $this->asSystem(function () use ($cid) {
            $this->assertSame('My own abdomen', DB::table('narrative_templates')->where('company_id', $cid)->where('code', 'USG-ABD')->value('name'));
            $this->assertSame(0, DB::table('narrative_templates')->where('company_id', $cid)->where('code', 'USG-THY')->whereNull('deleted_at')->count());
            $this->assertSame('lab', DB::table('tests')->where('company_id', $cid)->where('code', 'PBF')->value('kind'));
            $this->assertNull(DB::table('tests')->where('company_id', $cid)->where('code', 'USG-ABD')->value('narrative_template_id')); // not linked to a lab-owned template
        });
    }

    public function test_companies_are_isolated(): void
    {
        $a = $this->createLab('Alpha');
        $b = $this->createLab('Beta');
        (new TestCatalogSeeder)->seedCompany($a['company']->id);

        $this->assertSame(0, $this->rows('narrative_templates', $b['company']->id));
        $this->assertSame(0, DB::table('tests')->where('company_id', $b['company']->id)->whereNotNull('narrative_template_id')->count());

        (new TestCatalogSeeder)->seedCompany($b['company']->id);
        $n = count(NarrativeTemplateSeeder::definitions());

        $this->assertSame($n, $this->rows('narrative_templates', $a['company']->id));
        $this->assertSame($n, $this->rows('narrative_templates', $b['company']->id));
        // no test points at another company's template (composite FK, checked here as data)
        $this->assertSame(0, DB::table('tests as t')->join('narrative_templates as nt', 'nt.id', '=', 't.narrative_template_id')->whereColumn('nt.company_id', '<>', 't.company_id')->count());
        $this->assertSame(0, DB::table('narrative_template_sections as s')->join('narrative_templates as nt', 'nt.id', '=', 's.template_id')->whereColumn('nt.company_id', '<>', 's.company_id')->count());

        // the tenant scope and the admin API only ever show the caller's company
        $idsA = DB::table('narrative_templates')->where('company_id', $a['company']->id)->pluck('id')->all();
        $this->assertSame($n, $this->inLab($b, fn () => NarrativeTemplate::query()->count()));
        $this->assertSame([], $this->inLab($b, fn () => NarrativeTemplate::query()->whereIn('id', $idsA)->pluck('id')->all()));
        $this->as($b['owner'])->getJson('/admin/api/catalog/narrative-templates?per_page=100')->assertOk()->assertJsonCount($n, 'data');
        $this->as($b['owner'])->getJson('/admin/api/catalog/narrative-templates/'.$idsA[0])->assertNotFound();
    }

    public function test_every_seeded_template_opens_in_the_narrative_editor_and_one_can_be_signed(): void
    {
        $lab = $this->bootLab('Editor Lab');
        $cid = $lab['company']->id;
        $this->asSystem(fn () => (new TestCatalogSeeder)->seedCompany($cid));
        $this->openShift($lab);

        // first linked test of every template goes on one order
        $firstTest = $this->asSystem(fn () => DB::table('tests')->where('company_id', $cid)->whereNotNull('narrative_template_id')->orderBy('code')->get(['id', 'code', 'narrative_template_id'])->unique('narrative_template_id')->values());
        $this->assertSame(count(NarrativeTemplateSeeder::definitions()), $firstTest->count());
        $this->asSystem(function () use ($cid, $lab, $firstTest) {
            foreach ($firstTest as $t) {
                $this->ins('price_list_items', ['company_id' => $cid, 'price_list_id' => $lab['price_list_id'], 'test_id' => $t->id, 'price' => 100]);
            }
        });
        $sexOf = $this->asSystem(fn () => DB::table('tests')->where('company_id', $cid)->pluck('applicable_sex', 'id')->all());
        $items = [];
        foreach (['male' => 'male', 'female' => 'female'] as $sex) {
            $group = $firstTest->filter(fn ($t) => ($sexOf[$t->id] === 'any' ? 'male' : $sexOf[$t->id]) === $sex)->values();
            $order = $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($lab, ['sex' => $sex])->id,
                'items' => $group->map(fn ($t) => ['type' => 'test', 'id' => $t->id])->all()])->assertCreated()->json('data.order.id');
            $items += $this->asSystem(fn () => DB::table('order_items')->where('order_id', $order)->pluck('id', 'test_id')->all());
        }

        foreach ($firstTest as $t) {
            $r = $this->as($lab['path'])->getJson('/lab/narrative/'.$items[$t->id])->assertOk()->json('report');
            $expected = $this->asSystem(fn () => DB::table('narrative_template_sections')->where('template_id', $t->narrative_template_id)->count());
            $this->assertCount($expected, $r['sections'], $t->code);
            $this->assertSame('not_started', $r['status']);
            $this->assertSame('needs_review', $r['template']['review_status']);
        }

        // sign a normal ultrasound: edit what differs, confirm the rest as normal, insert the normal impression (logged), then submit
        $rad = $this->staff($lab, 'Radiologist');
        $item = $items[$this->asSystem(fn () => (string) DB::table('tests')->where('company_id', $cid)->where('code', 'USG-ABD')->value('id'))];
        $r = $this->as($rad)->getJson("/lab/narrative/{$item}")->assertOk()->json('report');
        $this->assertNull($r['impression'], 'the impression is never prefilled');
        $this->assertNotEmpty($r['normal_impression']);
        $this->as($rad)->putJson("/lab/narrative/{$item}", ['sections' => ['rk_length' => '10.4', 'spleen' => 'Mildly enlarged.']])->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$item}/submit")->assertStatus(422)->assertJsonPath('reason', 'sections_unconfirmed');
        $this->as($rad)->postJson("/lab/narrative/{$item}/normal-impression")->assertStatus(422)->assertJsonPath('reason', 'sections_unconfirmed');
        $this->as($rad)->postJson("/lab/narrative/{$item}/confirm-all")->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$item}/normal-impression")->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$item}/submit")->assertOk()->assertJsonPath('data.status', 'entered');
        $saved = $this->asSystem(fn () => DB::table('narrative_results')->where('order_item_id', $item)->first());
        $this->assertNotNull($saved->recommendation);
        $sections = collect(json_decode($saved->sections, true))->keyBy('key');
        $this->assertSame('Mildly enlarged.', $sections['spleen']['value']);
        $this->assertStringContainsString('Normal in size', $sections['liver']['value']);
    }

    /** re-stamp seed_hash so a template whose content was changed in a test still counts as "untouched seeded content" */
    private function restamp(string $templateId): void
    {
        $seeder = new NarrativeTemplateSeeder;
        $ref = new \ReflectionClass($seeder);
        $row = DB::table('narrative_templates')->where('id', $templateId)->first();
        $sections = DB::table('narrative_template_sections')->where('template_id', $templateId)->orderBy('sort_order')->get()->map(fn ($s) => [
            'key' => $s->key, 'title' => $s->title, 'default' => $s->default_text, 'type' => $s->field_type, 'unit' => $s->unit,
            'options' => $s->options === null ? null : json_decode($s->options, true), 'required' => (bool) $s->required,
        ])->all();
        $norm = $ref->getMethod('normaliseSections');
        $fp = $ref->getMethod('fingerprint');
        $hash = $fp->invoke($seeder, $row->name, $row->modality, (string) $row->description, $row->impression_default, $row->recommendation_default, $norm->invoke($seeder, $sections));
        DB::table('narrative_templates')->where('id', $templateId)->update(['seed_hash' => $hash]);
    }
}
