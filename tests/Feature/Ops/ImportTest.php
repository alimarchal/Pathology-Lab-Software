<?php

namespace Tests\Feature\Ops;

use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Services\Ops\Import\CsvTable;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\ImportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;

/** Data migration from an old system: patients, referrers, opening balances, legacy reports (CLI and engine). */
class ImportTest extends OpsTestCase
{
    protected bool $provisionAccounting = true;

    private const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('phi');
        Storage::fake('private');
    }

    private function csv(array $rows, string $name = 'in.csv'): string
    {
        $h = fopen($this->tmp.'/'.$name, 'w');
        foreach ($rows as $r) {
            fputcsv($h, $r, ',', '"', '\\');
        }
        fclose($h);

        return $this->tmp.'/'.$name;
    }

    /** @return list<array<int, string>> */
    private function patientRows(): array
    {
        return [
            ['Name', 'Gender', 'DOB', 'Mobile', 'CNIC', 'Email', 'Address', 'MRN', 'Registered'],
            ['Ayesha Khan', 'F', '14/03/1991', '0300-1234567', '35202-1234567-1', 'ayesha@example.com', 'House 12', 'OLD-1', '02/01/2019'],
            ['Bilal Ahmed', 'male', '05/06/1988', '0300-1234567', '', '', 'House 12', 'OLD-2', ''],
            ['Chand Bibi', 'female', '01/01/1960', '0311-7654321', '', '', '', 'OLD-3', ''],
        ];
    }

    private function cli(array $lab, string $kind, string $file, array $extra = []): PendingCommand
    {
        return $this->artisan('lab:import', ['kind' => $kind, 'file' => $file, '--company' => $lab['company']->id] + $extra);
    }

    public function test_a_dry_run_previews_and_writes_nothing(): void
    {
        $lab = $this->createLab('Import Lab');
        $this->cli($lab, 'patients', $this->csv($this->patientRows()), ['--dry-run' => true])->expectsOutputToContain('DRY RUN')->assertSuccessful();

        $this->assertSame(0, $this->inLab($lab, fn () => Patient::query()->count()));
        $this->assertSame(0, DB::table('import_runs')->count());
    }

    public function test_patients_are_created_encrypted_blind_indexed_and_grouped_into_households(): void
    {
        $lab = $this->createLab('Import Lab');
        $this->cli($lab, 'patients', $this->csv($this->patientRows()))->assertSuccessful();

        $this->inLab($lab, function () {
            $this->assertSame(3, Patient::query()->count());
            $a = Patient::query()->where('name', 'Ayesha Khan')->firstOrFail();
            $b = Patient::query()->where('name', 'Bilal Ahmed')->firstOrFail();

            // encrypted at rest: the raw column is not the phone, and decrypts through the model
            $raw = DB::table('patients')->where('id', $a->id)->first();
            $this->assertStringNotContainsString('0300-1234567', (string) $raw->phone);
            $this->assertStringNotContainsString('35202', (string) $raw->cnic);
            $this->assertSame('0300-1234567', $a->phone);

            // blind indexes work for exact-match lookups, whatever the phone formatting
            $this->assertSame(2, Patient::query()->whereBlind('phone', '+92 300 1234567')->count());
            $this->assertSame('Ayesha Khan', Patient::query()->whereBlind('cnic', '3520212345671')->value('name'));
            $this->assertSame('Ayesha Khan', Patient::query()->whereBlind('email', 'AYESHA@example.com')->value('name'));

            // same phone -> one household
            $this->assertNotNull($a->household_id);
            $this->assertSame($a->household_id, $b->household_id);
            $this->assertSame('1991-03-14', $a->dob->toDateString());
            $this->assertSame('2019-01-02', $a->created_at->toDateString(), 'registered date kept');
            $this->assertMatchesRegularExpression('/^MRN-\d+$/', $a->mrn);
            $this->assertSame('female', $a->sex);
        });

        // the old MRN is the external id
        $this->assertSame(3, DB::table('import_external_ids')->where('company_id', $lab['company']->id)->where('entity', 'patient')->whereIn('external_id', ['OLD-1', 'OLD-2', 'OLD-3'])->count());
    }

    public function test_an_age_becomes_an_estimated_date_of_birth(): void
    {
        $lab = $this->createLab('Import Lab');
        $this->cli($lab, 'patients', $this->csv([['name', 'sex', 'age'], ['Old Timer', 'm', '40']]))->assertSuccessful();

        $p = $this->inLab($lab, fn () => Patient::query()->firstOrFail());
        $this->assertTrue($p->dob_is_estimated);
        $this->assertSame(now()->subYears(40)->toDateString(), $p->dob->toDateString());
    }

    public function test_duplicates_by_phone_name_and_dob_are_skipped_in_the_database_and_in_the_file(): void
    {
        $lab = $this->createLab('Import Lab');
        $this->inLab($lab, fn () => Patient::create(['name' => 'ayesha  KHAN', 'sex' => 'female', 'dob' => '1991-03-14', 'phone' => '0300 1234567', 'mrn' => 'MRN-EXIST', 'registered_branch_id' => $lab['branch']->id]));

        $rows = $this->patientRows();
        $rows[] = ['Chand Bibi', 'female', '01/01/1960', '0311-7654321', '', '', '', 'OLD-9', '']; // same as row 3: in-file duplicate
        $rows[] = ['Bilal Ahmed', 'male', '09/09/1999', '0300-1234567', '', '', '', 'OLD-10', '']; // same phone and name, other birth date: a different person

        $this->cli($lab, 'patients', $this->csv($rows))->assertSuccessful();

        $this->inLab($lab, function () {
            $this->assertSame(1, Patient::query()->whereRaw('lower(name) like ?', ['ayesha%'])->count(), 'the existing patient was not duplicated');
            $this->assertSame(2, Patient::query()->where('name', 'Bilal Ahmed')->count());
            $this->assertSame(1, Patient::query()->where('name', 'Chand Bibi')->count());
        });
        // the old MRN of a skipped duplicate still points at the patient who exists
        $existing = $this->inLab($lab, fn () => Patient::query()->where('mrn', 'MRN-EXIST')->value('id'));
        $this->assertSame($existing, DB::table('import_external_ids')->where('company_id', $lab['company']->id)->where('external_id', 'OLD-1')->value('entity_id'));
    }

    public function test_bad_rows_stop_the_whole_import_unless_you_skip_them(): void
    {
        $lab = $this->createLab('Import Lab');
        $rows = $this->patientRows();
        $rows[] = ['', 'male', '01/01/2000', '', '', '', '', 'OLD-X', ''];            // no name
        $rows[] = ['Future Baby', 'male', '01/01/2999', '', '', '', '', 'OLD-Y', ''];  // future dob
        $rows[] = ['Bad Cnic', 'male', '01/01/2000', '', '123', '', '', 'OLD-Z', ''];  // cnic

        $this->cli($lab, 'patients', $this->csv($rows))->expectsOutputToContain('line 5')->assertFailed();
        $this->assertSame(0, $this->inLab($lab, fn () => Patient::query()->count()), 'all or nothing by default');

        $this->cli($lab, 'patients', $this->csv($rows), ['--skip-invalid' => true])->assertSuccessful();
        $this->assertSame(3, $this->inLab($lab, fn () => Patient::query()->count()));
    }

    public function test_importing_the_same_file_twice_creates_nothing_new(): void
    {
        $lab = $this->createLab('Import Lab');
        $file = $this->csv($this->patientRows());
        $this->cli($lab, 'patients', $file)->assertSuccessful();
        $this->cli($lab, 'patients', $file)->assertSuccessful();

        $this->assertSame(3, $this->inLab($lab, fn () => Patient::query()->count()));
        $this->assertSame(2, DB::table('import_runs')->where('status', 'committed')->count());
    }

    public function test_a_failure_in_the_middle_rolls_everything_back(): void
    {
        $lab = $this->createLab('Import Lab');
        $n = 0;
        Patient::creating(function () use (&$n) {
            if (++$n === 3) {
                throw new \RuntimeException('disk exploded');
            }
        });

        $this->cli($lab, 'patients', $this->csv($this->patientRows()))->expectsOutputToContain('rolled back')->assertFailed();

        $this->assertSame(0, $this->inLab($lab, fn () => Patient::query()->count()));
        $this->assertSame(0, DB::table('import_external_ids')->count());
        $this->assertSame(1, DB::table('import_runs')->where('status', 'failed')->count(), 'the attempt is recorded');
        $this->assertSame(0, DB::table('import_runs')->where('status', 'committed')->count());
    }

    public function test_tenants_are_isolated(): void
    {
        $a = $this->createLab('Lab A');
        $b = $this->createLab('Lab B');
        $file = $this->csv($this->patientRows());
        $this->cli($a, 'patients', $file)->assertSuccessful();

        // the same people and the same old MRNs in another company are NOT duplicates of company A's patients
        $this->cli($b, 'patients', $file)->assertSuccessful();
        $this->assertSame(3, $this->inLab($a, fn () => Patient::query()->count()));
        $this->assertSame(3, $this->inLab($b, fn () => Patient::query()->count()));
        $this->assertSame(0, $this->inLab($a, fn () => Patient::query()->where('company_id', $b['company']->id)->count()));
        $this->assertSame(3, DB::table('import_external_ids')->where('company_id', $b['company']->id)->count());
        // a blind-index hash is company-specific: A's lookup never finds B's rows
        $this->assertSame(2, $this->inLab($a, fn () => Patient::query()->whereBlind('phone', '0300-1234567')->count()));
    }

    public function test_referrers_import_with_duplicate_detection_and_generated_codes(): void
    {
        $lab = $this->createLab('Import Lab');
        $this->inLab($lab, fn () => Referrer::create(['code' => 'DR-1', 'name' => 'Dr. Existing', 'kind' => 'doctor', 'phone' => '0321-1111111']));

        $file = $this->csv([
            ['Code', 'Doctor Name', 'Type', 'Mobile', 'Email'],
            ['DR-1', 'Dr. Renamed', 'doctor', '', ''],               // code already there
            ['', 'Dr. Existing', 'doctor', '03211111111', ''],        // same name and phone
            ['DR-2', 'Dr. New', 'Dr', '0300-2222222', 'new@example.com'],
            ['', 'City Hospital', 'hospital', '', ''],
            ['DR-3', 'Dr. Bad', 'wizard', '', ''],
        ]);
        $this->cli($lab, 'referrers', $file)->assertFailed(); // one bad type
        $this->assertSame(1, $this->inLab($lab, fn () => Referrer::query()->count()));

        $this->cli($lab, 'referrers', $file, ['--skip-invalid' => true])->assertSuccessful();
        $this->inLab($lab, function () {
            $this->assertSame(3, Referrer::query()->count());
            $this->assertSame('doctor', Referrer::query()->where('code', 'DR-2')->value('kind'));
            $this->assertMatchesRegularExpression('/^REF-\d{6}$/', (string) Referrer::query()->where('name', 'City Hospital')->value('code'));
        });
    }

    public function test_opening_balances_post_one_balanced_entry_and_refuse_unbalanced_input(): void
    {
        $lab = $this->createLab('Books Lab');
        $codes = DB::table('accounting_chart_of_accounts')->where('company_id', $lab['company']->id)->where('is_group', false)->orderBy('code')->limit(3)->pluck('code')->all();
        $this->assertCount(3, $codes);
        [$cash, $other, $equity] = $codes;

        $unbalanced = $this->csv([['account', 'debit', 'credit'], [$cash, '1000', ''], [$equity, '', '900']], 'u.csv');
        $this->cli($lab, 'opening-balances', $unbalanced, ['--date' => '2026-12-01'])->expectsOutputToContain('do not balance')->assertFailed();
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('company_id', $lab['company']->id)->where('entry_kind', 'opening')->count());

        $patient = $this->inLab($lab, fn () => Patient::create(['name' => 'Debtor', 'sex' => 'male', 'dob' => '1980-01-01', 'mrn' => 'MRN-D1', 'registered_branch_id' => $lab['branch']->id]));
        $good = $this->csv([
            ['account', 'debit', 'credit', 'party_type', 'party', 'description'],
            [$cash, '1,500.50', '', '', '', 'cash'],
            [$other, '499.50', '', 'patient', 'MRN-D1', 'owes us'],
            [$equity, '', '2000.00', '', '', 'equity'],
        ], 'g.csv');
        $this->cli($lab, 'opening-balances', $good, ['--date' => '2026-12-01', '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('company_id', $lab['company']->id)->where('entry_kind', 'opening')->count());

        $this->cli($lab, 'opening-balances', $good, ['--date' => '2026-12-01'])->assertSuccessful();
        $entry = DB::table('accounting_journal_entries')->where('company_id', $lab['company']->id)->where('entry_kind', 'opening')->first();
        $this->assertNotNull($entry);
        $this->assertSame('posted', $entry->status);
        $this->assertSame('2026-12-01', $entry->entry_date);
        $lines = DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $entry->id)->get();
        $this->assertCount(3, $lines);
        $this->assertSame('2000.00', number_format((float) $lines->sum('debit'), 2, '.', ''));
        $this->assertSame(1, $lines->whereNotNull('party_id')->count(), 'the receivable line is posted against the patient');

        // a second opening entry is never posted (reverse the first one in the journal if it has to be redone)
        $this->cli($lab, 'opening-balances', $good, ['--date' => '2026-12-02'])->assertSuccessful();
        $this->assertSame(1, DB::table('accounting_journal_entries')->where('company_id', $lab['company']->id)->where('entry_kind', 'opening')->count());
    }

    public function test_opening_balances_reject_unknown_accounts_group_headings_and_missing_dates(): void
    {
        $lab = $this->createLab('Books Lab');
        $group = DB::table('accounting_chart_of_accounts')->where('company_id', $lab['company']->id)->where('is_group', true)->value('code');
        $file = $this->csv([['account', 'debit', 'credit'], ['NOPE', '10', ''], [$group, '', '10']]);

        $this->cli($lab, 'opening-balances', $file, ['--date' => '2026-12-01', '--dry-run' => true])->expectsOutputToContain('not in the chart')->assertFailed();

        $ok = DB::table('accounting_chart_of_accounts')->where('company_id', $lab['company']->id)->where('is_group', false)->orderBy('code')->limit(2)->pluck('code')->all();
        $bal = $this->csv([['account', 'debit', 'credit'], [$ok[0], '5', ''], [$ok[1], '', '5']], 'b.csv');
        $this->cli($lab, 'opening-balances', $bal)->expectsOutputToContain('go-live date')->assertFailed();
    }

    public function test_legacy_reports_attach_read_only_pdfs_to_patients_by_old_mrn(): void
    {
        $lab = $this->createLab('Legacy Lab');
        $this->cli($lab, 'patients', $this->csv($this->patientRows()))->assertSuccessful();

        mkdir($this->tmp.'/files');
        file_put_contents($this->tmp.'/files/cbc.pdf', self::PDF);
        file_put_contents($this->tmp.'/files/notes.pdf', 'not a pdf at all');
        $csv = $this->csv([
            ['MRN', 'Report', 'Date', 'Lab', 'File'],
            ['OLD-1', 'CBC', '12/05/2022', 'Old Lab System', 'cbc.pdf'],
            ['NOPE', 'CBC', '12/05/2022', '', 'cbc.pdf'],
            ['OLD-2', 'Notes', '12/05/2022', '', 'notes.pdf'],
            ['OLD-2', 'Missing', '12/05/2022', '', 'gone.pdf'],
        ], 'legacy.csv');

        $this->cli($lab, 'legacy-reports', $csv, ['--files-dir' => $this->tmp.'/files'])->assertFailed();
        $this->assertSame(0, DB::table('legacy_reports')->count());

        $this->cli($lab, 'legacy-reports', $csv, ['--files-dir' => $this->tmp.'/files', '--skip-invalid' => true])->assertSuccessful();
        $row = DB::table('legacy_reports')->where('company_id', $lab['company']->id)->first();
        $this->assertSame('CBC', $row->title);
        $this->assertSame('Old Lab System', $row->source_lab);
        $this->assertSame('2022-05-12', $row->report_date);
        $att = DB::table('attachments')->where('id', $row->attachment_id)->first();
        $this->assertSame('application/pdf', $att->mime_type);
        $this->assertSame('legacy_report', $att->collection);
        $this->assertTrue((bool) $att->is_encrypted);
        $this->assertSame($row->patient_id, $att->attachable_id);

        // idempotent
        $this->cli($lab, 'legacy-reports', $csv, ['--files-dir' => $this->tmp.'/files', '--skip-invalid' => true])->assertSuccessful();
        $this->assertSame(1, DB::table('legacy_reports')->count());
    }

    public function test_column_detection_by_english_header_names_and_manual_mapping(): void
    {
        $svc = app(ImportService::class);
        $kind = $svc->kind('patients');
        $table = CsvTable::fromString("Patient Name;Gender;Date of Birth;Mobile No;Reg No\nAli;M;01/01/1990;03001234567;7\n");
        $map = $svc->autoMap($kind, $table->headers);
        $this->assertSame(['name' => 'Patient Name', 'sex' => 'Gender', 'dob' => 'Date of Birth', 'phone' => 'Mobile No', 'old_mrn' => 'Reg No'], $map);

        $odd = CsvTable::fromString("Person,Sex\nAli,M\n");
        $this->assertArrayNotHasKey('name', $svc->autoMap($kind, $odd->headers));
        $this->assertSame(['name' => 'Person'], $svc->parseMapOption('Person=name'));

        $lab = $this->createLab('Import Lab');
        $report = $svc->run($kind, $odd, [], new ImportContext($lab['company']->id, $lab['branch']->id, null, true));
        $this->assertStringContainsString('required column', $report['blocking'][0]);
    }

    public function test_csv_reader_copes_with_bom_semicolons_blank_lines_and_windows_encoding(): void
    {
        $t = CsvTable::fromString("\xEF\xBB\xBFname;age\n\nZoë;5\n\n");
        $this->assertSame(['name', 'age'], $t->headers);
        $this->assertSame(['Zoë', '5'], $t->rows[0]['cells']);
        $this->assertSame(['name', 'age'], CsvTable::fromString("name,age\nA,1")->headers);
        $win = CsvTable::fromString("name\nZo\xE9"); // a Windows-1252 "é" is converted to UTF-8
        $this->assertSame('Zoé', $win->rows[0]['cells'][0]);
    }
}
