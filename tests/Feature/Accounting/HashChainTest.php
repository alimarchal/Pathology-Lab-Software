<?php

namespace Tests\Feature\Accounting;

use App\Services\Accounting\JournalService;
use App\Services\Accounting\LedgerChainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class HashChainTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
    }

    private function entry(int $amount = 100): object
    {
        return $this->inLab($this->lab, fn () => app(JournalService::class)->record(['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Chain', 'voucher_type' => 'JV'], [
            ['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => $amount, 'credit' => 0],
            ['account_id' => $this->role($this->lab, 'capital'), 'debit' => 0, 'credit' => $amount],
        ]));
    }

    private function problems(): array
    {
        return app(LedgerChainService::class)->verify($this->lab['company']->id)['problems'];
    }

    /** Runs raw SQL with the immutability triggers switched off, as a DBA (or an attacker with table ownership) could. */
    private function tamper(string $ignored, callable $sql): void
    {
        $this->needsPostgres();
        $tables = ['accounting_journal_entries', 'accounting_journal_entry_lines'];
        foreach ($tables as $t) {
            DB::statement("ALTER TABLE {$t} DISABLE TRIGGER USER");
        }
        try {
            DB::transaction($sql);
        } finally {
            foreach ($tables as $t) {
                DB::statement("ALTER TABLE {$t} ENABLE TRIGGER USER");
            }
        }
    }

    public function test_an_untouched_chain_verifies_and_links_each_entry_to_the_previous_hash(): void
    {
        $a = $this->entry(100);
        $b = $this->entry(200);
        $c = $this->entry(300);

        $this->assertSame([], $this->problems());
        $this->assertSame(str_repeat('0', 64), $a->previous_hash);
        $this->assertSame($a->entry_hash, $b->previous_hash);
        $this->assertSame($b->entry_hash, $c->previous_hash);
        $this->assertSame([1, 2, 3], [$a->chain_seq, $b->chain_seq, $c->chain_seq]);
        $this->assertSame(3, DB::table('accounting_ledger_heads')->where('company_id', $this->lab['company']->id)->value('last_seq'));
    }

    public function test_a_changed_amount_is_detected(): void
    {
        $a = $this->entry(100);
        $this->entry(200);

        $this->tamper('accounting_journal_entry_lines', fn () => DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $a->id)->where('debit', '>', 0)->update(['debit' => 150]));

        $problems = $this->problems();
        $this->assertNotEmpty($problems);
        $this->assertStringContainsString('changed since it was posted', implode(' ', $problems));
    }

    public function test_a_changed_header_is_detected(): void
    {
        $a = $this->entry();
        $this->tamper('accounting_journal_entries', fn () => DB::table('accounting_journal_entries')->where('id', $a->id)->update(['description' => 'edited by hand']));

        $this->assertStringContainsString('changed since it was posted', implode(' ', $this->problems()));
    }

    public function test_a_removed_entry_breaks_the_chain(): void
    {
        $this->entry(100);
        $middle = $this->entry(200);
        $this->entry(300);

        $this->tamper('accounting_journal_entries', function () use ($middle) {
            DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $middle->id)->delete();
            DB::table('accounting_journal_entries')->where('id', $middle->id)->delete();
        });

        $this->assertNotEmpty($this->problems());
    }

    public function test_removing_the_newest_entry_is_caught_by_the_head(): void
    {
        $this->entry(100);
        $last = $this->entry(200);

        $this->tamper('accounting_journal_entries', function () use ($last) {
            DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $last->id)->delete();
            DB::table('accounting_journal_entries')->where('id', $last->id)->delete();
        });

        $this->assertStringContainsString('chain head', implode(' ', $this->problems()));
    }

    public function test_the_head_cannot_be_moved_back_to_hide_an_entry_without_being_noticed(): void
    {
        $this->entry(100);
        $this->entry(200);
        DB::table('accounting_ledger_heads')->where('company_id', $this->lab['company']->id)->update(['last_seq' => 1]);

        $this->assertNotEmpty($this->problems());
    }

    public function test_the_command_exits_zero_when_clean_and_non_zero_when_tampered(): void
    {
        $a = $this->entry(100);
        $this->assertSame(0, Artisan::call('accounting:verify-ledger', ['company' => $this->lab['company']->id]));
        $this->assertStringContainsString('VERIFIED', strtoupper(Artisan::output()));

        $this->tamper('accounting_journal_entry_lines', fn () => DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $a->id)->where('credit', '>', 0)->update(['credit' => 5]));
        $this->assertSame(1, Artisan::call('accounting:verify-ledger', ['company' => $this->lab['company']->id]));
        $this->assertStringContainsString('changed since', Artisan::output());
    }

    public function test_the_api_endpoint_reports_the_state_and_needs_the_permission(): void
    {
        $this->entry(100);
        $this->as($this->lab['accountant'])->getJson('/accounting/ledger/verify')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('checked', 1);
        $this->as($this->lab['reception'])->getJson('/accounting/ledger/verify')->assertForbidden();
    }

    public function test_using_up_the_limit_of_the_ledger_check_does_not_block_other_work(): void
    {
        $entry = $this->entry(100);
        $this->as($this->lab['accountant']);
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/accounting/ledger/verify')->assertOk();
        }
        $this->getJson('/accounting/ledger/verify')->assertStatus(429);

        // each limit counts its own route: before, all of them shared one counter per person
        for ($i = 0; $i < 25; $i++) {
            $this->getJson('/accounting/reports/trial-balance')->assertOk();
        }
        $this->postJson("/accounting/journal-entries/{$entry->id}/reverse", ['reason' => 'Wrong month'])->assertSuccessful();
    }
}
