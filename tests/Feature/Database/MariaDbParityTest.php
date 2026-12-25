<?php

namespace Tests\Feature\Database;

use App\Services\Accounting\JournalService;
use App\Support\Database\Engine;
use App\Support\Install\InstallState;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Behaviour the application takes for granted from PostgreSQL. The same assertions run on both engines. */
class MariaDbParityTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    public function test_a_day_compares_with_a_moment_of_that_day(): void
    {
        $lab = $this->createLab();
        $n = fn (string $moment) => DB::table('companies')->where('id', $lab['company']->id)->whereDate('created_at', '>=', $moment)->count();

        $this->assertSame(1, $n(now()->toDateString().' 23:59:59+00'), 'the time of day is cut off');
        $this->assertSame(0, $n(now()->addDay()->toDateString().' 00:00:00+00'));
    }

    public function test_missing_values_stand_last_and_names_in_dictionary_order(): void
    {
        $lab = $this->bootLab();
        foreach (['Zahid' => null, 'ali' => 'Multan', 'Bilal' => 'Lahore'] as $name => $city) {
            $this->patient($lab, ['name' => $name, 'city' => $city]);
        }
        $q = fn () => DB::table('patients')->where('company_id', $lab['company']->id)->whereIn('name', ['Zahid', 'ali', 'Bilal']);

        $this->assertSame(['Bilal', 'ali', 'Zahid'], $q()->orderBy('city')->pluck('name')->all());
        $this->assertSame(['Zahid', 'ali', 'Bilal'], $q()->orderByDesc('city')->pluck('name')->all());
        if (Engine::isMariaDb()) { // PostgreSQL follows the locale of the database, which a test server may have set to C
            $this->assertSame(['ali', 'Bilal', 'Zahid'], $q()->orderBy('name')->pluck('name')->all());
        }
    }

    public function test_values_come_back_with_their_types(): void
    {
        $lab = $this->createLab();
        $row = DB::table('branches')->where('id', $lab['branch']->id)->selectRaw("is_active, created_at, (company_id is null) as none, count(*) over () as n, 'a\\b''c' as text")->first();

        $this->assertTrue($row->is_active);
        $this->assertFalse($row->none);
        $this->assertSame(1, $row->n);
        $this->assertSame("a\\b'c", $row->text);
        $this->assertStringEndsWith('+00', $row->created_at);
    }

    public function test_a_failed_change_of_one_journal_entry_never_marks_another(): void
    {
        $lab = $this->bootAccounting('Parity Books');
        $entry = ['branch_id' => $lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'x', 'voucher_type' => 'JV'];
        $lines = [['account_id' => $this->role($lab, 'cash', $lab['branch']->id), 'debit' => 10], ['account_id' => $this->role($lab, 'capital'), 'credit' => 10]];
        $draft = $this->inLab($lab, fn () => app(JournalService::class)->draft($entry, $lines));
        try {
            DB::transaction(fn () => DB::table('accounting_journal_entries')->where('id', $draft->id)->update(['status' => 'posted', 'chain_seq' => 999]));
            $this->fail('a wrong sequence must be refused');
        } catch (QueryException) {
        }
        try {
            DB::transaction(fn () => DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $draft->id)->update(['is_posted' => true]));
            $this->fail('a line of a draft must not become posted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('is_posted is maintained', $e->getMessage());
        }
        $posted = $this->inLab($lab, fn () => app(JournalService::class)->post($draft));
        $this->assertSame([[true, $posted->entry_date->toDateString()]], DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $draft->id)->get()->map(fn ($l) => [$l->is_posted, $l->entry_date])->unique()->values()->all());
    }

    public function test_an_existing_installation_is_recognised_without_its_lock_file(): void
    {
        $pdo = new \ReflectionMethod(InstallState::class, 'adoptExisting');
        $dir = sys_get_temp_dir().'/adopt-'.bin2hex(random_bytes(4));
        mkdir($dir);
        config(['install.paths.lock' => $dir.'/installed.json', 'install.paths.state' => $dir.'/state.json']);
        $this->app->detectEnvironment(fn () => 'local'); // the migrations table is enough there: the test's own rows are not committed

        $this->assertTrue($pdo->invoke(null));
        @unlink($dir.'/installed.json');
        rmdir($dir);
    }
}
