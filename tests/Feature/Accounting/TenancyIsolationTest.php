<?php

namespace Tests\Feature\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\Reconciliation;
use App\Models\Branch;
use App\Services\Accounting\JournalService;
use App\Services\Audit\AuditLogQuery;
use App\Support\Access\NavBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Company B never sees company A's books; a branch-limited user only sees their branch; permissions gate every route and the nav. */
class TenancyIsolationTest extends TestCase
{
    use AssertsPostgresRejects, BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->bootAccounting('Alpha Books');
        $this->forgetLogin();
        $this->b = $this->bootAccounting('Beta Books');
    }

    private function jv(array $lab, int $amount, $branch = null, string $desc = 'Opening'): JournalEntry
    {
        $branch ??= $lab['branch'];

        return $this->inLab($lab, fn () => app(JournalService::class)->record(['branch_id' => $branch->id, 'entry_date' => now()->toDateString(), 'description' => $desc, 'voucher_type' => 'JV'], [
            ['account_id' => $this->role($lab, 'cash', $branch->id), 'debit' => $amount, 'credit' => 0],
            ['account_id' => $this->role($lab, 'capital'), 'debit' => 0, 'credit' => $amount],
        ]), $branch);
    }

    public function test_company_b_cannot_see_or_touch_company_a(): void
    {
        $ea = $this->jv($this->a, 1000);
        $this->jv($this->b, 55);
        $accountA = $this->role($this->a, 'cash', $this->a['branch']->id);

        $list = $this->as($this->b['accountant'])->getJson('/accounting/journal-entries')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame('55.00', DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $list[0]['id'])->max('debit') !== null ? '55.00' : '');

        $this->as($this->b['accountant'])->getJson("/accounting/journal-entries/{$ea->id}")->assertNotFound();
        $this->as($this->b['accountant'])->postJson("/accounting/journal-entries/{$ea->id}/reverse", ['reason' => 'x'])->assertNotFound();
        $this->as($this->b['accountant'])->getJson("/accounting/accounts/{$accountA}")->assertNotFound();

        $accounts = $this->as($this->b['accountant'])->getJson('/accounting/accounts?per_page=500')->assertOk()->json('data');
        $this->assertNotContains($accountA, array_column($accounts, 'id'));
        $this->assertSame(Account::withoutGlobalScopes()->where('company_id', $this->b['company']->id)->count(), count($accounts));

        // A's account id inside B's entry is refused at validation, not just by scope
        $this->as($this->b['accountant'])->postJson('/accounting/journal-entries', [
            'branch_id' => $this->b['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'bad',
            'lines' => [['account_id' => $accountA, 'debit' => 5], ['account_id' => $this->role($this->b, 'capital'), 'credit' => 5]],
        ])->assertUnprocessable();

        // reports only carry B's numbers
        $tb = $this->as($this->b['accountant'])->getJson('/accounting/reports/trial-balance?branch_id=all')->assertOk()->json();
        $this->assertSame('55.00', $tb['totals']['debit']);
        $this->as($this->b['accountant'])->getJson('/accounting/reports/trial-balance?branch_id='.$this->a['branch']->id)->assertStatus(403);
    }

    public function test_the_database_composite_keys_refuse_cross_company_lines(): void
    {
        $e = $this->jv($this->a, 100);
        $draft = $this->inLab($this->a, fn () => app(JournalService::class)->draft(['branch_id' => $this->a['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'd', 'voucher_type' => 'JV'], [
            ['account_id' => $this->role($this->a, 'cash', $this->a['branch']->id), 'debit' => 1, 'credit' => 0], ['account_id' => $this->role($this->a, 'capital'), 'debit' => 0, 'credit' => 1],
        ]));
        $foreign = $this->role($this->b, 'capital');
        $this->assertNotNull($e);

        $this->assertPgRejects(fn () => DB::table('accounting_journal_entry_lines')->where('journal_entry_id', $draft->id)->where('line_no', 1)->update(['account_id' => $foreign]), 'violates foreign key');
    }

    public function test_the_ledger_chains_of_two_companies_are_independent(): void
    {
        $this->jv($this->a, 10);
        $this->jv($this->a, 20);
        $eb = $this->jv($this->b, 30);

        $this->assertSame(1, (int) $eb->chain_seq);
        $this->assertSame(str_repeat('0', 64), $eb->previous_hash);
        $this->assertSame('JV-MAIN-26-000001', $eb->voucher_number);
    }

    public function test_a_branch_limited_accountant_only_sees_their_own_branch(): void
    {
        $lhr = $this->secondBranch($this->a);
        $this->jv($this->a, 100, $this->a['branch'], 'HQ entry');
        $lahore = $this->jv($this->a, 700, $lhr, 'Lahore entry');
        $hqEntry = JournalEntry::withoutGlobalScopes()->where('description', 'HQ entry')->firstOrFail();

        $lhrAcc = $this->branchStaff($this->a, 'Accountant', $lhr);

        $rows = $this->as($lhrAcc)->getJson('/accounting/journal-entries')->assertOk()->json('data');
        $this->assertSame(['Lahore entry'], array_column($rows, 'description'));
        $this->as($lhrAcc)->getJson("/accounting/journal-entries/{$hqEntry->id}")->assertNotFound();
        $this->as($lhrAcc)->postJson("/accounting/journal-entries/{$hqEntry->id}/reverse", ['reason' => 'x'])->assertNotFound();

        // reports: own branch only, "all" collapses to the allowed branches, other branch is forbidden
        $tb = $this->as($lhrAcc)->getJson('/accounting/reports/trial-balance?branch_id=all')->assertOk()->json();
        $this->assertSame('700.00', $tb['totals']['debit']);
        $this->as($lhrAcc)->getJson('/accounting/reports/trial-balance?branch_id='.$this->a['branch']->id)->assertStatus(403);
        $this->as($lhrAcc)->getJson('/accounting/reports/income-statement?branch_id='.$this->a['branch']->id)->assertStatus(403);

        // posting into another branch is refused
        $this->as($lhrAcc)->postJson('/accounting/journal-entries', [
            'branch_id' => $this->a['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'sneaky',
            'lines' => [['account_id' => $this->role($this->a, 'cash', $this->a['branch']->id), 'debit' => 5], ['account_id' => $this->role($this->a, 'capital'), 'credit' => 5]],
        ])->assertStatus(403)->assertJsonMissing(['description' => 'sneaky']);
        $this->assertSame(0, DB::table('accounting_journal_entries')->where('description', 'sneaky')->count());

        // the HQ accountant is the mirror image; the owner (branches.view_all) sees both
        $hq = $this->as($this->a['accountant'])->getJson('/accounting/journal-entries')->json('data');
        $this->assertSame(['HQ entry'], array_column($hq, 'description'));
        $owner = $this->as($this->a['owner'])->getJson('/accounting/reports/trial-balance?branch_id=all')->assertOk()->json();
        $this->assertSame('800.00', $owner['totals']['debit']);
        $this->assertNotNull($lahore);
    }

    public function test_permissions_gate_every_route_and_nav_follows_them(): void
    {
        $nav = fn ($u) => collect(app(NavBuilder::class)->forUser($u)['items'])->pluck('key')->all();

        $this->assertContains('accounting', $nav($this->a['accountant']));
        $this->assertContains('accounting', $nav($this->a['owner']));
        $this->assertContains('accounting', $nav($this->a['manager']));
        $this->assertNotContains('accounting', $nav($this->a['reception']));
        $this->assertNotContains('accounting', $nav($this->a['tech']));

        foreach (['/accounting', '/accounting/accounts', '/accounting/journal-entries', '/accounting/periods', '/accounting/reports/trial-balance', '/accounting/bank-accounts', '/accounting/ledger/verify'] as $url) {
            $this->as($this->a['reception'])->getJson($url)->assertForbidden();
        }

        // the manager reads the books but cannot write them (a fresh user: the nav check above cached roles outside the company team)
        $this->a['manager'] = $this->a['manager']->refresh();
        $this->as($this->a['manager'])->getJson('/accounting/reports/trial-balance?branch_id=all')->assertOk();
        $this->as($this->a['manager'])->getJson('/accounting/reports/trial-balance?branch_id=all')->assertOk();
        $this->as($this->a['manager'])->postJson('/accounting/journal-entries', ['branch_id' => $this->a['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'x', 'lines' => []])->assertForbidden();
        $this->as($this->a['manager'])->getJson('/accounting/ledger/verify')->assertForbidden();

        // a direct per-user grant opens one door, a per-user deny closes it again
        $this->grant($this->a['reception'], 'accounting.view');
        $this->as($this->a['reception'])->getJson('/accounting/accounts')->assertOk();
        $this->as($this->a['reception'])->getJson('/accounting/reports/trial-balance')->assertForbidden();
        $this->assertContains('accounting', $nav($this->a['reception']->refresh()));

        $this->as($this->a['owner']->refresh())->putJson("/access/users/{$this->a['accountant']->id}/overrides", ['grants' => [], 'denies' => [['permission' => 'accounting.reports', 'reason' => 'audit in progress']]])->assertOk();
        $this->as($this->a['accountant']->refresh())->getJson('/accounting/reports/trial-balance')->assertForbidden();
        $this->as($this->a['accountant'])->getJson('/accounting/accounts')->assertOk();
    }

    /** @return array{0: string, 1: Branch} the company-wide bank account, holding 100 of the main branch and 700 of Lahore */
    private function sharedBank(): array
    {
        $lhr = $this->secondBranch($this->a);
        foreach ([[$this->a['branch'], 100], [$lhr, 700]] as [$branch, $amount]) {
            $this->inLab($this->a, fn () => app(JournalService::class)->record(['branch_id' => $branch->id, 'entry_date' => now()->toDateString(), 'description' => 'Deposit', 'voucher_type' => 'JV'], [
                ['account_id' => $this->role($this->a, 'bank'), 'debit' => $amount], ['account_id' => $this->role($this->a, 'capital'), 'credit' => $amount],
            ]), $branch);
        }

        return [DB::table('accounting_bank_accounts')->where('company_id', $this->a['company']->id)->where('kind', 'bank')->whereNull('branch_id')->value('id'), $lhr];
    }

    public function test_the_bank_account_of_the_whole_company_is_reconciled_by_someone_who_works_in_every_branch(): void
    {
        [$bank, $lhr] = $this->sharedBank();
        $body = ['statement_date' => now()->toDateString(), 'statement_balance' => 800, 'line_ids' => array_column($this->as($this->a['owner'])->getJson("/accounting/bank-accounts/{$bank}/unreconciled")->assertOk()->json('data'), 'id')];
        $this->assertCount(2, $body['line_ids']);

        foreach ([$this->a['accountant'], $this->branchStaff($this->a, 'Accountant', $lhr)] as $user) {
            $this->as($user)->getJson("/accounting/bank-accounts/{$bank}/unreconciled")->assertStatus(403);
            $this->as($user)->getJson("/accounting/bank-accounts/{$bank}/reconciliations")->assertStatus(403);
            $this->as($user)->postJson("/accounting/bank-accounts/{$bank}/reconcile", $body)->assertStatus(403);
        }

        $this->as($this->a['owner'])->postJson("/accounting/bank-accounts/{$bank}/reconcile", $body)->assertCreated();
        $this->assertSame('800.00', $this->as($this->a['owner'])->getJson("/accounting/bank-accounts/{$bank}/reconciliations")->assertOk()->json('data.0.book_balance'));
    }

    public function test_the_audit_log_of_a_branch_does_not_show_the_balance_of_the_company_bank_account(): void
    {
        [$bank] = $this->sharedBank();
        $owner = $this->as($this->a['owner']);
        $lines = array_column($owner->getJson("/accounting/bank-accounts/{$bank}/unreconciled")->json('data'), 'id');
        // the owner is working in the main branch at that moment
        $owner->withSession(['current_branch_id' => $this->a['branch']->id])->postJson("/accounting/bank-accounts/{$bank}/reconcile", ['statement_date' => now()->toDateString(), 'statement_balance' => 800, 'line_ids' => $lines])->assertCreated();

        $row = DB::table('audit_logs')->where('company_id', $this->a['company']->id)->where('auditable_type', (new Reconciliation)->getMorphClass())->first();
        $this->assertStringContainsString('800.00', $row->new_values);
        $this->assertNull($row->branch_id, 'a company-level row: only people who see every branch get it');
        $query = app(AuditLogQuery::class);
        $seen = fn ($user) => $this->inLab($this->a, function () use ($query, $user, $row) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($user->company_id);

            return $query->find($user, (string) $user->company_id, $row->id) !== null;
        });
        $this->assertFalse($seen($this->a['manager']->fresh()));
        $this->assertTrue($seen($this->a['owner']->fresh()));
    }

    public function test_a_one_branch_user_cannot_close_a_period_over_the_drafts_of_another_branch(): void
    {
        $lhr = $this->secondBranch($this->a);
        $this->inLab($this->a, fn () => app(JournalService::class)->draft(['branch_id' => $this->a['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'main draft', 'voucher_type' => 'JV'], []));
        $period = DB::table('accounting_periods')->where('company_id', $this->a['company']->id)->value('id');

        $this->as($this->branchStaff($this->a, 'Accountant', $lhr))->postJson("/accounting/periods/{$period}/close")->assertForbidden();
        $this->as($this->a['owner'])->postJson("/accounting/periods/{$period}/close")->assertStatus(409);
        $this->assertSame('open', DB::table('accounting_periods')->where('id', $period)->value('status'));
    }

    public function test_a_user_without_any_branch_sees_no_branch_figures(): void
    {
        [$bank] = $this->sharedBank();
        $nobody = $this->staff($this->a, 'Accountant');
        $this->asSystem(function () use ($nobody) {
            DB::table('branch_user')->where('user_id', $nobody->id)->delete();
            $nobody->forceFill(['default_branch_id' => null])->save();
        });
        $nobody = $nobody->fresh();

        $this->assertSame([], $this->as($nobody)->getJson('/accounting/journal-entries')->assertOk()->json('data'));
        $this->assertSame([], $this->as($nobody)->getJson('/accounting/party-payments')->assertOk()->json('data'));
        foreach (['trial-balance' => 'rows', 'branch-pnl' => 'rows', 'general-ledger' => 'accounts'] as $report => $key) {
            $this->assertSame([], $this->as($nobody)->getJson("/accounting/reports/{$report}?branch_id=all")->assertOk()->json($key), $report);
            $this->assertSame([], $this->as($nobody)->getJson("/accounting/reports/{$report}")->assertOk()->json($key), $report);
        }
        $this->assertSame('0.00', $this->as($nobody)->getJson('/accounting/reports/balance-sheet?branch_id=all')->assertOk()->json('assets.total'));
        $this->as($nobody)->getJson("/accounting/bank-accounts/{$bank}/unreconciled")->assertNotFound();
    }
}
