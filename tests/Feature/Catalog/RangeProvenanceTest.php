<?php

namespace Tests\Feature\Catalog;

use App\Support\Lab\RangeProvenance;
use App\Support\Lab\ReferenceRangeFootnote;
use App\Support\Lab\UnitConverter;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

class RangeProvenanceTest extends AdminTestCase
{
    use RefreshDatabase;

    private function seeded(): string
    {
        $id = $this->lab['company']->id;
        (new TestCatalogSeeder)->seedCompany($id);

        return $id;
    }

    public function test_every_seeded_range_has_honest_provenance_and_none_is_verified(): void
    {
        $c = $this->seeded();
        $live = DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at');

        $this->assertGreaterThan(500, (clone $live)->count());
        $this->assertSame(0, (clone $live)->where('verified_from_primary_source', true)->count());
        $this->assertSame(0, (clone $live)->where('condition', '!=', 'needs_review')->count());
        $this->assertSame(0, (clone $live)->whereNotIn('source_type', RangeProvenance::TYPES)->count());

        $types = (clone $live)->selectRaw('source_type, count(*) n')->groupBy('source_type')->pluck('n', 'source_type')->all();
        // only the types the data files can support honestly are used at seed time: 'textbook' = a published reference with a URL citation (sourced_ranges.php)
        $this->assertEqualsCanonicalizing(['who', 'manufacturer_insert_required', 'unverified', 'textbook'], array_keys($types));

        $semen = DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->where('r.company_id', $c)->where('t.code', 'SEMEN')->whereNull('r.deleted_at')->pluck('r.source_type')->unique()->all();
        $this->assertSame(['who'], $semen);

        // ferritin: text-only rows stay manufacturer-insert; the only numbers are the WHO 2020 deficiency cut-offs
        $ferr = DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->where('r.company_id', $c)->where('t.code', 'FERR')->whereNull('r.deleted_at');
        $this->assertSame(['manufacturer_insert_required'], (clone $ferr)->whereNull('r.low')->whereNull('r.high')->pluck('r.source_type')->unique()->all());
        $this->assertSame(['who'], (clone $ferr)->whereNotNull('r.low')->pluck('r.source_type')->unique()->all());

        // method-dependent analytes: text-only manufacturer-insert rows, OR a typical interval that only ships as a needs_review textbook row
        // (>=2 agreeing public sources) carrying the method note; never verified
        foreach (['PSA', 'TROPI', 'TSH', 'AFP'] as $code) {
            $rows = DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
                ->where('r.company_id', $c)->where('t.code', $code)->whereNull('r.deleted_at')->get(['r.source_type', 'r.low', 'r.high', 'r.condition', 'r.citation', 'r.verified_from_primary_source']);
            $this->assertNotEmpty($rows, $code);
            foreach ($rows as $r) {
                $this->assertFalse((bool) $r->verified_from_primary_source, $code);
                if ($r->low === null && $r->high === null) {
                    $this->assertSame('manufacturer_insert_required', $r->source_type, $code);
                } else {
                    $this->assertSame('textbook', $r->source_type, $code);
                    $this->assertSame('needs_review', $r->condition, $code);
                    $this->assertMatchesRegularExpression('/varies by (method|manufacturer)/i', (string) $r->citation, "$code lacks the method note");
                    $this->assertStringContainsString('https://', (string) $r->citation, $code);
                }
            }
        }

        // creatinine: the adult numbers stay `unverified` (compiled references); the paediatric bands the data audit rated below 90 % are text-only manufacturer-insert rows
        $creat = DB::table('reference_ranges as r')->join('test_parameters as p', 'p.id', '=', 'r.parameter_id')->join('tests as t', 't.id', '=', 'p.test_id')
            ->where('r.company_id', $c)->where('t.code', 'CREAT')->whereNull('r.deleted_at');
        $this->assertSame(['unverified'], (clone $creat)->where(fn ($q) => $q->whereNotNull('r.low')->orWhereNotNull('r.high'))->pluck('r.source_type')->unique()->all());
        $this->assertSame(['manufacturer_insert_required'], (clone $creat)->whereNull('r.low')->whereNull('r.high')->pluck('r.source_type')->unique()->all());
    }

    public function test_citations_name_no_specific_paper_page_or_doi(): void
    {
        $c = $this->seeded();
        foreach (DB::table('reference_ranges')->where('company_id', $c)->distinct()->pluck('citation') as $cit) {
            $this->assertDoesNotMatchRegularExpression('/\b(doi|pmid|pp?\.\s*\d|page\s+\d|vol\.)/i', (string) $cit);
        }
    }

    public function test_database_refuses_verified_without_a_source_and_unknown_types(): void
    {
        $c = $this->seeded();
        $id = DB::table('reference_ranges')->where('company_id', $c)->where('source_type', 'unverified')->value('id');

        try {
            DB::table('reference_ranges')->where('id', $id)->update(['verified_from_primary_source' => true]);
            $this->fail('unverified range must not be markable verified');
        } catch (QueryException $e) {
            $this->assertStringContainsString('reference_ranges_verified_chk', $e->getMessage());
        }
    }

    public function test_database_refuses_an_unknown_source_type(): void
    {
        $c = $this->seeded();
        $id = DB::table('reference_ranges')->where('company_id', $c)->value('id');
        $this->expectException(QueryException::class);
        DB::table('reference_ranges')->where('id', $id)->update(['source_type' => 'wikipedia']);
    }

    public function test_reseed_and_refresh_are_idempotent_and_retag_unsigned_ranges_only(): void
    {
        $c = $this->seeded();
        $count = DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at')->count();
        $unitCount = DB::table('unit_conversions')->where('company_id', $c)->count();

        DB::table('reference_ranges')->where('company_id', $c)->update(['source_type' => 'unverified', 'citation' => null]);
        $stats = (new TestCatalogSeeder)->seedCompany($c, true);
        $this->assertGreaterThan(0, $stats['ranges_retagged']);
        $this->assertSame($count, DB::table('reference_ranges')->where('company_id', $c)->whereNull('deleted_at')->count());
        $this->assertSame($unitCount, DB::table('unit_conversions')->where('company_id', $c)->count());
        $this->assertGreaterThan(0, DB::table('reference_ranges')->where('company_id', $c)->where('source_type', 'who')->count());

        // a pathologist-verified range is never retagged
        $id = DB::table('reference_ranges')->where('company_id', $c)->where('source_type', 'who')->value('id');
        DB::table('reference_ranges')->where('id', $id)->update(['source_type' => 'ifcc', 'citation' => 'x', 'verified_from_primary_source' => true]);
        (new TestCatalogSeeder)->seedCompany($c, true);
        $this->assertSame('ifcc', DB::table('reference_ranges')->where('id', $id)->value('source_type'));
    }

    public function test_unit_conversions_seeded_and_applied_by_company_unit_system(): void
    {
        $c = $this->seeded();
        $conv = app(UnitConverter::class);

        $this->assertSame('conventional', $conv->systemFor($c));
        $this->assertEqualsWithDelta(100.0, $conv->display($c, 'FBS', 'mg/dL', 100)['value'], 1e-9);

        DB::table('companies')->where('id', $c)->update(['unit_system' => 'si']);
        $si = (new UnitConverter)->display($c, 'FBS', 'mg/dL', 100);
        $this->assertSame('mmol/L', $si['unit']);
        $this->assertEqualsWithDelta(5.6, $si['value'], 0.05);

        $this->assertEqualsWithDelta(48.0, (new UnitConverter)->display($c, 'HBA1C', '%', 6.5)['value'], 1.0); // IFCC 48 mmol/mol
        $this->assertSame(['value' => 12.0, 'unit' => 'U/L'], (new UnitConverter)->display($c, 'ALT', 'U/L', 12));

        // every conversion points at two different units with the right system tag
        $bad = DB::table('unit_conversions as uc')->join('units as cu', 'cu.id', '=', 'uc.conventional_unit_id')->join('units as su', 'su.id', '=', 'uc.si_unit_id')
            ->where('uc.company_id', $c)->where(fn ($q) => $q->where('cu.unit_system', '!=', 'conventional')->orWhere('su.unit_system', '!=', 'si'))->count();
        $this->assertSame(0, $bad);
        $this->assertGreaterThan(30, DB::table('unit_conversions')->where('company_id', $c)->count());
    }

    public function test_company_unit_system_check(): void
    {
        $this->expectException(QueryException::class);
        DB::table('companies')->where('id', $this->lab['company']->id)->update(['unit_system' => 'metric']);
    }

    public function test_every_conversion_row_in_the_data_file_matches_a_catalog_parameter(): void
    {
        $c = $this->seeded();
        $skipped = collect(require database_path('seeders/Catalog/unit_conversions.php'))->filter(fn ($r) => ! DB::table('unit_conversions')
            ->where('company_id', $c)->whereRaw('lower(analyte_code) = ?', [mb_strtolower($r[0])])->exists())->pluck(0)->all();
        $this->assertSame([], $skipped, 'conversion rows whose analyte/unit is not in the catalog');
    }

    public function test_range_editor_payload_carries_provenance_and_badge(): void
    {
        $c = $this->seeded();
        $pid = DB::table('test_parameters')->where('company_id', $c)->where('code', 'SM-VOL')->value('id');
        $tid = DB::table('test_parameters')->where('id', $pid)->value('test_id');
        $res = $this->as($this->owner())->getJson($this->api("catalog/tests/{$tid}"))->assertOk();
        $range = collect($res->json('data.parameters'))->firstWhere('code', 'SM-VOL')['ranges'][0];

        $this->assertSame('who', $range['source_type']);
        $this->assertSame(2021, $range['source_year']);
        $this->assertFalse($range['verified_from_primary_source']);
        $this->assertSame('WHO 2021 (not verified)', $range['source_badge']);
        $this->assertTrue($range['needs_review']);
    }

    public function test_only_a_pathologist_can_verify_and_it_needs_a_citation(): void
    {
        $c = $this->seeded();
        $rid = DB::table('reference_ranges')->where('company_id', $c)->where('source_type', 'unverified')->value('id');
        DB::table('reference_ranges')->where('id', $rid)->update(['citation' => null]);
        $body = ['source_type' => 'ifcc', 'verified_from_primary_source' => true];

        $this->as($this->owner())->patchJson($this->api("catalog/ranges/{$rid}"), $body)->assertStatus(422)->assertJsonValidationErrors('verified_from_primary_source');
        $this->as($this->owner())->patchJson($this->api("catalog/ranges/{$rid}"), $body + ['citation' => 'Checked against the manual by Dr X', 'source_year' => 2020])->assertOk()
            ->assertJsonPath('data.source_badge', 'IFCC 2020');
        $this->assertTrue((bool) DB::table('reference_ranges')->where('id', $rid)->value('verified_from_primary_source'));
    }

    public function test_footnote_lists_each_source_once_and_respects_the_setting(): void
    {
        $c = $this->seeded();
        $ids = DB::table('reference_ranges')->where('company_id', $c)->whereIn('source_type', ['who', 'unverified'])->orderBy('source_type')->limit(400)->pluck('id')->all();

        $this->assertNull(ReferenceRangeFootnote::forRanges($c, $ids));
        $text = ReferenceRangeFootnote::forRanges($c, $ids, true);
        $this->assertStringStartsWith('Reference ranges: ', $text);
        $this->assertSame(1, substr_count($text, 'Unverified'));
        $this->assertNull(ReferenceRangeFootnote::forRanges($c, [null], true));
    }

    public function test_ranges_report_command_counts_per_source_type(): void
    {
        $c = $this->seeded();
        $this->artisan('lab:ranges:report', ['company_id' => $c, '--json' => true])->assertSuccessful();
        $this->artisan('lab:ranges:report', ['company_id' => $c])->expectsOutputToContain('manufacturer_insert_required')->assertSuccessful();
    }

    private function verifiedRange(string $c): string
    {
        $id = DB::table('reference_ranges')->where('company_id', $c)->where('source_type', 'unverified')->whereNotNull('low')->value('id');
        DB::table('reference_ranges')->where('id', $id)->update(['source_type' => 'ifcc', 'citation' => 'checked', 'verified_from_primary_source' => true, 'condition' => null]);

        return $id;
    }

    public function test_changing_numbers_of_a_verified_range_through_the_api_resets_verification_and_audits_it(): void
    {
        $c = $this->seeded();
        $id = $this->verifiedRange($c);
        $low = DB::table('reference_ranges')->where('id', $id)->value('low');

        // citation-only edit keeps the stamp
        $this->as($this->owner())->patchJson($this->api("catalog/ranges/{$id}"), ['citation' => 'checked again'])->assertOk();
        $this->assertTrue((bool) DB::table('reference_ranges')->where('id', $id)->value('verified_from_primary_source'));

        // new numbers need a named source (the editor rule); even with one, the old verification stamp cannot cover them
        $this->as($this->owner())->patchJson($this->api("catalog/ranges/{$id}"), ['low' => (float) $low + 1, 'verified_from_primary_source' => true, 'sign_off' => true])->assertStatus(422)->assertJsonValidationErrors('citation');
        $this->as($this->owner())->patchJson($this->api("catalog/ranges/{$id}"), ['low' => (float) $low + 1, 'citation' => 'In-house re-check', 'verified_from_primary_source' => true, 'sign_off' => true])
            ->assertOk()->assertJsonPath('data.verified_from_primary_source', false)->assertJsonPath('data.needs_review', true);
        $row = DB::table('reference_ranges')->where('id', $id)->first();
        $this->assertFalse((bool) $row->verified_from_primary_source);
        $this->assertSame('needs_review', $row->condition);
        $this->assertGreaterThan(0, DB::table('audit_logs')->where('auditable_id', $id)->where('new_values', 'like', '%range_verification_reset%')->count());
    }

    public function test_database_trigger_resets_verification_for_direct_updates_and_unit_changes(): void
    {
        $c = $this->seeded();
        $id = $this->verifiedRange($c);
        DB::table('reference_ranges')->where('id', $id)->update(['critical_high' => 9999, 'high' => 9998]);
        $this->assertFalse((bool) DB::table('reference_ranges')->where('id', $id)->value('verified_from_primary_source'));

        $id = $this->verifiedRange($c);
        DB::table('reference_ranges')->where('id', $id)->update(['source_type' => 'who']); // provenance-only: stays verified
        $this->assertTrue((bool) DB::table('reference_ranges')->where('id', $id)->value('verified_from_primary_source'));

        $pid = DB::table('reference_ranges')->where('id', $id)->value('parameter_id');
        $other = DB::table('units')->where('company_id', $c)->where('id', '!=', DB::table('test_parameters')->where('id', $pid)->value('unit_id'))->value('id');
        DB::table('test_parameters')->where('id', $pid)->update(['unit_id' => $other]);
        $row = DB::table('reference_ranges')->where('id', $id)->first();
        $this->assertFalse((bool) $row->verified_from_primary_source);
        $this->assertSame('needs_review', $row->condition);
    }
}
