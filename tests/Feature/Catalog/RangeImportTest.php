<?php

namespace Tests\Feature\Catalog;

use App\Services\Catalog\RangeCoverage;
use App\Support\Rbac\PermissionCatalog;
use Database\Seeders\TestCatalogSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Admin\AdminTestCase;

class RangeImportTest extends AdminTestCase
{
    private const COLS = ['test_code', 'parameter_code', 'sex', 'age_from', 'age_to', 'age_unit', 'low', 'high', 'unit', 'text_range', 'critical_low', 'critical_high', 'source_name', 'source_note', 'verified_by', 'verified_date'];

    /** @param  list<array<string, string>>  $rows */
    private function csv(array $rows, ?array $cols = null): string
    {
        $cols ??= self::COLS;
        $out = fopen('php://memory', 'w+');
        fputcsv($out, $cols);
        foreach ($rows as $r) {
            fputcsv($out, array_map(fn ($c) => $r[$c] ?? '', $cols));
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** a child band for TC (no range at all yet) unless overridden */
    private function row(array $o = []): array
    {
        return $o + ['test_code' => 'LIP', 'parameter_code' => 'TC', 'sex' => 'A', 'age_from' => '0', 'age_to' => '', 'age_unit' => 'y', 'low' => '100', 'high' => '200', 'unit' => 'mg/dL', 'source_name' => 'In-house verified'];
    }

    private function upload($user, string $csv, bool $dry = true, string $url = '/admin/api/catalog/ranges/import')
    {
        return $this->as($user)->post($url, ['file' => UploadedFile::fake()->createWithContent('ranges.csv', $csv), 'dry_run' => $dry ? '1' : '0']);
    }

    private function live(string $paramKey = 'tc')
    {
        return DB::table('reference_ranges')->where('parameter_id', $this->lab['params'][$paramKey])->whereNull('deleted_at');
    }

    private function grant(string $permission, $user): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->lab['company']->id);
        $user->givePermissionTo($permission);
        $registrar->setPermissionsTeamId(null);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ins('test_parameters', ['company_id' => $this->lab['company']->id, 'test_id' => $this->lab['glu']->id, 'kind' => 'parameter', 'code' => 'OPT', 'name' => 'Option param', 'result_type' => 'option', 'sort_order' => 9]);
    }

    // ---- happy path, dry run, audit, idempotency ------------------------------------------------------------------------------------

    public function test_dry_run_changes_nothing_and_the_apply_saves_with_the_declared_source_and_audits(): void
    {
        $csv = $this->csv([
            $this->row(['source_name' => 'Tietz 7th ed. table X', 'source_note' => 'adult']),
            $this->row(['parameter_code' => 'HDL', 'sex' => 'M', 'low' => '40', 'high' => '60', 'critical_low' => '10', 'source_name' => 'In-house verified', 'verified_by' => 'Dr A. Khan', 'verified_date' => '2026-12-01']),
            $this->row(['parameter_code' => 'HDL', 'sex' => 'F', 'low' => '50', 'high' => '70', 'source_name' => 'Reagent insert Roche HDL-C 4th gen']),
        ]);

        $dry = $this->upload($this->owner(), $csv)->assertOk()->json('data');
        $this->assertTrue($dry['ok']);
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(3, $dry['summary']['created']);
        $this->assertSame(0, $this->live('tc')->count());
        $this->assertSame(0, $this->live('hdl')->count());
        $this->assertSame(0, DB::table('audit_logs')->whereRaw("new_values->>'action' = 'ranges_imported'")->count());

        $r = $this->upload($this->owner(), $csv, false)->assertOk()->json('data');
        $this->assertSame(3, $r['summary']['created']);

        $tc = $this->live('tc')->first();
        $this->assertSame('textbook', $tc->source_type);
        $this->assertStringContainsString('Tietz 7th ed. table X', $tc->citation);
        $this->assertFalse((bool) $tc->verified_from_primary_source);
        $this->assertSame('needs_review', $tc->condition);
        $this->assertEquals(100, $tc->low);
        $this->assertSame(0, (int) $tc->age_min_days);
        $this->assertNull($tc->age_max_days);

        $hdlM = $this->live('hdl')->where('sex', 'male')->first();
        $this->assertSame('lab_defined', $hdlM->source_type);
        $this->assertTrue((bool) $hdlM->verified_from_primary_source, 'the lab declared verified_by + verified_date and the importer may approve');
        $this->assertNull($hdlM->condition);
        $this->assertSame($this->owner()->id, $hdlM->reviewed_by);
        $this->assertStringContainsString('Verified by Dr A. Khan on 2026-12-01', $hdlM->citation);
        $this->assertEquals(10, $hdlM->critical_low);

        $hdlF = $this->live('hdl')->where('sex', 'female')->first();
        $this->assertSame('lab_defined', $hdlF->source_type);
        $this->assertFalse((bool) $hdlF->verified_from_primary_source);

        $this->assertSame(1, DB::table('audit_logs')->whereRaw("new_values->>'action' = 'ranges_imported'")->where('user_id', $this->owner()->id)->count());
        $this->assertSame(3, DB::table('audit_logs')->where('event', 'created')->whereIn('auditable_id', [$tc->id, $hdlM->id, $hdlF->id])->count(), 'every range row is audited');
        $this->assertSame(3, DB::table('audit_logs')->whereIn('auditable_id', [$tc->id, $hdlM->id, $hdlF->id])->where('user_id', $this->owner()->id)->count());
    }

    public function test_reimporting_the_same_file_changes_nothing(): void
    {
        $csv = $this->csv([$this->row(), $this->row(['parameter_code' => 'HDL', 'low' => '40', 'high' => '60'])]);
        $this->upload($this->owner(), $csv, false)->assertOk();
        $ids = DB::table('reference_ranges')->whereIn('parameter_id', [$this->lab['params']['tc'], $this->lab['params']['hdl']])->orderBy('id')->pluck('updated_at', 'id')->all();
        $audits = DB::table('audit_logs')->count();

        $again = $this->upload($this->owner(), $csv, false)->assertOk()->json('data.summary');
        $this->assertSame(0, $again['created'] + $again['replaced']);
        $this->assertSame(2, $again['unchanged']);
        $this->assertSame($ids, DB::table('reference_ranges')->whereIn('parameter_id', [$this->lab['params']['tc'], $this->lab['params']['hdl']])->orderBy('id')->pluck('updated_at', 'id')->all());
        $this->assertSame($audits, DB::table('audit_logs')->count(), 'a no-op import writes no audit noise');
    }

    public function test_a_band_holding_only_a_text_placeholder_is_replaced_in_place(): void
    {
        $id = $this->ins('reference_ranges', ['company_id' => $this->lab['company']->id, 'parameter_id' => $this->lab['params']['hb'], 'sex' => 'any', 'age_min_days' => 0, 'age_max_days' => 6570,
            'text_range' => 'No validated paediatric reference range: refer to age-specific source', 'source_type' => 'manufacturer_insert_required', 'citation' => 'Assay-specific placeholder', 'condition' => 'needs_review']);

        $row = $this->row(['test_code' => 'HB', 'parameter_code' => 'HB', 'age_to' => '18', 'low' => '11', 'high' => '14', 'unit' => 'g/dL', 'source_name' => 'WHO 2011 haemoglobin thresholds']);
        $res = $this->upload($this->owner(), $this->csv([$row]), false)->assertOk()->json('data.summary');
        $this->assertSame(1, $res['replaced']);

        $r = DB::table('reference_ranges')->where('id', $id)->first();
        $this->assertNull($r->deleted_at);
        $this->assertEquals(11, $r->low);
        $this->assertNull($r->text_range, 'the "no range" text is gone');
        $this->assertSame('who', $r->source_type);
        $this->assertSame(2011, (int) $r->source_year);
        $this->assertSame(1, DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['hb'])->where('sex', 'any')->count());
    }

    public function test_si_values_are_converted_through_the_stored_conversion_and_noted(): void
    {
        $cid = $this->lab['company']->id;
        $mmol = $this->ins('units', ['company_id' => $cid, 'code' => 'mmol/L', 'name' => 'mmol/L']);
        $mg = DB::table('units')->where('company_id', $cid)->where('code', 'mg/dL')->value('id');
        $this->ins('unit_conversions', ['company_id' => $cid, 'analyte_code' => 'TC', 'conventional_unit_id' => $mg, 'si_unit_id' => $mmol, 'factor' => 0.02586, 'offset_value' => 0]);

        $res = $this->upload($this->owner(), $this->csv([$this->row(['low' => '3.1', 'high' => '5.17', 'unit' => 'mmol/L'])]), false)->assertOk()->json('data');
        $this->assertSame(1, $res['summary']['created']);
        $this->assertSame(1, $res['summary']['warnings']);
        $tc = $this->live('tc')->first();
        $this->assertEqualsWithDelta(119.88, (float) $tc->low, 0.05);
        $this->assertEqualsWithDelta(199.92, (float) $tc->high, 0.05);
    }

    public function test_empty_template_rows_are_skipped_and_extra_template_columns_are_ignored(): void
    {
        $cols = ['department', 'test_code', 'test_name', 'parameter_code', 'name', ...array_slice(self::COLS, 2), 'current_range'];
        $filled = $this->row() + ['department' => 'Biochemistry', 'test_name' => 'Lipid Profile', 'name' => 'Total Cholesterol', 'current_range' => '(no range yet)'];
        $blank = ['test_code' => 'LIP', 'parameter_code' => 'HDL', 'sex' => 'A', 'age_from' => '0', 'age_unit' => 'y', 'unit' => 'mg/dL', 'current_range' => '(no range yet)'];
        $res = $this->upload($this->owner(), $this->csv([$filled, $blank], $cols), false)->assertOk()->json('data.summary');
        $this->assertSame(['rows' => 2, 'created' => 1, 'skipped_blank' => 1], array_intersect_key($res, array_flip(['rows', 'created', 'skipped_blank'])));
        $this->assertSame(0, $this->live('hdl')->count());
    }

    // ---- validation -------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array<string, string>, 1: string}> */
    public static function badRows(): array
    {
        return [
            'source missing' => [['source_name' => ''], 'source_name is required'],
            'unknown test' => [['test_code' => 'NOPE'], 'No active parameter'],
            'unknown parameter' => [['parameter_code' => 'NOPE'], 'No active parameter'],
            'low above high' => [['low' => '300', 'high' => '200'], 'high limit must not be below'],
            'unit mismatch' => [['unit' => 'furlongs'], 'does not match the parameter unit'],
            'unit missing' => [['unit' => ''], 'unit is required'],
            'age window inverted' => [['age_from' => '10', 'age_to' => '5'], 'age_to must be greater'],
            'age window empty' => [['age_from' => '5', 'age_to' => '5'], 'age_to must be greater'],
            'bad age unit' => [['age_from' => '1', 'age_unit' => 'q'], 'age_unit must be'],
            'age unit missing' => [['age_from' => '1', 'age_unit' => ''], 'age_unit must be'],
            'fractional days' => [['age_from' => '0.4', 'age_unit' => 'd'], 'whole number of days'],
            'bad sex' => [['sex' => 'X'], 'sex must be'],
            'not a number' => [['low' => '<5'], 'plain number'],
            'decimal comma' => [['low' => '1,5'], 'plain number'],
            'critical above low' => [['critical_low' => '150'], 'critical low must not be above'],
            'critical below high' => [['critical_high' => '150'], 'critical high must not be below'],
            'critical only' => [['low' => '', 'high' => '', 'critical_low' => '5'], 'Enter a low or a high'],
            'verified_by without date' => [['verified_by' => 'Dr A'], 'go together'],
            'verified date wrong format' => [['verified_by' => 'Dr A', 'verified_date' => '01/12/2026'], 'YYYY-MM-DD'],
            'verified date in the future' => [['verified_by' => 'Dr A', 'verified_date' => '2999-01-01'], 'cannot be in the future'],
            'numbers for an option parameter' => [['test_code' => 'GLU', 'parameter_code' => 'OPT', 'unit' => ''], 'not numeric'],
        ];
    }

    #[DataProvider('badRows')]
    public function test_each_validation_failure_is_reported_on_its_row_and_nothing_is_saved(array $override, string $expected): void
    {
        $csv = $this->csv([$this->row(['parameter_code' => 'HDL', 'low' => '40', 'high' => '60']), $this->row($override)]);

        $dry = $this->upload($this->owner(), $csv)->assertOk()->json('data');
        $this->assertFalse($dry['ok']);
        $bad = collect($dry['rows'])->firstWhere('line', 3);
        $this->assertSame('error', $bad['status']);
        $this->assertStringContainsString($expected, implode(' | ', $bad['errors']));
        $this->assertSame('created', collect($dry['rows'])->firstWhere('line', 2)['status'], 'the good row is still reported as fine');

        $apply = $this->upload($this->owner(), $csv, false)->assertStatus(422);
        $this->assertSame(0, $this->live('hdl')->count(), 'all or nothing: the good row was not saved either');
        $this->assertSame(0, $this->live('tc')->count());
        $this->assertSame(0, DB::table('audit_logs')->whereRaw("new_values->>'action' = 'ranges_imported'")->count());
        $this->assertSame(1, $apply->json('context.summary.errors'));
    }

    public function test_file_level_problems_are_refused_with_a_message(): void
    {
        $this->upload($this->owner(), '')->assertStatus(422);
        $this->upload($this->owner(), "test_code,low\nLIP,5\n")->assertStatus(422)->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'Missing column'));
        $this->upload($this->owner(), $this->csv([$this->row()], ['test_code', 'parameter_code', 'low', 'high']))->assertStatus(422);
        $this->as($this->owner())->post('/admin/api/catalog/ranges/import', ['dry_run' => '1'])->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_overlapping_a_numeric_band_is_refused_and_a_different_number_in_the_same_band_is_too(): void
    {
        $this->ins('reference_ranges', ['company_id' => $this->lab['company']->id, 'parameter_id' => $this->lab['params']['tc'], 'sex' => 'any', 'age_min_days' => 0, 'age_max_days' => 3650, 'low' => 100, 'high' => 200, 'source_type' => 'lab_defined', 'citation' => 'x']);

        $partial = $this->upload($this->owner(), $this->csv([$this->row(['age_from' => '5', 'age_to' => ''])]))->json('data.rows.0');
        $this->assertSame('error', $partial['status']);
        $this->assertStringContainsString('Overlaps an existing', $partial['errors'][0]);

        $same = $this->upload($this->owner(), $this->csv([$this->row(['age_to' => '10', 'low' => '90'])]))->json('data.rows.0');
        $this->assertSame('error', $same['status']);
        $this->assertStringContainsString('already has a numeric range', $same['errors'][0]);

        $identical = $this->upload($this->owner(), $this->csv([$this->row(['age_to' => '10'])]))->json('data.rows.0');
        $this->assertSame('unchanged', $identical['status']);

        // a different sex does not collide, and neither does the band after it
        $ok = $this->upload($this->owner(), $this->csv([$this->row(['sex' => 'M', 'age_from' => '2']), $this->row(['age_from' => '10'])]))->json('data');
        $this->assertTrue($ok['ok']);
        $this->assertSame(1, $this->live('tc')->count(), 'dry run saved nothing');
    }

    public function test_two_rows_of_one_file_may_not_overlap_each_other(): void
    {
        $res = $this->upload($this->owner(), $this->csv([$this->row(['age_to' => '10']), $this->row(['age_from' => '5', 'age_to' => '20', 'low' => '90'])]))->json('data');
        $this->assertFalse($res['ok']);
        $this->assertSame('created', $res['rows'][0]['status']);
        $this->assertStringContainsString('Overlaps an existing', $res['rows'][1]['errors'][0]);
    }

    public function test_verified_stamp_needs_results_approve_otherwise_the_range_goes_to_review(): void
    {
        $clerk = $this->staff($this->lab, 'Receptionist');
        $this->grant('catalog.ranges_import', $clerk);

        $csv = $this->csv([$this->row(['verified_by' => 'Dr A', 'verified_date' => '2026-12-01'])]);
        $res = $this->upload($clerk, $csv, false)->assertOk()->json('data');
        $this->assertSame(1, $res['summary']['created']);
        $this->assertSame(1, $res['summary']['warnings']);
        $r = $this->live('tc')->first();
        $this->assertFalse((bool) $r->verified_from_primary_source);
        $this->assertSame('needs_review', $r->condition);
        $this->assertStringNotContainsString('Verified by', $r->citation);
    }

    // ---- tenancy and permission -------------------------------------------------------------------------------------------------------

    public function test_another_company_cannot_touch_these_parameters_and_sees_none_of_the_data(): void
    {
        $other = $this->bootLab('Other Lab');
        $csv = $this->csv([$this->row()]);

        $res = $this->upload($other['owner'], $csv)->assertOk()->json('data');
        // the other lab has its own LIP/TC from the same fixture: the row resolves there, never to this company's parameter
        $this->upload($other['owner'], $csv, false)->assertOk();
        $this->assertSame(0, $this->live('tc')->count(), 'company A untouched');
        $this->assertSame(1, DB::table('reference_ranges')->where('parameter_id', $other['params']['tc'])->count());
        $this->assertSame($other['company']->id, DB::table('reference_ranges')->where('parameter_id', $other['params']['tc'])->value('company_id'));
        $this->assertSame($other['company']->id, DB::table('audit_logs')->whereRaw("new_values->>'action' = 'ranges_imported'")->value('company_id'));

        // a code that exists only in company A is unknown to company B
        $this->ins('tests', ['company_id' => $this->lab['company']->id, 'department_id' => $this->lab['bio']->id, 'code' => 'ONLYA', 'name' => 'Only A']);
        $tid = DB::table('tests')->where('code', 'ONLYA')->value('id');
        $this->ins('test_parameters', ['company_id' => $this->lab['company']->id, 'test_id' => $tid, 'kind' => 'parameter', 'code' => 'ONLYA', 'name' => 'Only A', 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => 1]);
        $row = $this->upload($other['owner'], $this->csv([$this->row(['test_code' => 'ONLYA', 'parameter_code' => 'ONLYA', 'unit' => ''])]))->json('data.rows.0');
        $this->assertSame('error', $row['status']);
        $this->assertStringContainsString('No active parameter', $row['errors'][0]);

        // template, export and coverage show only the caller's own catalog
        $tpl = $this->as($other['owner'])->get('/admin/api/catalog/ranges/template')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('ONLYA', $tpl);
        $exp = $this->as($other['owner'])->get('/admin/api/catalog/ranges/export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('ONLYA', $exp);
        $this->assertSame(
            DB::table('test_parameters')->where('company_id', $other['company']->id)->where('kind', 'parameter')->whereIn('result_type', ['numeric', 'formula'])->count(),
            $this->as($other['owner'])->getJson('/admin/api/catalog/ranges/coverage')->json('data.parameters'),
        );
    }

    public function test_only_roles_holding_the_permission_may_use_any_of_it(): void
    {
        $csv = $this->csv([$this->row()]);
        foreach (['reception', 'tech', 'path'] as $who) {
            $u = $this->lab[$who];
            $this->upload($u, $csv)->assertForbidden();
            $this->upload($u, $csv, false)->assertForbidden();
            $this->as($u)->get('/admin/api/catalog/ranges/template')->assertForbidden();
            $this->as($u)->get('/admin/api/catalog/ranges/export')->assertForbidden();
            $this->as($u)->getJson('/admin/api/catalog/ranges/coverage')->assertForbidden();
            $this->as($u)->withHeaders(['Accept' => 'text/html'])->get('/catalog/ranges/import')->assertForbidden();
        }
        $this->assertSame(0, $this->live('tc')->count());

        foreach (['owner', 'manager'] as $who) {
            $this->upload($this->lab[$who], $csv)->assertOk();
            $this->as($this->lab[$who])->get('/admin/api/catalog/ranges/template')->assertOk();
            $this->as($this->lab[$who])->withHeaders(['Accept' => 'text/html'])->get('/catalog/ranges/import')->assertOk()->assertInertia(fn ($p) => $p->component('Admin/Catalog/RangeImport')->has('coverage.percent'));
        }
        $this->assertContains('catalog.ranges_import', PermissionCatalog::defaultRoles()['Owner']);
        $this->assertContains('catalog.ranges_import', PermissionCatalog::defaultRoles()['Branch Manager']);
        $this->assertNotContains('catalog.ranges_import', PermissionCatalog::defaultRoles()['Receptionist']);
    }

    // ---- template, export, coverage ---------------------------------------------------------------------------------------------------

    private function parse(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $h = fopen('php://memory', 'w+');
        fwrite($h, $csv);
        rewind($h);
        $head = fgetcsv($h);
        $rows = [];
        while (($r = fgetcsv($h)) !== false) {
            $rows[] = array_combine($head, $r);
        }

        return [$head, $rows];
    }

    public function test_template_has_one_empty_row_per_open_band_sorted_by_department_then_test(): void
    {
        (new TestCatalogSeeder)->seedCompany($this->lab['company']->id);
        $cid = $this->lab['company']->id;

        $csv = $this->as($this->owner())->get('/admin/api/catalog/ranges/template')->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $csv->headers->get('Content-Disposition'));
        [$head, $rows] = $this->parse($csv->streamedContent());

        $this->assertSame(RangeCoverage::TEMPLATE_HEADER, $head);
        $numeric = "tp.company_id = '{$cid}' AND tp.deleted_at IS NULL AND tp.kind = 'parameter' AND tp.is_active AND tp.result_type IN ('numeric','formula') AND t.deleted_at IS NULL AND t.is_active";
        $textBands = (int) DB::scalar("SELECT count(*) FROM reference_ranges rr JOIN test_parameters tp ON tp.id = rr.parameter_id JOIN tests t ON t.id = tp.test_id WHERE rr.deleted_at IS NULL AND rr.low IS NULL AND rr.high IS NULL AND {$numeric}");
        $bare = (int) DB::scalar("SELECT count(*) FROM test_parameters tp JOIN tests t ON t.id = tp.test_id WHERE {$numeric} AND NOT EXISTS (SELECT 1 FROM reference_ranges rr WHERE rr.parameter_id = tp.id AND rr.deleted_at IS NULL)");
        $paediatric = (int) DB::scalar("SELECT count(*) FROM reference_ranges rr JOIN test_parameters tp ON tp.id = rr.parameter_id JOIN tests t ON t.id = tp.test_id WHERE rr.deleted_at IS NULL AND rr.low IS NULL AND rr.high IS NULL AND rr.text_range LIKE 'No validated paediatric%' AND {$numeric}");
        $assay = (int) DB::scalar("SELECT count(*) FROM reference_ranges rr JOIN test_parameters tp ON tp.id = rr.parameter_id JOIN tests t ON t.id = tp.test_id WHERE rr.deleted_at IS NULL AND rr.low IS NULL AND rr.high IS NULL AND rr.text_range LIKE 'Assay/method specific%' AND {$numeric}");

        $this->assertGreaterThan(0, $paediatric, 'the seeded catalog carries paediatric "no range" rows');
        $this->assertGreaterThan(0, $assay, 'and "assay specific" rows');
        $this->assertCount($textBands + $bare, $rows);
        $this->assertSame($paediatric, collect($rows)->filter(fn ($r) => str_starts_with($r['current_range'], 'No validated paediatric'))->count());
        $this->assertSame($assay, collect($rows)->filter(fn ($r) => str_starts_with($r['current_range'], 'Assay/method specific'))->count());

        foreach ($rows as $r) {
            foreach (['low', 'high', 'critical_low', 'critical_high', 'source_name', 'source_note', 'verified_by', 'verified_date', 'text_range'] as $empty) {
                $this->assertSame('', $r[$empty], "template column {$empty} must be empty");
            }
            $this->assertNotSame('', $r['test_code']);
            $this->assertContains($r['sex'], ['A', 'M', 'F']);
            $this->assertContains($r['age_unit'], ['d', 'm', 'y']);
        }

        $keys = collect($rows)->map(fn ($r) => [mb_strtolower($r['department']), mb_strtolower($r['test_name'])]);
        $this->assertSame($keys->sort()->values()->all(), $keys->values()->all(), 'sorted by department then test');

        // it is the importer's own input: every row is understood (blank ones skipped), none is an error
        $dry = $this->upload($this->owner(), $csv->streamedContent())->assertOk()->json('data');
        $this->assertTrue($dry['ok']);
        $this->assertSame(count($rows), $dry['summary']['skipped_blank']);
    }

    public function test_filling_a_template_row_imports_and_removes_that_row_from_the_next_template(): void
    {
        $before = $this->parse($this->as($this->owner())->get('/admin/api/catalog/ranges/template')->streamedContent())[1];
        $tc = collect($before)->firstWhere('parameter_code', 'TC');
        $this->assertNotNull($tc);
        $this->assertSame('(no range yet)', $tc['current_range']);

        $tc['low'] = '110';
        $tc['high'] = '200';
        $tc['source_name'] = 'In-house verified';
        $this->upload($this->owner(), $this->csv([$tc], array_keys($tc)), false)->assertOk();

        $after = $this->parse($this->as($this->owner())->get('/admin/api/catalog/ranges/template')->streamedContent())[1];
        $this->assertCount(count($before) - 1, $after);
        $this->assertNull(collect($after)->firstWhere('parameter_code', 'TC'));

        $export = $this->parse($this->as($this->owner())->get('/admin/api/catalog/ranges/export')->streamedContent());
        $row = collect($export[1])->firstWhere('parameter_code', 'TC');
        $this->assertSame('110', $row['low']);
        $this->assertSame('lab_defined', $row['source_type']);
        $this->assertSame('no', $row['verified_from_primary_source']);
        $this->assertSame('yes', $row['needs_review']);
        $this->assertCount($this->liveRangeCount(), $export[1]);

        // the export can be imported back unchanged
        $round = $this->upload($this->owner(), $this->as($this->owner())->get('/admin/api/catalog/ranges/export')->streamedContent())->assertOk()->json('data');
        $this->assertTrue($round['ok'], json_encode(array_slice(array_filter($round['rows'], fn ($r) => $r['status'] === 'error'), 0, 3)));
        $this->assertSame(0, $round['summary']['created'] + $round['summary']['replaced']);
    }

    private function liveRangeCount(): int
    {
        return (int) DB::table('reference_ranges as rr')->join('test_parameters as tp', 'tp.id', '=', 'rr.parameter_id')->join('tests as t', 't.id', '=', 'tp.test_id')
            ->where('rr.company_id', $this->lab['company']->id)->whereNull('rr.deleted_at')->whereNull('tp.deleted_at')->where('tp.is_active', true)->whereIn('tp.result_type', ['numeric', 'formula'])->where('t.is_active', true)->count();
    }

    public function test_template_cells_cannot_start_a_spreadsheet_formula(): void
    {
        DB::table('test_parameters')->where('id', $this->lab['params']['tc'])->update(['name' => '=HYPERLINK("http://x")']);
        [, $rows] = $this->parse($this->as($this->owner())->get('/admin/api/catalog/ranges/template')->streamedContent());
        $this->assertSame("'=HYPERLINK(\"http://x\")", collect($rows)->firstWhere('parameter_code', 'TC')['name']);
    }

    public function test_coverage_counts_range_needed_parameters_and_feeds_filter_sheet_and_dashboard(): void
    {
        $cov = $this->as($this->owner())->getJson('/admin/api/catalog/ranges/coverage')->assertOk()->json('data');
        // numeric/formula params: HB, WBC, GLU, TC, HDL, LDL ; with a numeric range: HB, WBC, GLU
        $this->assertSame(6, $cov['parameters']);
        $this->assertSame(3, $cov['with_range']);
        $this->assertSame(3, $cov['needed']);
        $this->assertSame(50.0, (float) $cov['percent']);

        // admin catalog: the Lipid test needs ranges (3 parameters), the filter finds it
        $list = $this->as($this->owner())->getJson('/admin/api/catalog/tests?filter[range_needed]=1')->assertOk()->json('data');
        $this->assertSame(['LIP'], collect($list)->pluck('code')->all());
        $this->assertSame(3, $list[0]['range_needed_count']);
        $this->assertSame(0, collect($this->as($this->owner())->getJson('/admin/api/catalog/tests')->json('data'))->firstWhere('code', 'HB')['range_needed_count']);

        // dashboard: owners and managers get the figure, the receptionist does not
        $this->as($this->owner())->withHeaders(['Accept' => 'text/html'])->get('/dashboard')->assertInertia(fn ($p) => $p->where('range_coverage.needed', 3));
        $this->as($this->lab['reception'])->withHeaders(['Accept' => 'text/html'])->get('/dashboard')->assertInertia(fn ($p) => $p->where('range_coverage', null));

        // result sheet: a parameter with no numeric range for this patient says so
        $this->openShift($this->lab);
        $p = $this->patient($this->lab, ['sex' => 'male']);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['lip']->id]]])->assertCreated()->json('data.order.id');
        $sections = collect($this->as($this->lab['tech'])->getJson("/lab/orders/{$o}/results")->assertOk()->json('sheet.departments'))->flatMap(fn ($d) => $d['sections']);
        $this->assertFalse($sections->firstWhere('test.code', 'HB')['rows'][0]['reference']['needed']);
        $this->assertTrue(collect($sections->firstWhere('test.code', 'LIP')['rows'])->firstWhere('code', 'TC')['reference']['needed']);

        // after the lab imports a sourced range the badge and the count go away
        $this->upload($this->owner(), $this->csv([$this->row()]), false)->assertOk()->assertJsonPath('data.coverage.needed', 2);
        $row = collect($this->as($this->lab['tech'])->getJson("/lab/orders/{$o}/results")->json('sheet.departments'))->flatMap(fn ($d) => $d['sections'])->firstWhere('test.code', 'LIP');
        $this->assertFalse(collect($row['rows'])->firstWhere('code', 'TC')['reference']['needed']);
    }

    // ---- the range editor shares the source rule -------------------------------------------------------------------------------------

    public function test_the_range_editor_requires_a_source_for_a_numeric_range_and_infers_its_type(): void
    {
        $pid = $this->lab['params']['tc'];
        $url = "/admin/api/catalog/parameters/{$pid}/ranges";
        $base = ['sex' => 'any', 'age_min_days' => 0, 'age_max_days' => 365, 'low' => 100, 'high' => 200];

        $this->as($this->owner())->postJson($url, $base)->assertStatus(422)->assertJsonValidationErrors('citation');
        $this->as($this->owner())->postJson($url, $base + ['citation' => '  '])->assertStatus(422)->assertJsonValidationErrors('citation');
        $this->assertSame(0, $this->live('tc')->count());

        $id = $this->as($this->owner())->postJson($url, $base + ['citation' => 'Tietz 7th ed., table 3'])->assertCreated()->json('data.id');
        $r = DB::table('reference_ranges')->where('id', $id)->first();
        $this->assertSame('textbook', $r->source_type);
        $this->assertSame('Tietz 7th ed., table 3', $r->citation);

        // same validation as the importer: overlap and ordering
        $this->as($this->owner())->postJson($url, ['age_min_days' => 100, 'age_max_days' => 500, 'low' => 1, 'high' => 2, 'citation' => 'x'])->assertStatus(422)->assertJsonValidationErrors('age_min_days');
        $this->as($this->owner())->postJson($url, ['age_min_days' => 400, 'low' => 9, 'high' => 2, 'citation' => 'x'])->assertStatus(422)->assertJsonValidationErrors('high');

        // changing the numbers needs a (new) source; changing nothing clinical does not
        $this->as($this->owner())->patchJson("/admin/api/catalog/ranges/{$id}", ['low' => 90])->assertStatus(422)->assertJsonValidationErrors('citation');
        $this->as($this->owner())->patchJson("/admin/api/catalog/ranges/{$id}", ['low' => 90, 'citation' => 'WHO 2021 table 2'])->assertOk();
        $this->assertSame('who', DB::table('reference_ranges')->where('id', $id)->value('source_type'));
        $this->as($this->owner())->patchJson("/admin/api/catalog/ranges/{$id}", ['low' => 90])->assertOk();

        // text-only placeholders need no source
        $this->as($this->owner())->postJson($url, ['age_min_days' => 400, 'text_range' => 'Refer to specialist'])->assertCreated();
    }

    // ---- the artisan command ---------------------------------------------------------------------------------------------------------

    public function test_command_dry_run_and_real_run(): void
    {
        $slug = (string) DB::table('companies')->where('id', $this->lab['company']->id)->value('slug');
        $file = tempnam(sys_get_temp_dir(), 'rng').'.csv';
        file_put_contents($file, $this->csv([$this->row()]));

        try {
            $this->artisan('lab:import-ranges', ['file' => $file, '--company' => $slug, '--dry-run' => true])->assertSuccessful();
            $this->assertSame(0, $this->live('tc')->count());

            $this->artisan('lab:import-ranges', ['file' => $file, '--company' => $slug])->assertFailed(); // no --user

            $this->artisan('lab:import-ranges', ['file' => $file, '--company' => $slug, '--user' => $this->lab['reception']->email])->assertFailed(); // no catalog.ranges_import
            $this->assertSame(0, $this->live('tc')->count());

            $this->artisan('lab:import-ranges', ['file' => $file, '--company' => $slug, '--user' => $this->owner()->email])->assertSuccessful();
            $this->assertSame(1, $this->live('tc')->count());
            $this->assertSame(1, DB::table('audit_logs')->whereRaw("new_values->>'action' = 'ranges_imported'")->where('user_id', $this->owner()->id)->count());

            $this->artisan('lab:import-ranges', ['file' => $file, '--company' => Str::uuid()->toString(), '--dry-run' => true])->assertFailed();

            file_put_contents($file, $this->csv([$this->row(['parameter_code' => 'HDL', 'source_name' => ''])]));
            $this->artisan('lab:import-ranges', ['file' => $file, '--company' => $slug, '--dry-run' => true])->assertFailed();
        } finally {
            @unlink($file);
        }
    }

    public function test_template_command_writes_the_same_rows(): void
    {
        $slug = (string) DB::table('companies')->where('id', $this->lab['company']->id)->value('slug');
        $file = tempnam(sys_get_temp_dir(), 'tpl').'.csv';
        try {
            $this->artisan('lab:ranges-template', ['--company' => $slug, '--out' => $file])->assertSuccessful();
            [, $rows] = $this->parse((string) file_get_contents($file));
            $http = $this->parse($this->as($this->owner())->get('/admin/api/catalog/ranges/template')->streamedContent())[1];
            $this->assertCount(count($http), $rows);
            $this->assertCount(3, $rows);
        } finally {
            @unlink($file);
        }
    }
}
