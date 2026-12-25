<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Accounting\JournalEntry;
use App\Services\Accounting\ChartSeeder;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\PeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** PostgreSQL itself (triggers, CHECKs, composite FKs) must refuse bad accounting data, whatever the application does. */
class DoubleEntryEnforcementTest extends TestCase
{
    use AssertsPostgresRejects, BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
    }

    /** @param  list<array{0: string, 1: float|int, 2: float|int}>  $lines [role, debit, credit] */
    private function entry(array $lines, bool $post = true, ?string $date = null, ?array $lab = null): JournalEntry
    {
        $lab ??= $this->lab;

        return $this->inLab($lab, function () use ($lines, $post, $date, $lab) {
            $mapped = array_map(fn ($l) => ['account_id' => $this->role($lab, $l[0], $lab['branch']->id), 'debit' => $l[1], 'credit' => $l[2]], $lines);
            $h = ['branch_id' => $lab['branch']->id, 'entry_date' => $date ?? now()->toDateString(), 'description' => 'Test entry', 'voucher_type' => 'JV'];
            $svc = app(JournalService::class);

            return $post ? $svc->record($h, $mapped) : $svc->draft($h, $mapped);
        });
    }

    private function simple(bool $post = true, ?string $date = null): JournalEntry
    {
        return $this->entry([['cash', 1000, 0], ['capital', 0, 1000]], $post, $date);
    }

    public function test_service_refuses_an_unbalanced_or_one_sided_entry(): void
    {
        try {
            $this->entry([['cash', 1000, 0], ['capital', 0, 900]]);
            $this->fail('unbalanced entry accepted');
        } catch (AccountingException $e) {
            $this->assertSame('unbalanced', $e->reason);
        }

        $this->expectException(AccountingException::class);
        $this->entry([['cash', 0, 0], ['capital', 0, 0]], false);
    }

    public function test_database_rejects_posting_an_unbalanced_entry_written_directly(): void
    {
        $draft = $this->entry([['cash', 1000, 0], ['capital', 0, 900]], false);
        $this->assertSame('draft', $draft->status);

        $this->assertPgRejects(fn () => DB::statement("UPDATE accounting_journal_entries SET status='posted', posted_at=now(), voucher_number='X-1', chain_seq=1, previous_hash=repeat('0',64), entry_hash=repeat('a',64) WHERE id=?", [$draft->id]), 'debits equal its credits');
    }

    public function test_database_rejects_posting_an_entry_with_a_single_line_or_no_lines(): void
    {
        $date = now()->toDateString();
        $id = $this->ins('accounting_journal_entries', ['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'voucher_type_id' => DB::table('accounting_voucher_types')->where('code', 'JV')->value('id'),
            'entry_date' => $date, 'accounting_period_id' => $this->entry([['cash', 1, 0], ['capital', 0, 1]], false)->accounting_period_id, 'description' => 'empty']);

        $this->assertPgRejects(fn () => DB::statement("UPDATE accounting_journal_entries SET status='posted', posted_at=now(), voucher_number='X-2', chain_seq=1, previous_hash=repeat('0',64), entry_hash=repeat('a',64) WHERE id=?", [$id]), 'at least two lines');
    }

    public function test_a_line_has_exactly_one_positive_side(): void
    {
        $e = $this->simple(false);
        $line = DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $e->id)->first();
        $base = (array) $line;
        unset($base['id']);

        foreach ([['debit' => 5, 'credit' => 5], ['debit' => 0, 'credit' => 0], ['debit' => -5, 'credit' => 0]] as $i => $sides) {
            $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->insert(['id' => (string) Str::uuid7(), 'line_no' => 50 + $i] + $sides + $base), 'accounting_journal_entry_lines_check');
        }
    }

    public function test_entries_cannot_be_inserted_already_posted(): void
    {
        $e = $this->simple(false);
        $row = (array) DB::table('accounting_journal_entries')->where('id', $e->id)->first();
        $row['id'] = (string) Str::uuid7();
        $row['status'] = 'posted';

        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->insert($row), 'created as drafts');
    }

    public function test_a_posted_entry_and_its_lines_are_immutable(): void
    {
        $e = $this->simple();
        $line = DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $e->id)->orderBy('line_no')->first();

        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('id', $line->id)->update(['debit' => 1]), 'immutable');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('id', $line->id)->delete(), 'immutable');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('id', $line->id)->update(['is_posted' => false]), 'maintained by the posting trigger');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->update(['description' => 'edited']), 'immutable');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->update(['entry_date' => now()->subDay()->toDateString()]), 'immutable');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->delete(), 'cannot be deleted');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->update(['status' => 'draft']), 'immutable');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->insert(['id' => (string) Str::uuid7(), 'company_id' => $line->company_id, 'journal_entry_id' => $e->id, 'line_no' => 9,
            'account_id' => $line->account_id, 'branch_id' => $line->branch_id, 'debit' => 5, 'credit' => 0, 'entry_date' => $line->entry_date]), 'immutable');
    }

    public function test_is_posted_cannot_be_flipped_by_hand_on_a_draft(): void
    {
        $e = $this->simple(false);
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $e->id)->update(['is_posted' => true]), 'maintained by the posting trigger');
    }

    public function test_a_draft_can_be_changed_and_deleted_a_posted_one_cannot(): void
    {
        $d = $this->simple(false);
        $this->inLab($this->lab, fn () => app(JournalService::class)->deleteDraft($d));
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('id', $d->id)->count());
        $this->assertSame(0, DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $d->id)->count());

        $p = $this->simple();
        $this->expectException(AccountingException::class);
        $this->inLab($this->lab, fn () => app(JournalService::class)->deleteDraft($p));
    }

    public function test_group_accounts_cannot_be_posted_to(): void
    {
        $group = DB::table('accounting_chart_of_accounts')->where('company_id', $this->lab['company']->id)->where('code', '1100')->value('id');
        $e = $this->simple(false);
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $e->id)->where('line_no', 1)->update(['account_id' => $group]), 'posting (non-group) accounts');
    }

    public function test_closed_period_rejects_posting_in_the_service_and_in_the_database(): void
    {
        $draft = $this->simple(false);
        $period = AccountingPeriod::withoutGlobalScopes()->findOrFail($draft->accounting_period_id);

        DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'closed', 'closed_at' => now()]);

        try {
            $this->inLab($this->lab, fn () => app(JournalService::class)->post($draft));
            $this->fail('posted into a closed period');
        } catch (AccountingException $e) {
            $this->assertSame('period_closed', $e->reason);
        }

        $this->assertPgRejects(fn () => DB::statement("UPDATE accounting_journal_entries SET status='posted', posted_at=now(), voucher_number='Y-1', chain_seq=1, previous_hash=repeat('0',64), entry_hash=repeat('a',64) WHERE id=?", [$draft->id]), 'nothing can be posted');

        // reopen -> posting works again
        $this->inLab($this->lab, fn () => app(PeriodService::class)->reopen(AccountingPeriod::query()->findOrFail($period->id), $this->lab['owner']));
        $this->assertSame('posted', $this->inLab($this->lab, fn () => app(JournalService::class)->post($draft))->status);
    }

    public function test_a_locked_period_can_never_be_reopened_and_a_period_with_drafts_cannot_close(): void
    {
        $draft = $this->simple(false);
        $svc = app(PeriodService::class);
        $period = fn () => AccountingPeriod::withoutGlobalScopes()->findOrFail($draft->accounting_period_id);

        try {
            $this->inLab($this->lab, fn () => $svc->close($period(), $this->lab['owner']));
            $this->fail('closed with a draft inside');
        } catch (AccountingException $e) {
            $this->assertSame('period_has_drafts', $e->reason);
        }

        $this->inLab($this->lab, fn () => app(JournalService::class)->deleteDraft($draft));
        $this->inLab($this->lab, fn () => $svc->close($period(), $this->lab['owner']));
        $this->inLab($this->lab, fn () => $svc->lock($period(), $this->lab['owner']));

        try {
            $this->inLab($this->lab, fn () => $svc->reopen($period(), $this->lab['owner']));
            $this->fail('reopened a locked period');
        } catch (AccountingException $e) {
            $this->assertSame('period_locked', $e->reason);
        }

        $this->assertPgRejects(fn () => DB::table('accounting_periods')->where('id', $draft->accounting_period_id)->update(['status' => 'open', 'closed_at' => null, 'locked_at' => null]), 'locked accounting period');
    }

    public function test_periods_of_a_company_cannot_overlap_and_dates_stay_inside_the_period(): void
    {
        $e = $this->simple(false);
        $cid = $this->lab['company']->id;
        $this->assertPgRejects(fn () => DB::table('accounting_periods')->insert(['id' => (string) Str::uuid7(), 'company_id' => $cid, 'name' => 'overlap', 'starts_on' => now()->subDays(3)->toDateString(), 'ends_on' => now()->addDays(3)->toDateString()]), 'cannot overlap');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->update(['entry_date' => now()->subMonths(3)->toDateString()]), 'outside its accounting period');
    }

    public function test_reversal_mirrors_the_entry_and_cannot_be_repeated(): void
    {
        $e = $this->simple();
        $reversal = $this->inLab($this->lab, fn () => app(JournalService::class)->reverse($e, 'wrong amount'));

        $this->assertSame('reversal', $reversal->entry_kind);
        $this->assertSame($e->id, $reversal->reversal_of_id);
        $this->assertStringContainsString($e->voucher_number, $reversal->description);
        $this->assertSame($reversal->id, JournalEntry::withoutGlobalScopes()->find($e->id)->reversed_by_id);

        $net = DB::table('accounting_journal_entry_lines')->whereIn('journal_entry_id', [$e->id, $reversal->id])->selectRaw('account_id, SUM(debit - credit) AS net')->groupBy('account_id')->pluck('net');
        $this->assertSame([0.0, 0.0], $net->map(fn ($v) => (float) $v)->values()->all(), 'the pair nets to zero on every account');
        $this->assertSame(2, DB::table('accounting_journal_entries')->where('status', 'posted')->count(), 'nothing was deleted');

        foreach ([$e, $reversal] as $again) {
            try {
                $this->inLab($this->lab, fn () => app(JournalService::class)->reverse($again, 'twice'));
                $this->fail('reversed twice');
            } catch (AccountingException $x) {
                $this->assertContains($x->reason, ['already_reversed', 'reversal_of_reversal']);
            }
        }

        // the database also allows only one reversal per entry
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->update(['reversed_by_id' => $e->id, 'reversed_at' => now()]), 'immutable');
    }

    public function test_entries_posted_from_a_source_document_cannot_be_reversed_by_hand(): void
    {
        $this->openShift($this->lab);
        $this->placeOrder($this->lab, []);
        $auto = JournalEntry::withoutGlobalScopes()->where('source_type', 'invoice')->firstOrFail();

        try {
            $this->inLab($this->lab, fn () => app(JournalService::class)->reverse($auto, 'oops'));
            $this->fail('reversed an auto entry');
        } catch (AccountingException $e) {
            $this->assertSame('auto_entry', $e->reason);
        }
    }

    public function test_voucher_numbers_are_gapless_and_a_failed_post_does_not_burn_a_number(): void
    {
        $numbers = [];
        foreach (range(1, 4) as $_) {
            $numbers[] = $this->simple()->voucher_number;
        }

        $this->assertSame(['JV-MAIN-26-000001', 'JV-MAIN-26-000002', 'JV-MAIN-26-000003', 'JV-MAIN-26-000004'], $numbers);

        $draft = $this->simple(false);
        try {
            DB::transaction(function () use ($draft) {
                $this->inLab($this->lab, fn () => app(JournalService::class)->post($draft));
                throw new \RuntimeException('caller fails after posting');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('JV-MAIN-26-000005', $this->inLab($this->lab, fn () => app(JournalService::class)->post($draft->refresh()))->voucher_number);

        // another branch and another voucher type count separately
        $other = $this->secondBranch($this->lab);
        $this->inLab($this->lab, function () use ($other) {
            $e = app(JournalService::class)->record(['branch_id' => $other->id, 'entry_date' => now()->toDateString(), 'description' => 'LHR', 'voucher_type' => 'JV'], [
                ['account_id' => $this->role($this->lab, 'cash', $other->id), 'debit' => 5, 'credit' => 0], ['account_id' => $this->role($this->lab, 'capital'), 'debit' => 0, 'credit' => 5]]);
            $this->assertSame('JV-LHR-26-000001', $e->voucher_number);
        }, $other);
    }

    public function test_chain_sequence_is_enforced_by_the_database(): void
    {
        $this->simple();
        $draft = $this->simple(false);

        $this->assertPgRejects(fn () => DB::statement("UPDATE accounting_journal_entries SET status='posted', posted_at=now(), voucher_number='Z-9', chain_seq=7, previous_hash=repeat('0',64), entry_hash=repeat('a',64) WHERE id=?", [$draft->id]), 'hash chain must continue at sequence 2');
    }

    public function test_composite_foreign_keys_keep_lines_inside_their_company(): void
    {
        $other = $this->createLab('Other Lab');
        app(ChartSeeder::class)->seed($other['company']->id);
        $foreignAccount = DB::table('accounting_chart_of_accounts')->where('company_id', $other['company']->id)->where('code', '1121')->value('id');
        $e = $this->simple(false);
        $line = (array) DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $e->id)->first();

        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('id', $line['id'])->update(['account_id' => $foreignAccount]), 'violates foreign key');
        $this->assertPgRejects(fn () => DB::table('accounting_journal_entries')->where('id', $e->id)->update(['branch_id' => $other['branch']->id]), 'violates foreign key');
        $this->assertSame(Carbon::now()->year >= 2026, true);
    }
}
